import 'package:flutter/material.dart';
import 'dart:convert';
import 'package:school_hub/services/http_service.dart' as http;
import 'notice_screen.dart';
import 'timetable_screen.dart';
import 'leave_list_screen.dart';
import '../services/leave_service.dart';
import 'exam_list_screen.dart';
import 'exam_detail_screen.dart';
import '../services/exam_service.dart';
import 'fees_card_screen.dart';
import 'fees_portal_screen.dart';
import 'salary_card_screen.dart';
import 'homework_list_screen.dart';
import 'achievements_screen.dart';
import 'attendance_screen.dart';
import '../services/attendance_service.dart';
import 'principal_tar_screen.dart';
import 'fee_reminder_screen.dart';
import '../services/fee_reminder_service.dart';
import 'expense_screen.dart';
import 'revenue_screen.dart';
import '../services/financial_report_service.dart';

class NotificationCenterScreen extends StatefulWidget {
  final String baseUrl;
  final String token;
  final int? studentId;
  final String? userRole;
  final bool isEmbedded;

  const NotificationCenterScreen({
    Key? key,
    required this.baseUrl,
    required this.token,
    this.studentId,
    this.userRole,
    this.isEmbedded = false,
  }) : super(key: key);

  @override
  State<NotificationCenterScreen> createState() => _NotificationCenterScreenState();
}

class _NotificationCenterScreenState extends State<NotificationCenterScreen> {
  final ScrollController _scrollController = ScrollController();
  List<dynamic> _notifications = [];
  bool _isLoading = true;
  bool _isLoadingMore = false;
  bool _hasMore = true;
  int _offset = 0;
  final int _limit = 10;
  String _errorText = '';

  bool get _isStudentSide {
    final role = (widget.userRole ?? '').toUpperCase();
    if (role == 'STUDENT' || role == 'PARENT') return true;
    if (role == 'TEACHER' || role == 'PRINCIPAL' || role == 'SCHOOL_ADMIN' || role == 'SUPER_ADMIN') {
      return false;
    }
    return widget.studentId != null;
  }

  String get _notificationsBasePath {
    if (_isStudentSide) return '/api/student/notifications';
    final role = (widget.userRole ?? '').toUpperCase();
    if (role == 'TEACHER' || role == 'PRINCIPAL') {
      return '/api/teacher/notifications';
    }
    return '/api/school/notifications';
  }

  Map<String, String>? get _studentQueryParams =>
      (_isStudentSide && widget.studentId != null)
          ? {'student_id': widget.studentId.toString()}
          : null;

  String get _effectiveRoleForChildScreen {
    final role = (widget.userRole ?? '').trim();
    if (role.isNotEmpty) return role;
    return widget.studentId != null ? 'PARENT' : 'TEACHER';
  }

  int? _studentIdForNotif(dynamic notif) {
    if (widget.studentId != null) return widget.studentId;
    if (!_isStudentSide) return null;
    final raw = notif?['student_id'];
    if (raw is int) return raw;
    return int.tryParse(raw?.toString() ?? '');
  }

  @override
  void initState() {
    super.initState();
    _initAndMarkRead();
    _scrollController.addListener(_onScroll);
  }

  Future<void> _initAndMarkRead() async {
    await _fetchInitialNotifications();
    await _markAllRead();
  }

  @override
  void dispose() {
    _scrollController.dispose();
    super.dispose();
  }

  void _onScroll() {
    if (_scrollController.position.pixels >= _scrollController.position.maxScrollExtent - 100 &&
        !_isLoadingMore &&
        !_isLoading &&
        _hasMore) {
      _fetchMoreNotifications();
    }
  }

  Future<void> _fetchInitialNotifications() async {
    setState(() {
      _isLoading = true;
      _errorText = '';
      _offset = 0;
      _hasMore = true;
      _notifications = [];
    });
    try {
      final role = (widget.userRole ?? '').toUpperCase();
      final uri = Uri.parse('${widget.baseUrl}$_notificationsBasePath').replace(
        queryParameters: {
          'limit': '$_limit',
          'offset': '0',
          if (_studentQueryParams != null) ..._studentQueryParams!,
        },
      );
      final response = await http.get(
        uri,
        headers: {
          'Content-Type': 'application/json',
          'Authorization': 'Bearer ${widget.token}',
          if (_isStudentSide && widget.studentId != null) 'X-Student-Id': widget.studentId.toString(),
        },
      );

      if (response.statusCode == 200) {
        final decoded = json.decode(response.body);
        List<dynamic> fetched = [];
        if (decoded['data'] is List) {
          fetched = decoded['data'];
        } else if (decoded['data'] is Map && decoded['data']['notifications'] != null) {
          fetched = decoded['data']['notifications'];
        }
        // Exclude announcements: they have their own Notice feature with dedicated unread badge
        fetched = fetched.where((n) {
          final linkStr = (n['link'] ?? '').toString().toLowerCase();
          final catStr = (n['category'] ?? '').toString().toUpperCase();
          final evtStr = (n['event_key'] ?? '').toString().toUpperCase();
          final titleStr = (n['title'] ?? '').toString().toLowerCase();
          if (linkStr == '/notice' || linkStr.contains('notice') || catStr == 'ANNOUNCEMENT' || evtStr == 'ANNOUNCEMENT_PUBLISHED') {
            return false;
          }
          if (role == 'SCHOOL_ADMIN' &&
              (catStr == 'LEAVE' ||
                  evtStr.contains('LEAVE') ||
                  linkStr.contains('leave') ||
                  evtStr == 'FEE_FOLLOWUP_DUE_TODAY' ||
                  evtStr == 'FEE_FOLLOWUP_OVERDUE' ||
                  titleStr.contains('fee follow-up') ||
                  titleStr.contains('fee reminder'))) {
            return false;
          }
          return true;
        }).toList();

        setState(() {
          _notifications = fetched;
          _isLoading = false;
          _offset = fetched.length;
          if (fetched.length < _limit) {
            _hasMore = false;
          }
        });
      } else {
        setState(() {
          _errorText = 'Failed to load notifications';
          _isLoading = false;
        });
      }
    } catch (e) {
      setState(() {
        _errorText = http.formatErrorMessage(e, fallback: 'Unable to load notifications.');
        _isLoading = false;
      });
    }
  }

  Future<void> _fetchMoreNotifications() async {
    if (_isLoadingMore || !_hasMore) return;
    setState(() {
      _isLoadingMore = true;
    });

    try {
      final role = (widget.userRole ?? '').toUpperCase();
      final uri = Uri.parse('${widget.baseUrl}$_notificationsBasePath').replace(
        queryParameters: {
          'limit': '$_limit',
          'offset': '$_offset',
          if (_studentQueryParams != null) ..._studentQueryParams!,
        },
      );
      final response = await http.get(
        uri,
        headers: {
          'Content-Type': 'application/json',
          'Authorization': 'Bearer ${widget.token}',
          if (_isStudentSide && widget.studentId != null) 'X-Student-Id': widget.studentId.toString(),
        },
      );

      if (response.statusCode == 200) {
        final decoded = json.decode(response.body);
        List<dynamic> fetched = [];
        if (decoded['data'] is List) {
          fetched = decoded['data'];
        } else if (decoded['data'] is Map && decoded['data']['notifications'] != null) {
          fetched = decoded['data']['notifications'];
        }
        // Exclude announcements
        fetched = fetched.where((n) {
          final linkStr = (n['link'] ?? '').toString().toLowerCase();
          final catStr = (n['category'] ?? '').toString().toUpperCase();
          final evtStr = (n['event_key'] ?? '').toString().toUpperCase();
          final titleStr = (n['title'] ?? '').toString().toLowerCase();
          if (linkStr == '/notice' || linkStr.contains('notice') || catStr == 'ANNOUNCEMENT' || evtStr == 'ANNOUNCEMENT_PUBLISHED') {
            return false;
          }
          if (role == 'SCHOOL_ADMIN' &&
              (catStr == 'LEAVE' ||
                  evtStr.contains('LEAVE') ||
                  linkStr.contains('leave') ||
                  evtStr == 'FEE_FOLLOWUP_DUE_TODAY' ||
                  evtStr == 'FEE_FOLLOWUP_OVERDUE' ||
                  titleStr.contains('fee follow-up') ||
                  titleStr.contains('fee reminder'))) {
            return false;
          }
          return true;
        }).toList();

        setState(() {
          _notifications.addAll(fetched);
          _offset += fetched.length;
          _isLoadingMore = false;
          if (fetched.length < _limit) {
            _hasMore = false;
          }
        });
      } else {
        setState(() {
          _isLoadingMore = false;
        });
      }
    } catch (e) {
      setState(() {
        _isLoadingMore = false;
      });
    }
  }

  Future<void> _deleteNotification(int id, int index) async {
    final deletedItem = _notifications[index];
    setState(() {
      _notifications.removeAt(index);
    });

    try {
      final uri = Uri.parse('${widget.baseUrl}$_notificationsBasePath/$id').replace(
        queryParameters: _studentQueryParams,
      );
      final response = await http.delete(
        uri,
        headers: {
          'Content-Type': 'application/json',
          'Authorization': 'Bearer ${widget.token}',
          if (_isStudentSide && widget.studentId != null) 'X-Student-Id': widget.studentId.toString(),
        },
      );

      if (response.statusCode == 200) {
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(
              content: Text('Notification permanently deleted.'),
              behavior: SnackBarBehavior.floating,
              backgroundColor: Colors.red,
              duration: Duration(seconds: 2),
            ),
          );
        }
      } else {
        if (mounted) {
          setState(() {
            _notifications.insert(index, deletedItem);
          });
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(content: Text('Failed to delete notification.'), backgroundColor: Colors.red),
          );
        }
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _notifications.insert(index, deletedItem);
        });
      }
    }
  }

  Future<void> _markAllRead() async {
    try {
      final uri = Uri.parse('${widget.baseUrl}$_notificationsBasePath/0/read').replace(
        queryParameters: _studentQueryParams,
      );
      await http.post(
        uri,
        headers: {
          'Content-Type': 'application/json',
          'Authorization': 'Bearer ${widget.token}',
          if (_isStudentSide && widget.studentId != null) 'X-Student-Id': widget.studentId.toString(),
        },
        body: json.encode({'module': 'all'}),
      );
    } catch (e) {
      // Ignore
    }
  }

  String _formatDateTime(String? createdDate) {
    if (createdDate == null || createdDate.trim().isEmpty) return '—';
    try {
      final dt = DateTime.parse(createdDate.replaceFirst(' ', 'T'));
      final months = [
        'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
        'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'
      ];
      final day = dt.day.toString().padLeft(2, '0');
      final month = months[dt.month - 1];
      final year = dt.year;

      int hour = dt.hour;
      final minute = dt.minute.toString().padLeft(2, '0');
      final ampm = hour >= 12 ? 'PM' : 'AM';
      hour = hour % 12;
      if (hour == 0) hour = 12;
      final hourStr = hour.toString().padLeft(2, '0');

      return '$day $month $year, $hourStr:$minute $ampm';
    } catch (_) {
      return createdDate;
    }
  }

  String _getDynamicNotificationHeading(dynamic notif) {
    final rawTitle = (notif['title'] ?? '').toString().trim();
    if (rawTitle.isNotEmpty) {
      return rawTitle;
    }
    final message = (notif['message'] ?? '').toString().toLowerCase();
    final link = (notif['link'] ?? '').toString().toLowerCase();

    if (link.contains('leave') || message.contains('leave')) {
      return 'Leave Notification';
    } else if (link.contains('attendance') || message.contains('attendance')) {
      return 'Attendance Notification';
    } else if (link.contains('fee') || message.contains('fee')) {
      return 'Fee Notification';
    } else if (link.contains('timetable') || message.contains('timetable')) {
      return 'Timetable Notification';
    }
    return 'Notification';
  }

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final Widget bodyContent = _isLoading
        ? const Center(child: CircularProgressIndicator(color: Colors.indigo))
        : _errorText.isNotEmpty
            ? Center(
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Text(_errorText, style: const TextStyle(color: Colors.red)),
                    const SizedBox(height: 12),
                    ElevatedButton(
                      onPressed: _fetchInitialNotifications,
                      style: ElevatedButton.styleFrom(backgroundColor: Colors.indigo),
                      child: const Text('Retry'),
                    ),
                  ],
                ),
              )
            : _notifications.isEmpty
                ? RefreshIndicator(
                    onRefresh: _fetchInitialNotifications,
                    child: SingleChildScrollView(
                      physics: const AlwaysScrollableScrollPhysics(),
                      child: Container(
                        height: MediaQuery.of(context).size.height * 0.7,
                        alignment: Alignment.center,
                        child: Column(
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: [
                            Icon(Icons.notifications_off_outlined, size: 64, color: Colors.grey.shade400),
                            const SizedBox(height: 16),
                            Text(
                              'No new notifications',
                              style: TextStyle(
                                fontSize: 16,
                                fontWeight: FontWeight.bold,
                                color: Colors.grey.shade600,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  )
                : RefreshIndicator(
                    onRefresh: _fetchInitialNotifications,
                    child: ListView.builder(
                      controller: _scrollController,
                      physics: const AlwaysScrollableScrollPhysics(parent: BouncingScrollPhysics()),
                      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                      itemCount: _notifications.length + (_isLoadingMore ? 1 : 0),
                      itemBuilder: (context, index) {
                        if (index == _notifications.length) {
                          return Container(
                            padding: const EdgeInsets.symmetric(vertical: 16),
                            child: const Row(
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                SizedBox(
                                  width: 18,
                                  height: 18,
                                  child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.indigo),
                                ),
                                SizedBox(width: 12),
                                Text(
                                  'Loading Notifications...',
                                  style: TextStyle(color: Colors.indigo, fontWeight: FontWeight.bold, fontSize: 13),
                                ),
                              ],
                            ),
                          );
                        }

                        final notif = _notifications[index];
                        final isUnread = notif['is_read'] == 0 || notif['is_read'] == false || notif['is_read'] == '0';
                        final notifId = (notif['id'] is int) ? notif['id'] as int : int.tryParse(notif['id'].toString()) ?? index;

                        return Dismissible(
                          key: Key('notif_$notifId'),
                          direction: DismissDirection.startToEnd, // Right swipe delete
                          background: Container(
                            margin: const EdgeInsets.only(bottom: 12),
                            alignment: Alignment.centerLeft,
                            padding: const EdgeInsets.only(left: 24),
                            decoration: BoxDecoration(
                              color: Colors.red.shade600,
                              borderRadius: BorderRadius.circular(12),
                            ),
                            child: const Row(
                              children: [
                                Icon(Icons.delete_forever_rounded, color: Colors.white, size: 26),
                                SizedBox(width: 8),
                                Text(
                                  'DELETE',
                                  style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold, letterSpacing: 0.8),
                                ),
                              ],
                            ),
                          ),
                          onDismissed: (direction) {
                            _deleteNotification(notifId, index);
                          },
                          child: Card(
                          margin: const EdgeInsets.only(bottom: 12),
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                          elevation: 1,
                          color: isUnread
                              ? (isDark ? const Color(0xFF1E3A8A).withOpacity(0.3) : Colors.indigo.shade50.withOpacity(0.4))
                              : (isDark ? const Color(0xFF1E293B) : Colors.white),
                          child: InkWell(
                            borderRadius: BorderRadius.circular(12),
                            onTap: () async {
                              final titleLower = (notif['title'] ?? '').toString().toLowerCase();
                              final msgLower = (notif['message'] ?? '').toString().toLowerCase();
                              final linkStr = (notif['link'] ?? '').toString().toLowerCase();

                              // Instantly mark notification as read in UI state
                              setState(() {
                                notif['is_read'] = 1;
                              });

                              final int? targetStudentIdForNotif = _studentIdForNotif(notif);
                              // Fire background API call to update notification state to read
                              try {
                                final uri = Uri.parse('${widget.baseUrl}$_notificationsBasePath/${notif['id']}/read').replace(
                                  queryParameters: (_isStudentSide && targetStudentIdForNotif != null)
                                      ? {'student_id': targetStudentIdForNotif.toString()}
                                      : null,
                                );
                                final headers = {
                                  'Content-Type': 'application/json',
                                  'Authorization': 'Bearer ${widget.token}',
                                  if (_isStudentSide && targetStudentIdForNotif != null)
                                    'X-Student-Id': targetStudentIdForNotif.toString(),
                                };
                                http.post(uri, headers: headers).catchError((_) => http.Response('', 500));
                              } catch (_) {}

                              final eventKey = (notif['event_key'] ?? '').toString();
                              final isClassTeacherNotif = eventKey == 'CLASS_TEACHER_ASSIGNED' ||
                                  titleLower.contains('class teacher') ||
                                  msgLower.contains('class teacher');
                              if (isClassTeacherNotif) {
                                // Informational only: teacher is informed via notification; no deep link/navigation
                                return;
                              }

                              final isSalaryNotif = linkStr.contains('salary') || titleLower.contains('salary') || msgLower.contains('salary') || (notif['event_key'] ?? '').toString() == 'SALARY_DISBURSED';
                              if (isSalaryNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => SalaryCardScreen(
                                      baseUrl: widget.baseUrl,
                                      token: widget.token,
                                    ),
                                  ),
                                );
                                return;
                              }

                              final isHomeworkNotif = linkStr.contains('homework') || titleLower.contains('homework') || msgLower.contains('homework') || linkStr.contains('assignment') || titleLower.contains('assignment') || msgLower.contains('assignment');
                              if (isHomeworkNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => HomeworkListScreen(
                                      baseUrl: widget.baseUrl,
                                      userRole: _effectiveRoleForChildScreen,
                                      selectedStudentId: targetStudentIdForNotif,
                                    ),
                                  ),
                                );
                                return;
                              }

                              final isAchievementNotif = linkStr.contains('achievement') || titleLower.contains('achievement') || msgLower.contains('achievement') || (notif['event_key'] ?? '').toString().contains('ACHIEVEMENT');
                              if (isAchievementNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => AchievementsScreen(
                                      baseUrl: widget.baseUrl,
                                      token: widget.token,
                                      userRole: _effectiveRoleForChildScreen,
                                      studentId: targetStudentIdForNotif,
                                    ),
                                  ),
                                );
                                return;
                              }

                              final isNoticeNotif = linkStr.contains('notice') || linkStr.contains('announcement') || titleLower.contains('notice') || titleLower.contains('announcement');
                              if (isNoticeNotif) {
                                showDialog(
                                  context: context,
                                  barrierDismissible: false,
                                  builder: (context) => const Center(child: CircularProgressIndicator()),
                                );

                                try {
                                  final noticesUri = Uri.parse('${widget.baseUrl}/api/student/announcements').replace(
                                    queryParameters: _studentQueryParams,
                                  );
                                  final headers = {
                                    'Content-Type': 'application/json',
                                    'Authorization': 'Bearer ${widget.token}',
                                    if (_isStudentSide && widget.studentId != null) 'X-Student-Id': widget.studentId.toString(),
                                  };
                                  final response = await http.get(noticesUri, headers: headers);
                                  
                                  if (Navigator.canPop(context)) {
                                    Navigator.pop(context);
                                  }

                                  if (response.statusCode == 200) {
                                    final decoded = json.decode(response.body);
                                    final List<dynamic> notices = decoded['data'] ?? decoded;
                                    
                                    final matchingNotice = notices.firstWhere(
                                      (n) => n['subject'].toString().trim().toLowerCase() == notif['title'].toString().trim().toLowerCase(),
                                      orElse: () => null,
                                    );

                                    if (matchingNotice != null) {
                                      final int noticeId = matchingNotice['id'] as int;
                                      final readUri = Uri.parse('${widget.baseUrl}/api/student/announcements/$noticeId/read').replace(
                                        queryParameters: _studentQueryParams,
                                      );
                                      await http.post(readUri, headers: headers);

                                      if (context.mounted) {
                                        Navigator.push(
                                          context,
                                          MaterialPageRoute(
                                            builder: (context) => NoticeDetailsScreen(
                                              subject: matchingNotice['subject'] ?? '',
                                              description: matchingNotice['description'] ?? '',
                                              publishDate: _formatDateTime(matchingNotice['created_at']),
                                            ),
                                          ),
                                        );
                                      }
                                    } else {
                                      if (context.mounted) {
                                        Navigator.push(
                                          context,
                                          MaterialPageRoute(
                                            builder: (context) => NoticeScreen(
                                              baseUrl: widget.baseUrl,
                                              token: widget.token,
                                              userRole: (widget.userRole != null && widget.userRole!.isNotEmpty)
                                                  ? widget.userRole!
                                                  : (widget.studentId != null ? 'PARENT' : 'STUDENT'),
                                              studentId: widget.studentId,
                                            ),
                                          ),
                                        );
                                      }
                                    }
                                  }
                                } catch (e) {
                                  if (Navigator.canPop(context)) {
                                    Navigator.pop(context);
                                  }
                                  if (context.mounted) {
                                    Navigator.push(
                                      context,
                                      MaterialPageRoute(
                                        builder: (context) => NoticeScreen(
                                          baseUrl: widget.baseUrl,
                                          token: widget.token,
                                          userRole: (widget.userRole != null && widget.userRole!.isNotEmpty)
                                              ? widget.userRole!
                                              : (widget.studentId != null ? 'PARENT' : 'STUDENT'),
                                          studentId: widget.studentId,
                                        ),
                                      ),
                                    );
                                  }
                                }
                                return;
                              }

                              final isLeaveReqNotif = titleLower.contains('approve') || titleLower.contains('reject') || msgLower.contains('approve') || msgLower.contains('reject') || titleLower.contains('request') || msgLower.contains('request');
                              final isHolidayNotif = titleLower.contains('holiday') || msgLower.contains('holiday');
                              if (linkStr.contains('leaves') || titleLower.contains('leave') || msgLower.contains('leave') || isHolidayNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => LeaveListScreen(
                                      leaveService: LeaveService(baseUrl: widget.baseUrl, token: widget.token),
                                      userRole: _effectiveRoleForChildScreen,
                                      selectedStudentId: targetStudentIdForNotif,
                                      initialTabIndex: isLeaveReqNotif ? 1 : 0,
                                    ),
                                  ),
                                );
                                return;
                              }

                              if (linkStr.contains('timetable') || titleLower.contains('timetable') || msgLower.contains('timetable')) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => TimetableScreen(
                                      baseUrl: widget.baseUrl,
                                      token: widget.token,
                                      userRole: _effectiveRoleForChildScreen,
                                      selectedStudentId: targetStudentIdForNotif,
                                    ),
                                  ),
                                );
                                return;
                              }

                              if (linkStr.contains('exams') || titleLower.contains('admit card') || msgLower.contains('admit card') || titleLower.contains('exam') || msgLower.contains('exam')) {
                                showDialog(
                                  context: context,
                                  barrierDismissible: false,
                                  builder: (context) => const Center(child: CircularProgressIndicator()),
                                );

                                try {
                                  final examService = ExamService(
                                    baseUrl: widget.baseUrl,
                                    token: widget.token,
                                  );
                                  final effectiveRole = _effectiveRoleForChildScreen;
                                  final exams = await examService.getExamsList(effectiveRole, targetStudentIdForNotif);
                                  
                                  if (Navigator.canPop(context)) {
                                    Navigator.pop(context);
                                  }

                                  dynamic targetExam;
                                  final cleanNotifTitle = notif['title']
                                      .toString()
                                      .replaceAll(RegExp(r'\s*-\s*(Exam Scheme|Admit Card|Report Card|Exam Scheme Update|Admit Card Update).*$', caseSensitive: false), '')
                                      .trim()
                                      .toLowerCase();

                                  for (final e in exams) {
                                    final eName = (e['name'] ?? '').toString().trim().toLowerCase();
                                    if (eName == cleanNotifTitle || cleanNotifTitle.contains(eName) || (eName.isNotEmpty && cleanNotifTitle.startsWith(eName))) {
                                      targetExam = e;
                                      break;
                                    }
                                    final subTests = (e['sub_tests'] as List<dynamic>?) ?? [];
                                    for (final st in subTests) {
                                      final stName = (st['name'] ?? '').toString().trim().toLowerCase();
                                      if (stName == cleanNotifTitle || cleanNotifTitle.contains(stName) || (stName.isNotEmpty && cleanNotifTitle.startsWith(stName))) {
                                        targetExam = st;
                                        break;
                                      }
                                    }
                                    if (targetExam != null) break;
                                  }

                                  if (context.mounted) {
                                    if (targetExam != null) {
                                      Navigator.push(
                                        context,
                                        MaterialPageRoute(
                                          builder: (context) => ExamDetailScreen(
                                            examService: examService,
                                            examId: targetExam['id'] as int,
                                            examName: targetExam['name'] ?? 'Exam Detail',
                                            userRole: effectiveRole,
                                            studentId: targetStudentIdForNotif,
                                          ),
                                        ),
                                      );
                                    } else {
                                      Navigator.push(
                                        context,
                                        MaterialPageRoute(
                                          builder: (context) => ExamListScreen(
                                            examService: examService,
                                            userRole: effectiveRole,
                                            selectedStudentId: targetStudentIdForNotif,
                                          ),
                                        ),
                                      );
                                    }
                                  }
                                } catch (_) {
                                  if (Navigator.canPop(context)) {
                                    Navigator.pop(context);
                                  }
                                  if (context.mounted) {
                                    Navigator.push(
                                      context,
                                      MaterialPageRoute(
                                        builder: (context) => ExamListScreen(
                                          examService: ExamService(
                                            baseUrl: widget.baseUrl,
                                            token: widget.token,
                                          ),
                                          userRole: _effectiveRoleForChildScreen,
                                          selectedStudentId: targetStudentIdForNotif,
                                        ),
                                      ),
                                    );
                                  }
                                }
                                return;
                              }

                              final isFeeReminderNotif = linkStr.contains('fee-reminder') ||
                                  linkStr.contains('fee-follow-up') ||
                                  titleLower.contains('fee reminder') ||
                                  titleLower.contains('fee follow-up') ||
                                  (notif['event_key'] ?? '').toString() == 'FEE_FOLLOWUP_DUE_TODAY';
                              if (isFeeReminderNotif) {
                                final isDueToday = (notif['event_key'] ?? '').toString().toUpperCase() == 'FEE_FOLLOWUP_DUE_TODAY' ||
                                    linkStr.contains('status=due_today') ||
                                    titleLower.contains('due today') ||
                                    msgLower.contains('due today');
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => FeeReminderScreen(
                                      service: FeeReminderService(baseUrl: widget.baseUrl, token: widget.token),
                                      userRole: widget.userRole ?? 'TEACHER',
                                      isFeeCollector: true,
                                      initialStatusFilter: isDueToday ? 'DUE_TODAY' : 'ALL',
                                    ),
                                  ),
                                );
                                return;
                              }

                              final isExpenseNotif = linkStr.contains('expense') ||
                                  titleLower.contains('expense') ||
                                  msgLower.contains('expense') ||
                                  (notif['event_key'] ?? '').toString().toUpperCase() == 'EXPENSE_APPROVAL_REQUEST';
                              if (isExpenseNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => ExpenseScreen(
                                      baseUrl: widget.baseUrl,
                                      token: widget.token,
                                      userRole: widget.userRole,
                                    ),
                                  ),
                                );
                                return;
                              }

                              final isFinancialReportNotif = linkStr.contains('financial-report') ||
                                  linkStr.contains('financial_report') ||
                                  linkStr.contains('revenue') ||
                                  titleLower.contains('financial report') ||
                                  msgLower.contains('financial report') ||
                                  titleLower.contains('settlement') ||
                                  msgLower.contains('settlement') ||
                                  (notif['event_key'] ?? '').toString().toUpperCase() == 'FINANCIAL_REPORT_APPROVAL_REQUEST';
                              if (isFinancialReportNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => RevenueScreen(
                                      reportService: FinancialReportService(
                                        baseUrl: widget.baseUrl,
                                        token: widget.token,
                                      ),
                                      userRole: widget.userRole ?? 'TEACHER',
                                    ),
                                  ),
                                );
                                return;
                              }

                              if (linkStr.contains('fees-portal') ||
                                  (notif['event_key'] ?? '').toString() == 'DISCOUNT_REQUEST_APPROVED' ||
                                  (notif['event_key'] ?? '').toString() == 'DISCOUNT_REQUEST_REJECTED' ||
                                  titleLower.contains('discount request') ||
                                  msgLower.contains('discount request')) {
                                int? targetStudentId;
                                try {
                                  final cleanLink = linkStr.startsWith('http') ? linkStr : 'http://localhost$linkStr';
                                  final uri = Uri.parse(cleanLink);
                                  final idStr = uri.queryParameters['student_id'] ?? uri.queryParameters['studentId'];
                                  if (idStr != null) targetStudentId = int.tryParse(idStr);
                                } catch (_) {}
                                if (targetStudentId == null && notif['student_id'] != null) {
                                  targetStudentId = int.tryParse(notif['student_id'].toString());
                                }
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => FeesPortalScreen(
                                      baseUrl: widget.baseUrl,
                                      token: widget.token,
                                      initialStudentId: targetStudentId,
                                    ),
                                  ),
                                );
                                return;
                              }

                              if (linkStr.contains('fees') || titleLower.contains('fee') || msgLower.contains('fee')) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => FeesCardScreen(
                                      baseUrl: widget.baseUrl,
                                      token: widget.token,
                                      studentId: targetStudentIdForNotif,
                                    ),
                                  ),
                                );
                                return;
                              }

                              final isTarNotif = linkStr.contains('teacher-attendance') ||
                                  linkStr.contains('tar') ||
                                  titleLower.contains('late teachers') ||
                                  msgLower.contains('were late') ||
                                  (notif['event_key'] ?? '').toString().toUpperCase() == 'LATE_TEACHERS_ALERT';
                              if (isTarNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => PrincipalTarScreen(
                                      leaveService: LeaveService(baseUrl: widget.baseUrl, token: widget.token),
                                    ),
                                  ),
                                );
                                return;
                              }

                              final isAttendanceNotif = linkStr.contains('attendance') ||
                                  titleLower.contains('absent') ||
                                  msgLower.contains('absent') ||
                                  (notif['event_key'] ?? '').toString().toUpperCase() == 'ATTENDANCE_MARKED_ABSENT';
                              if (isAttendanceNotif) {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) => AttendanceScreen(
                                      attendanceService: AttendanceService(baseUrl: widget.baseUrl, token: widget.token),
                                      userRole: _effectiveRoleForChildScreen,
                                      selectedStudentId: targetStudentIdForNotif,
                                    ),
                                  ),
                                );
                                return;
                              }

                              showDialog(
                                context: context,
                                barrierDismissible: false,
                                builder: (context) => const Center(child: CircularProgressIndicator()),
                              );

                              try {
                                final noticesUri = Uri.parse('${widget.baseUrl}/api/student/announcements').replace(
                                  queryParameters: _studentQueryParams,
                                );
                                final headers = {
                                  'Content-Type': 'application/json',
                                  'Authorization': 'Bearer ${widget.token}',
                                  if (_isStudentSide && widget.studentId != null) 'X-Student-Id': widget.studentId.toString(),
                                };
                                final response = await http.get(noticesUri, headers: headers);
                                
                                if (Navigator.canPop(context)) {
                                  Navigator.pop(context);
                                }

                                if (response.statusCode == 200) {
                                  final decoded = json.decode(response.body);
                                  final List<dynamic> notices = decoded['data'] ?? decoded;
                                  
                                  final matchingNotice = notices.firstWhere(
                                    (n) => n['subject'].toString().trim().toLowerCase() == notif['title'].toString().trim().toLowerCase(),
                                    orElse: () => null,
                                  );

                                  if (matchingNotice != null) {
                                    final int noticeId = matchingNotice['id'] as int;
                                    final readUri = Uri.parse('${widget.baseUrl}/api/student/announcements/$noticeId/read').replace(
                                      queryParameters: _studentQueryParams,
                                    );
                                    await http.post(readUri, headers: headers);

                                    if (context.mounted) {
                                      Navigator.push(
                                        context,
                                        MaterialPageRoute(
                                          builder: (context) => NoticeDetailsScreen(
                                            subject: matchingNotice['subject'] ?? '',
                                            description: matchingNotice['description'] ?? '',
                                            publishDate: _formatDateTime(matchingNotice['created_at']),
                                          ),
                                        ),
                                      );
                                    }
                                  } else {
                                    if (context.mounted) {
                                      Navigator.push(
                                        context,
                                        MaterialPageRoute(
                                          builder: (context) => NoticeScreen(
                                            baseUrl: widget.baseUrl,
                                            token: widget.token,
                                            userRole: (widget.userRole != null && widget.userRole!.isNotEmpty)
                                                ? widget.userRole!
                                                : (widget.studentId != null ? 'PARENT' : 'STUDENT'),
                                            studentId: widget.studentId,
                                          ),
                                        ),
                                      );
                                    }
                                  }
                                }
                              } catch (e) {
                                if (Navigator.canPop(context)) {
                                  Navigator.pop(context);
                                }
                                if (context.mounted) {
                                  Navigator.push(
                                    context,
                                    MaterialPageRoute(
                                      builder: (context) => NoticeScreen(
                                        baseUrl: widget.baseUrl,
                                        token: widget.token,
                                        userRole: (widget.userRole != null && widget.userRole!.isNotEmpty)
                                            ? widget.userRole!
                                            : (widget.studentId != null ? 'PARENT' : 'STUDENT'),
                                        studentId: widget.studentId,
                                      ),
                                    ),
                                  );
                                }
                              }
                            },
                            child: Padding(
                              padding: const EdgeInsets.all(16.0),
                              child: Row(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Container(
                                    padding: const EdgeInsets.all(8),
                                    decoration: BoxDecoration(
                                      color: isUnread ? Colors.indigo.shade100 : Colors.grey.shade100,
                                      shape: BoxShape.circle,
                                    ),
                                    child: Icon(
                                      notif['title'].toString().contains('Fee')
                                          ? Icons.payments_rounded
                                          : Icons.notifications_rounded,
                                      color: isUnread ? Colors.indigo : Colors.grey.shade600,
                                      size: 20,
                                    ),
                                  ),
                                  const SizedBox(width: 14),
                                  Expanded(
                                    child: Column(
                                      crossAxisAlignment: CrossAxisAlignment.start,
                                      children: [
                                        Row(
                                          mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                          children: [
                                            Expanded(
                                              child: Text(
                                                _getDynamicNotificationHeading(notif),
                                                style: TextStyle(
                                                  fontSize: 15,
                                                  fontWeight: isUnread ? FontWeight.w800 : FontWeight.bold,
                                                  color: isDark ? Colors.white : Colors.black87,
                                                ),
                                              ),
                                            ),
                                            if (isUnread)
                                              Container(
                                                width: 8,
                                                height: 8,
                                                decoration: const BoxDecoration(
                                                  color: Colors.red,
                                                  shape: BoxShape.circle,
                                                ),
                                              ),
                                          ],
                                        ),
                                        const SizedBox(height: 6),
                                        Text(
                                          notif['message'] ?? '',
                                          style: TextStyle(
                                            fontSize: 13.5,
                                            color: isDark ? const Color(0xFFCBD5E1) : Colors.grey.shade700,
                                            height: 1.3,
                                          ),
                                        ),
                                        const SizedBox(height: 10),
                                        Text(
                                          _formatDateTime(notif['created_at']),
                                          style: TextStyle(
                                            fontSize: 11,
                                            color: Colors.grey.shade500,
                                            fontWeight: FontWeight.bold,
                                          ),
                                        ),
                                      ],
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        ),
                      );
                    },
                  ),
                );

    if (widget.isEmbedded) {
      return bodyContent;
    }

    return Scaffold(
      backgroundColor: isDark ? const Color(0xFF0F172A) : const Color(0xFFF8FAFC),
      appBar: AppBar(
        title: Text(
          'Notifications',
          style: TextStyle(fontWeight: FontWeight.w900, color: isDark ? Colors.white : Colors.black87),
        ),
        backgroundColor: isDark ? const Color(0xFF1E293B) : Colors.white,
        elevation: 0,
        iconTheme: IconThemeData(color: isDark ? Colors.white : Colors.black87),
      ),
      body: bodyContent,
    );
  }
}
