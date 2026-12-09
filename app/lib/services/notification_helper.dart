import 'dart:convert';
import 'package:school_hub/services/http_service.dart' as http;
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:printing/printing.dart';
import 'package:timezone/data/latest_all.dart' as tzdata;
import 'package:timezone/timezone.dart' as tz;
import '../constants/notification_categories.dart';
import '../screens/leave_list_screen.dart';
import '../screens/timetable_screen.dart';
import '../screens/notification_center_screen.dart';
import '../screens/fees_card_screen.dart';
import '../screens/fees_portal_screen.dart';
import '../screens/salary_card_screen.dart';
import '../screens/exam_list_screen.dart';
import '../screens/homework_list_screen.dart';
import '../screens/achievements_screen.dart';
import '../screens/attendance_screen.dart';
import '../screens/principal_tar_screen.dart';
import '../screens/notice_screen.dart';
import '../screens/expense_screen.dart';
import '../screens/revenue_screen.dart';
import '../screens/fee_reminder_screen.dart';
import '../screens/test_series_screen.dart';
import '../services/fee_reminder_service.dart';
import '../services/financial_report_service.dart';
import '../services/attendance_service.dart';
import '../services/leave_service.dart';
import '../services/exam_service.dart';
import '../main.dart';
import '../config.dart';

class NotificationHelper {
  static final FlutterLocalNotificationsPlugin _flutterLocalNotificationsPlugin =
      FlutterLocalNotificationsPlugin();

  static Uint8List? _lastDownloadedBytes;
  static String? _lastDownloadedFileName;
  static bool _channelsCreated = false;
  static const String _deliveredIdsKey = 'delivered_notif_ids';

  static Future<bool> isDelivered(int notifId) async {
    if (notifId <= 0) return false;
    final prefs = await SharedPreferences.getInstance();
    final delivered = prefs.getStringList(_deliveredIdsKey) ?? const [];
    return delivered.contains(notifId.toString());
  }

  static Future<void> markDelivered(int notifId, {String? userRole}) async {
    if (notifId <= 0) return;
    final prefs = await SharedPreferences.getInstance();
    final delivered = List<String>.from(prefs.getStringList(_deliveredIdsKey) ?? const []);
    final idStr = notifId.toString();
    if (!delivered.contains(idStr)) {
      delivered.add(idStr);
      if (delivered.length > 250) {
        delivered.removeRange(0, delivered.length - 250);
      }
      await prefs.setStringList(_deliveredIdsKey, delivered);
    }
    final role = (userRole ?? prefs.getString('user_role') ?? '').trim();
    if (role.isNotEmpty) {
      final roleUpper = role.toUpperCase();
      final selectedSid = prefs.getInt('selected_student_id');
      final String lastKey = ((roleUpper == 'STUDENT' || roleUpper == 'PARENT') && selectedSid != null)
          ? 'last_notified_id_${role}_$selectedSid'
          : 'last_notified_id_$role';
      final currentLast = prefs.getInt(lastKey) ?? 0;
      if (notifId > currentLast) {
        await prefs.setInt(lastKey, notifId);
      }
    }
  }

  static Future<void> init() async {
    // zonedSchedule needs the timezone database loaded, and Asia/Kolkata set
    // explicitly — tz.local otherwise defaults to UTC, which would fire every
    // scheduled reminder 5.5 hours off.
    try {
      tzdata.initializeTimeZones();
      tz.setLocalLocation(tz.getLocation('Asia/Kolkata'));
    } catch (_) {
      // Already initialised on a previous call, or the location is missing.
    }

    const AndroidInitializationSettings initializationSettingsAndroid =
        AndroidInitializationSettings('@mipmap/ic_launcher');

    const InitializationSettings initializationSettings =
        InitializationSettings(android: initializationSettingsAndroid);

    await _flutterLocalNotificationsPlugin.initialize(
      settings: initializationSettings,
      onDidReceiveNotificationResponse: (NotificationResponse response) async {
        final payload = response.payload;
        if (payload != null) {
          try {
            final notif = json.decode(payload);

            // Handle file download notification click
            if (notif['type'] == 'download_complete') {
              if (_lastDownloadedBytes != null && _lastDownloadedFileName != null) {
                final isPdf = _lastDownloadedFileName!.toLowerCase().endsWith('.pdf');
                if (isPdf) {
                  await Printing.layoutPdf(
                    onLayout: (format) async => _lastDownloadedBytes!,
                    name: _lastDownloadedFileName!,
                  );
                } else {
                  const platform = MethodChannel('com.shikshapilot.schoolhub/battery');
                  try {
                    await platform.invokeMethod('openFile', {
                      'fileName': _lastDownloadedFileName,
                    });
                  } catch (e) {
                    debugPrint('Error opening downloaded file: $e');
                  }
                }
              }
              return;
            }

            final prefs = await SharedPreferences.getInstance();
            final token = prefs.getString('auth_token') ?? '';
            final userRole = prefs.getString('user_role') ?? '';
            final studentId = prefs.getInt('selected_student_id');
            final baseUrl = resolveBaseUrlFrom(prefs);

            // Unauthenticated deep linking redirect to login
            if (token.isEmpty || userRole.isEmpty) {
              await prefs.setString('pending_notification_payload', payload);
              MyApp.navigatorKey.currentState?.pushAndRemoveUntil(
                MaterialPageRoute(builder: (context) => const LoginScreen()),
                (route) => false,
              );
              return;
            }

            navigateToTarget(notif, baseUrl, token, userRole, studentId);
          } catch (e) {
            debugPrint('Error deep linking from notification: $e');
          }
        }
      },
    );

    // Request permissions for Android 13+
    try {
      await _flutterLocalNotificationsPlugin
          .resolvePlatformSpecificImplementation<
              AndroidFlutterLocalNotificationsPlugin>()
          ?.requestNotificationsPermission();
    } catch (_) {
      // Ignored in background isolates where no Activity context exists
    }

    await _createChannels();
  }

  /// Create one Android channel per category, up front.
  ///
  /// Channels have to exist before a notification references them: an incoming
  /// FCM message naming an unknown channel_id gets posted with default
  /// importance and no sound instead of the settings we intended. Creating
  /// them at startup also makes every category visible in Android's own
  /// notification settings immediately, so a user can mute fee bookkeeping
  /// without having to receive one first.
  static Future<void> _createChannels() async {
    if (_channelsCreated) return;

    final android = _flutterLocalNotificationsPlugin
        .resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
    if (android == null) return;

    for (final category in NotificationCategory.all) {
      await android.createNotificationChannel(
        AndroidNotificationChannel(
          category.id,
          category.name,
          description: category.description,
          importance: category.highImportance ? Importance.max : Importance.defaultImportance,
          playSound: true,
        ),
      );
    }
    _channelsCreated = true;
  }

  /// The Android presentation for a category — shared by locally scheduled
  /// reminders and by pushes we render ourselves in the foreground, so both
  /// look identical to the ones Android's tray draws from an FCM payload.
  static AndroidNotificationDetails androidDetailsFor(NotificationCategory category, {int? badgeCount}) {
    return AndroidNotificationDetails(
      category.id,
      category.name,
      channelDescription: category.description,
      importance: category.highImportance ? Importance.max : Importance.defaultImportance,
      priority: category.highImportance ? Priority.high : Priority.defaultPriority,
      playSound: true,
      enableVibration: true,
      channelShowBadge: true,
      number: badgeCount,
      icon: '@mipmap/ic_launcher',
      color: category.color,
      styleInformation: const BigTextStyleInformation(''),
    );
  }

  /// Render an FCM message as a local notification.
  ///
  /// Needed in two cases: a foreground message (Android never draws those
  /// itself) and a data-only message. Reuses the same payload shape as the
  /// polling path so tap handling has exactly one code path.
  static Future<void> showFromRemote(RemoteMessage message) async {
    final data = message.data;
    final title = message.notification?.title ?? data['title'] ?? '';
    final body = message.notification?.body ?? data['body'] ?? '';
    if (title.isEmpty && body.isEmpty) return;

    final prefs = await SharedPreferences.getInstance();
    final userRole = prefs.getString('user_role')?.toUpperCase() ?? '';
    if (userRole == 'SCHOOL_ADMIN') {
      final catStr = (data['category'] ?? '').toString().toUpperCase();
      final evtStr = (data['event_key'] ?? '').toString().toUpperCase();
      final linkStr = (data['link'] ?? data['target_screen'] ?? '').toString().toLowerCase();
      final titleStr = title.toLowerCase();
      final msgStr = body.toLowerCase();
      if (catStr == 'LEAVE' ||
          catStr == 'LEAVE_MANAGEMENT' ||
          evtStr.contains('LEAVE') ||
          linkStr.contains('leave') ||
          titleStr.contains('leave') ||
          msgStr.contains('leave')) {
        return;
      }
    }

    final int? remoteNotifId = int.tryParse(
      (data['notification_id'] ?? data['id'] ?? '').toString(),
    );
    if (remoteNotifId != null && remoteNotifId > 0) {
      if (await isDelivered(remoteNotifId)) {
        return;
      }
      await markDelivered(remoteNotifId, userRole: prefs.getString('user_role'));
    }

    final category = NotificationCategory.byId(data['category']);

    await _flutterLocalNotificationsPlugin.show(
      id: (remoteNotifId != null && remoteNotifId > 0)
          ? remoteNotifId
          : DateTime.now().millisecondsSinceEpoch ~/ 1000,
      title: title,
      body: body,
      notificationDetails: NotificationDetails(android: androidDetailsFor(category)),
      payload: json.encode({
        'title': title,
        'message': body,
        'link': data['link'] ?? '',
        'event_key': data['event_key'] ?? '',
        'category': category.id,
        'id': data['notification_id'] ?? data['id'] ?? '',
        'student_id': data['student_id'] ?? '',
      }),
    );
  }

  static void _markNotificationAsRead(
    dynamic notif,
    String baseUrl,
    String token,
    String userRole,
    int? studentId,
  ) async {
    try {
      if (token.isEmpty || baseUrl.isEmpty) return;

      int? notifId;
      if (notif['id'] != null) {
        notifId = int.tryParse(notif['id'].toString());
      } else if (notif['notification_id'] != null) {
        notifId = int.tryParse(notif['notification_id'].toString());
      } else if (notif['notif_id'] != null) {
        notifId = int.tryParse(notif['notif_id'].toString());
      }

      final String eventKey = (notif['event_key'] ?? '').toString();
      final String link = (notif['link'] ?? '').toString();
      final String title = (notif['title'] ?? notif['message'] ?? '').toString();
      final String evtUpper = eventKey.toUpperCase();
      final String linkLower = link.toLowerCase();
      final String titleLower = title.toLowerCase();

      String derivedModule = (notif['module'] ?? '').toString().trim().toLowerCase();
      if (derivedModule.isEmpty && (notifId == null || notifId <= 0)) {
        if (evtUpper.contains('TIMETABLE') || evtUpper == 'SUBSTITUTE_ASSIGNED' || linkLower.contains('timetable') || titleLower.contains('timetable')) {
          derivedModule = 'timetable';
        } else if (evtUpper.contains('EXAM') || linkLower.contains('exam') || titleLower.contains('exam') || titleLower.contains('admit card') || titleLower.contains('report card')) {
          derivedModule = 'exams';
        } else if (evtUpper.contains('LEAVE') || evtUpper == 'HOLIDAY_ANNOUNCED' || linkLower.contains('leave') || titleLower.contains('leave') || titleLower.contains('holiday')) {
          derivedModule = 'leaves';
        } else if (evtUpper == 'LATE_TEACHERS_ALERT' || linkLower.contains('teacher-attendance') || linkLower.contains('/tar') || titleLower.contains('late teacher')) {
          derivedModule = 'tar';
        } else if (evtUpper.contains('HOMEWORK') || linkLower.contains('homework') || titleLower.contains('homework')) {
          derivedModule = 'homework';
        } else if (evtUpper.contains('TEST_SERIES') || linkLower.contains('test-series') || titleLower.contains('test series')) {
          derivedModule = 'test_series';
        } else if (evtUpper.contains('ACHIEVEMENT') || linkLower.contains('achievement') || titleLower.contains('achievement') || titleLower.contains('certificate') || titleLower.contains('champion') || titleLower.contains('topper')) {
          derivedModule = 'achievements';
        } else if (evtUpper.contains('FEE_REMINDER') || evtUpper.contains('FEE_FOLLOWUP') || linkLower.contains('fee-reminder') || linkLower.contains('fee-follow-up') || titleLower.contains('fee reminder') || titleLower.contains('fee follow-up') || titleLower.contains('due today')) {
          derivedModule = 'fee_reminder';
        } else if (evtUpper == 'DISCOUNT_REQUEST_APPROVED' || evtUpper == 'DISCOUNT_REQUEST_REJECTED' || linkLower.contains('fees-portal') || titleLower.contains('discount request')) {
          derivedModule = 'fees_portal';
        } else if (evtUpper.contains('EXPENSE') || linkLower.contains('expense') || titleLower.contains('expense')) {
          derivedModule = 'expense';
        } else if (evtUpper.contains('FINANCIAL_REPORT') || linkLower.contains('financial-report') || linkLower.contains('revenue') || titleLower.contains('financial report') || titleLower.contains('settlement')) {
          derivedModule = 'financial_report';
        } else if (evtUpper == 'SALARY_DISBURSED' || linkLower.contains('salary') || titleLower.contains('salary')) {
          derivedModule = 'salary';
        } else if (evtUpper == 'ATTENDANCE_MARKED_ABSENT' || linkLower.contains('attendance') || titleLower.contains('absent') || titleLower.contains('attendance')) {
          derivedModule = 'attendance';
        } else if (evtUpper.startsWith('FEE_') || linkLower.contains('/student/fees') || linkLower.contains('fees-card') || titleLower.contains('fee')) {
          derivedModule = 'fees';
        }
      }

      final roleUpper = userRole.toUpperCase();
      final bool isTeacherOrPrincipal = roleUpper == 'TEACHER' || roleUpper == 'PRINCIPAL';
      final bool isSchoolAdmin = roleUpper == 'SCHOOL_ADMIN' || roleUpper == 'SUPER_ADMIN';
      final bool isStudentSide = !isTeacherOrPrincipal && !isSchoolAdmin;
      final path = isSchoolAdmin
          ? '/api/school/notifications/${notifId ?? 0}/read'
          : (isTeacherOrPrincipal
              ? '/api/teacher/notifications/${notifId ?? 0}/read'
              : '/api/student/notifications/${notifId ?? 0}/read');

      final uri = Uri.parse('$baseUrl$path').replace(
        queryParameters: (isStudentSide && studentId != null)
            ? {'student_id': studentId.toString()}
            : null,
      );
      final headers = {
        'Content-Type': 'application/json',
        'Authorization': 'Bearer $token',
        if (isStudentSide && studentId != null) 'X-Student-Id': studentId.toString(),
      };

      final bodyPayload = json.encode({
        'id': notifId,
        if (derivedModule.isNotEmpty) 'module': derivedModule,
        'event_key': eventKey,
        'link': link,
        'title': title,
      });

      await http.post(uri, headers: headers, body: bodyPayload).catchError((_) => http.Response('', 500));
    } catch (e) {
      debugPrint('Failed to mark notification as read: $e');
    }
  }

  static void navigateToTarget(
    dynamic notif,
    String baseUrl,
    String token,
    String userRole,
    int? studentId,
  ) {
    final title = (notif['title'] ?? '').toString().toLowerCase();
    final message = (notif['message'] ?? '').toString().toLowerCase();
    final link = (notif['link'] ?? '').toString().toLowerCase();

    final leaveService = LeaveService(baseUrl: baseUrl, token: token);

    int? notifStudentId;
    DateTime? notifDate;
    try {
      final cleanLink = link.startsWith('http') ? link : 'http://localhost$link';
      final uri = Uri.parse(cleanLink);
      final idStr = uri.queryParameters['student_id'] ?? uri.queryParameters['studentId'];
      if (idStr != null) {
        notifStudentId = int.tryParse(idStr);
      }
      if (notifStudentId == null && notif['student_id'] != null) {
        notifStudentId = int.tryParse(notif['student_id'].toString());
      }
      final dateStr = uri.queryParameters['date'] ?? notif['date'];
      if (dateStr != null) {
        notifDate = DateTime.tryParse(dateStr.toString());
      }
    } catch (e) {
      debugPrint('Failed to parse query params from notification link: $e');
    }

    // Automatically mark the notification as read in the backend DB scoped to target student
    _markNotificationAsRead(notif, baseUrl, token, userRole, notifStudentId ?? studentId);

    final eventKey = (notif['event_key'] ?? '').toString();
    if (eventKey.isNotEmpty) {
      final routed = _screenForEvent(
        eventKey, baseUrl, token, userRole, notifStudentId ?? studentId, leaveService, targetDate: notifDate,
      );
      if (routed != null) {
        MyApp.navigatorKey.currentState?.push(
          MaterialPageRoute(builder: (context) => routed),
        );
        return;
      }
    }

    Widget targetScreen;
    if (eventKey == 'CLASS_TEACHER_ASSIGNED' || title.contains('class teacher') || message.contains('class teacher')) {
      targetScreen = NotificationCenterScreen(
        baseUrl: baseUrl,
        token: token,
        studentId: notifStudentId ?? studentId,
        userRole: userRole,
      );
    } else if (link == '/notice' || link.contains('notice') || link.contains('announcement') || eventKey == 'ANNOUNCEMENT_PUBLISHED' || eventKey == NotificationEvent.announcementPublished) {
      targetScreen = NoticeScreen(
        baseUrl: baseUrl,
        token: token,
        userRole: userRole,
        studentId: notifStudentId ?? studentId,
      );
    } else if (userRole.toUpperCase() == 'TEACHER' && (link.contains('salary') || title.contains('salary') || message.contains('salary') || eventKey == 'SALARY_DISBURSED')) {
      targetScreen = SalaryCardScreen(
        baseUrl: baseUrl,
        token: token,
      );
    } else if (link.contains('exam') || title.contains('exam') || message.contains('exam') || link.contains('examination') || title.contains('examination') || message.contains('examination')) {
      final examService = ExamService(baseUrl: baseUrl, token: token);
      targetScreen = ExamListScreen(
        examService: examService,
        userRole: userRole,
        selectedStudentId: notifStudentId ?? studentId,
      );
    } else if (link.contains('fees-portal') ||
               eventKey == 'DISCOUNT_REQUEST_APPROVED' ||
               eventKey == 'DISCOUNT_REQUEST_REJECTED' ||
               title.contains('discount request') ||
               message.contains('discount request')) {
      targetScreen = FeesPortalScreen(
        baseUrl: baseUrl,
        token: token,
        initialStudentId: notifStudentId ?? studentId,
      );
    } else if (link.contains('fees') || title.contains('fee') || message.contains('fee')) {
      targetScreen = FeesCardScreen(
        baseUrl: baseUrl,
        token: token,
        studentId: notifStudentId ?? studentId,
      );
    } else if (link.contains('financial-report') || link.contains('financial_report') || link.contains('revenue') || title.contains('financial report') || message.contains('financial report') || eventKey == 'FINANCIAL_REPORT_APPROVAL_REQUEST') {
      targetScreen = RevenueScreen(
        reportService: FinancialReportService(
          baseUrl: baseUrl,
          token: token,
        ),
        userRole: userRole,
      );
    } else if (link.contains('expense') || title.contains('expense') || message.contains('expense') || eventKey == 'EXPENSE_APPROVAL_REQUEST') {
      targetScreen = ExpenseScreen(
        baseUrl: baseUrl,
        token: token,
        userRole: userRole,
      );
    } else if (link.contains('leaves') || title.contains('leave') || message.contains('leave') || title.contains('holiday') || message.contains('holiday')) {
      final isLeaveReqNotif = title.contains('approve') || title.contains('reject') || message.contains('approve') || message.contains('reject') || title.contains('request') || message.contains('request');
      targetScreen = LeaveListScreen(
        leaveService: leaveService,
        userRole: userRole,
        selectedStudentId: notifStudentId ?? studentId,
        initialTabIndex: isLeaveReqNotif ? 1 : 0,
      );
    } else if (link.contains('timetable') || title.contains('timetable') || message.contains('timetable')) {
      targetScreen = TimetableScreen(
        baseUrl: leaveService.baseUrl,
        token: leaveService.token,
        userRole: userRole,
        selectedStudentId: notifStudentId ?? studentId,
        targetDate: notifDate,
      );
    } else if (!title.contains('class teacher') && !message.contains('class teacher') && (link.contains('homework') || title.contains('homework') || message.contains('homework') || link.contains('assignment') || title.contains('assignment') || message.contains('assignment'))) {
      targetScreen = HomeworkListScreen(
        baseUrl: baseUrl,
        userRole: userRole,
        selectedStudentId: notifStudentId ?? studentId,
      );
    } else if (link.contains('test-series') || title.contains('test series') || message.contains('test series') || eventKey == NotificationEvent.testSeriesPublished) {
      targetScreen = TestSeriesScreen(
        baseUrl: baseUrl,
        token: token,
        userRole: userRole,
        studentId: notifStudentId ?? studentId,
      );
    } else if (link.contains('achievements') || title.toLowerCase().contains('achievement') || message.toLowerCase().contains('achievement')) {
      targetScreen = AchievementsScreen(
        baseUrl: baseUrl,
        token: token,
        userRole: userRole,
        studentId: notifStudentId ?? studentId,
      );
    } else if (link.contains('fee-reminder') || link.contains('fee-follow-up') || title.contains('fee reminder') || message.contains('fee reminder') || title.contains('fee follow-up') || message.contains('fee follow-up') || eventKey == 'FEE_FOLLOWUP_DUE_TODAY' || eventKey == NotificationEvent.feeFollowupDueToday) {
      final isDueToday = eventKey == 'FEE_FOLLOWUP_DUE_TODAY' ||
          eventKey == NotificationEvent.feeFollowupDueToday ||
          link.contains('status=due_today') ||
          title.contains('due today') ||
          message.contains('due today');
      targetScreen = FeeReminderScreen(
        service: FeeReminderService(baseUrl: baseUrl, token: token),
        userRole: userRole,
        isFeeCollector: true,
        initialStatusFilter: isDueToday ? 'DUE_TODAY' : 'ALL',
      );
    } else if (link.contains('teacher-attendance') || link.contains('tar') || title.contains('late teachers') || message.contains('were late') || eventKey == 'LATE_TEACHERS_ALERT') {
      targetScreen = PrincipalTarScreen(
        leaveService: leaveService,
      );
    } else if (link.contains('attendance') || title.contains('absent') || message.contains('absent') || eventKey.toLowerCase().contains('absent') || eventKey.toLowerCase().contains('attendance')) {
      targetScreen = AttendanceScreen(
        attendanceService: AttendanceService(baseUrl: baseUrl, token: token),
        userRole: userRole,
        selectedStudentId: notifStudentId ?? studentId,
      );
    } else {
      targetScreen = NotificationCenterScreen(
        baseUrl: leaveService.baseUrl,
        token: leaveService.token,
        studentId: notifStudentId ?? studentId,
        userRole: userRole,
      );
    }

    MyApp.navigatorKey.currentState?.push(
      MaterialPageRoute(builder: (context) => targetScreen),
    );
  }

  /// Map a catalog event key to its destination screen.
  ///
  /// Returns null for events with no meaningful destination (a completed
  /// download, a subscription change that only concerns the web console), which
  /// lets the caller fall through to the legacy matching rather than pushing
  /// an arbitrary screen.
  static Widget? _screenForEvent(
    String eventKey,
    String baseUrl,
    String token,
    String userRole,
    int? studentId,
    LeaveService leaveService, {
    DateTime? targetDate,
  }) {
    switch (eventKey) {
      case 'CLASS_TEACHER_ASSIGNED':
        return NotificationCenterScreen(
          baseUrl: baseUrl,
          token: token,
          studentId: studentId,
          userRole: userRole,
        );

      case NotificationEvent.leaveRequestSubmitted:
      case NotificationEvent.leaveCancelledByApplicant:
        return LeaveListScreen(
          leaveService: leaveService,
          userRole: userRole,
          selectedStudentId: studentId,
          initialTabIndex: 1,
        );

      case NotificationEvent.leaveApproved:
      case NotificationEvent.leaveRejected:
      case NotificationEvent.leaveCancelledByAdmin:
        return LeaveListScreen(
          leaveService: leaveService,
          userRole: userRole,
          selectedStudentId: studentId,
          initialTabIndex: 1,
        );

      case NotificationEvent.holidayAnnounced:
        return LeaveListScreen(
          leaveService: leaveService,
          userRole: userRole,
          selectedStudentId: studentId,
          initialTabIndex: 0,
        );

      case NotificationEvent.homeworkAssigned:
      case NotificationEvent.homeworkDueReminder:
        return HomeworkListScreen(
          baseUrl: baseUrl,
          userRole: userRole,
          selectedStudentId: studentId,
        );

      case NotificationEvent.testSeriesPublished:
        return TestSeriesScreen(
          baseUrl: baseUrl,
          token: token,
          userRole: userRole,
          studentId: studentId,
        );

      case NotificationEvent.timetableUpdated:
      case NotificationEvent.substituteAssigned:
        return TimetableScreen(
          baseUrl: baseUrl,
          token: token,
          userRole: userRole,
          selectedStudentId: studentId,
          targetDate: targetDate,
        );

      case NotificationEvent.examScheduled:
      case NotificationEvent.examSchemePublished:
      case NotificationEvent.examSchemeUnpublished:
      case NotificationEvent.examAdmitCardPublished:
      case NotificationEvent.examAdmitCardUnpublished:
      case NotificationEvent.examResultPublished:
      case NotificationEvent.examStartsTomorrow:
        return ExamListScreen(
          examService: ExamService(baseUrl: baseUrl, token: token),
          userRole: userRole,
          selectedStudentId: studentId,
        );

      case NotificationEvent.feeAdmissionAdded:
      case NotificationEvent.feeAnnualAdded:
      case NotificationEvent.feeTransportGenerated:
      case NotificationEvent.feePaymentRecorded:
      case NotificationEvent.feePaymentReverted:
      case NotificationEvent.feePenaltyApplied:
      case NotificationEvent.feeDueReminder:
        return FeesCardScreen(
          baseUrl: baseUrl,
          token: token,
          studentId: studentId,
        );

      case NotificationEvent.feeFollowupDueToday:
        return FeeReminderScreen(
          service: FeeReminderService(baseUrl: baseUrl, token: token),
          userRole: userRole,
          isFeeCollector: true,
          initialStatusFilter: 'DUE_TODAY',
        );
      case NotificationEvent.feeFollowupOverdue:
        return FeeReminderScreen(
          service: FeeReminderService(baseUrl: baseUrl, token: token),
          userRole: userRole,
          isFeeCollector: true,
          initialStatusFilter: 'OVERDUE',
        );

      case 'DISCOUNT_REQUEST_APPROVED':
      case 'DISCOUNT_REQUEST_REJECTED':
        return FeesPortalScreen(
          baseUrl: baseUrl,
          token: token,
          initialStudentId: studentId,
        );

      case 'SALARY_DISBURSED':
        return SalaryCardScreen(
          baseUrl: baseUrl,
          token: token,
        );

      case NotificationEvent.achievementAttendanceAward:
      case NotificationEvent.achievementAcademicTopper:
      case 'ACHIEVEMENT_UNLOCKED':
      case 'ACHIEVEMENT_GENERATED':
        return AchievementsScreen(
          baseUrl: baseUrl,
          token: token,
          userRole: userRole,
          studentId: studentId,
        );

      case NotificationEvent.attendanceMarkedAbsent:
      case 'ATTENDANCE_ABSENT':
        return AttendanceScreen(
          attendanceService: AttendanceService(baseUrl: baseUrl, token: token),
          userRole: userRole,
          selectedStudentId: studentId,
        );

      case NotificationEvent.lateTeachersAlert:
      case 'TAR_REPORT':
        return PrincipalTarScreen(
          leaveService: leaveService,
        );

      case NotificationEvent.announcementPublished:
        return NoticeScreen(
          baseUrl: baseUrl,
          token: token,
          userRole: userRole,
          studentId: studentId,
        );

      case NotificationEvent.attendanceNotMarkedReminder:
        // No dedicated mobile screen yet; NotificationCenterScreen shows full message.
        return NotificationCenterScreen(
          baseUrl: baseUrl,
          token: token,
          studentId: studentId,
          userRole: userRole,
        );

      default:
        return null;
    }
  }

  static Future<void> showDownloadNotification({
    required String title,
    required String fileName,
    required List<int> bytes,
  }) async {
    _lastDownloadedBytes = Uint8List.fromList(bytes);
    _lastDownloadedFileName = fileName;

    final NotificationDetails platformDetails = NotificationDetails(
      android: androidDetailsFor(NotificationCategory.system),
    );

    final payload = json.encode({
      'type': 'download_complete',
      'event_key': NotificationEvent.fileDownloadComplete,
      'category': NotificationCategory.system.id,
      'fileName': fileName,
    });

    final int id = DateTime.now().millisecondsSinceEpoch ~/ 1000;

    await _flutterLocalNotificationsPlugin.show(
      id: id,
      title: '📥 $title',
      body: 'Tap to open $fileName',
      notificationDetails: platformDetails,
      payload: payload,
    );
  }

  static Future<void> showNotification(dynamic notif, {int? badgeCount}) async {
    final prefs = await SharedPreferences.getInstance();
    final userRole = prefs.getString('user_role')?.toUpperCase() ?? '';

    // Suppress leave notifications for SCHOOL_ADMIN in mobile app
    if (userRole == 'SCHOOL_ADMIN') {
      final catStr = (notif['category'] ?? '').toString().toUpperCase();
      final evtStr = (notif['event_key'] ?? '').toString().toUpperCase();
      final linkStr = (notif['link'] ?? notif['target_screen'] ?? '').toString().toLowerCase();
      final titleStr = (notif['title'] ?? '').toString().toLowerCase();
      final msgStr = (notif['message'] ?? '').toString().toLowerCase();
      if (catStr == 'LEAVE' ||
          catStr == 'LEAVE_MANAGEMENT' ||
          evtStr.contains('LEAVE') ||
          linkStr.contains('leave') ||
          titleStr.contains('leave') ||
          msgStr.contains('leave')) {
        return;
      }
    }

    final schoolName = prefs.getString('school_name') ?? 'Shiksha Pilot';

    final rawTitle = (notif['title'] ?? '').toString().trim();
    final title = rawTitle.isNotEmpty ? rawTitle : schoolName;
    final message = notif['message'] ?? '';

    final int? parsedNotifId = notif['id'] is int
        ? notif['id'] as int
        : int.tryParse(notif['id']?.toString() ?? '');
    if (parsedNotifId != null && parsedNotifId > 0) {
      if (await isDelivered(parsedNotifId)) {
        return;
      }
      await markDelivered(parsedNotifId, userRole: prefs.getString('user_role'));
    }

    final int id = (parsedNotifId != null && parsedNotifId > 0)
        ? parsedNotifId
        : DateTime.now().millisecondsSinceEpoch ~/ 1000;

    final category = NotificationCategory.byId(notif['category']?.toString());
    final NotificationDetails platformChannelSpecifics =
        NotificationDetails(android: androidDetailsFor(category, badgeCount: badgeCount));

    await _flutterLocalNotificationsPlugin.show(
      id: id,
      title: title,
      body: message,
      notificationDetails: platformChannelSpecifics,
      payload: json.encode(notif),
    );
  }
}
