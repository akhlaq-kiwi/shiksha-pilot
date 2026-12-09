import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:path_provider/path_provider.dart';
import 'package:pdf/pdf.dart';
import 'package:printing/printing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:school_hub/services/http_service.dart' as http;
import '../services/attendance_service.dart';
import '../services/notification_helper.dart';
import '../utils/attendance_register_pdf.dart';
import '../utils/class_formatter.dart';
import '../widgets/profile_avatar_view.dart';

class AttendanceScreen extends StatefulWidget {
  final AttendanceService attendanceService;
  final String userRole; // 'PARENT' or 'STUDENT' or 'TEACHER'
  final int? selectedStudentId; // Relevant for PARENT role
  final bool isPrincipal;

  const AttendanceScreen({
    Key? key,
    required this.attendanceService,
    required this.userRole,
    this.selectedStudentId,
    this.isPrincipal = false,
  }) : super(key: key);

  @override
  State<AttendanceScreen> createState() => _AttendanceScreenState();
}

class _AttendanceScreenState extends State<AttendanceScreen> {
  // Common States
  String? _teacherErrorText;
  String? _studentErrorText;
  bool _hasUserPickedDate = false;

  // Student States
  List<dynamic> _studentRecords = [];
  bool _isLoadingStudent = true;
  late DateTime _studentToday;
  late DateTime _academicYearStart;
  late PageController _studentMonthPageController;
  int _studentMonthPageIndex = 500;

  // Teacher States
  List<dynamic> _classes = [];
  int? _selectedClassId;
  String _selectedClassName = '';
  List<dynamic> _students = [];
  Map<int, String> _tempAttendance = {}; // studentId -> status ('Present' | 'Absent' | 'Leave')
  bool _isLoadingTeacherData = false;
  bool _isTeacherSubmitting = false;
  bool _isSubmittedForSelectedDate = false;
  bool _isLoadingAttendanceForDate = false;
  bool _isExportingRegister = false;
  bool _isPrincipal = false;
  Map<String, dynamic>? _workingAcademicYear;
  late DateTime _teacherToday;
  late DateTime _teacherAcademicYearStart;
  DateTime? _teacherAcademicYearEnd;
  late int _teacherTotalDays;
  late PageController _teacherPageController;
  int _teacherCurrentPageIndex = 0;
  DateTime? _teacherSelectedDate;
  List<dynamic> _holidays = [];
  int? _highlightedStudentId;
  final ScrollController _teacherListScrollController = ScrollController();

  @override
  void initState() {
    super.initState();
    final now = DateTime.now();

    // Determine Academic Year Bounds (April 1st to March 31st)
    DateTime ayStart;
    if (now.month >= 4) {
      ayStart = DateTime(now.year, 4, 1);
    } else {
      ayStart = DateTime(now.year - 1, 4, 1);
    }

    final roleUpper = widget.userRole.toUpperCase();
    final isTeacherRole = roleUpper == 'TEACHER' || roleUpper == 'PRINCIPAL';
    _isPrincipal = widget.isPrincipal || roleUpper == 'PRINCIPAL';
    _syncPrincipalFlag();

    if (isTeacherRole) {
      _teacherToday = DateTime(now.year, now.month, now.day);
      _teacherAcademicYearStart = ayStart;
      _teacherTotalDays = _teacherToday.difference(_teacherAcademicYearStart).inDays + 1;
      _teacherCurrentPageIndex = _teacherTotalDays - 1;
      _teacherSelectedDate = _teacherToday;
      _teacherPageController = PageController(initialPage: _teacherCurrentPageIndex);

      _loadTeacherData();
    } else {
      _studentToday = DateTime(now.year, now.month, now.day);
      _academicYearStart = ayStart;
      _studentMonthPageIndex = 500;
      _studentMonthPageController = PageController(initialPage: 500);

      _markAttendanceNotificationsRead();
      _loadStudentData();
    }
  }

  Future<void> _syncPrincipalFlag() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final roleUpper = widget.userRole.toUpperCase();
      final isPrin = widget.isPrincipal ||
          roleUpper == 'PRINCIPAL' ||
          (prefs.getBool('is_principal') == true);
      if (mounted && isPrin != _isPrincipal) {
        setState(() {
          _isPrincipal = isPrin;
        });
      }
    } catch (_) {}
  }

  DateTime? _parseYmdDate(String? raw) {
    if (raw == null || raw.trim().isEmpty) return null;
    final clean = raw.trim().split(' ')[0].split('T')[0];
    final parsed = DateTime.tryParse(clean);
    if (parsed == null) return null;
    return DateTime(parsed.year, parsed.month, parsed.day);
  }

  DateTime get _teacherMaxSelectableDate {
    final end = _teacherAcademicYearEnd;
    if (end != null && end.isBefore(_teacherToday)) {
      return end;
    }
    return _teacherToday;
  }

  void _applyAcademicYearBounds(String? startRaw, String? endRaw) {
    final parsedStart = _parseYmdDate(startRaw);
    final parsedEnd = _parseYmdDate(endRaw);
    if (parsedStart == null) return;

    final maxDate = (parsedEnd != null && parsedEnd.isBefore(_teacherToday))
        ? parsedEnd
        : _teacherToday;
    final safeStart = parsedStart.isAfter(maxDate) ? maxDate : parsedStart;
    final totalDays = maxDate.difference(safeStart).inDays + 1;
    final safeTotalDays = totalDays > 0 ? totalDays : 1;

    DateTime selected = (_hasUserPickedDate && _teacherSelectedDate != null)
        ? _teacherSelectedDate!
        : maxDate;
    if (selected.isBefore(safeStart)) selected = safeStart;
    if (selected.isAfter(maxDate)) selected = maxDate;
    final targetIdx = selected.difference(safeStart).inDays.clamp(0, safeTotalDays - 1);

    if (!mounted) return;
    if (!_teacherPageController.hasClients) {
      _teacherPageController.dispose();
      _teacherPageController = PageController(initialPage: targetIdx);
    }
    setState(() {
      _teacherAcademicYearStart = safeStart;
      _teacherAcademicYearEnd = parsedEnd;
      _teacherTotalDays = safeTotalDays;
      _teacherSelectedDate = selected;
      _teacherCurrentPageIndex = targetIdx;
    });
    if (_teacherPageController.hasClients) {
      _teacherPageController.jumpToPage(targetIdx);
    }
  }

  Future<void> _markAttendanceNotificationsRead() async {
    try {
      final roleUpper = widget.userRole.toUpperCase();
      if (roleUpper == 'TEACHER' || roleUpper == 'PRINCIPAL' || roleUpper == 'SCHOOL_ADMIN' || roleUpper == 'SUPER_ADMIN') {
        return;
      }
      final token = widget.attendanceService.token;
      if (token.isEmpty) return;
      final uri = Uri.parse('${widget.attendanceService.baseUrl}/api/student/notifications/0/read').replace(
        queryParameters: widget.selectedStudentId != null
            ? {'student_id': widget.selectedStudentId.toString()}
            : null,
      );
      await http.post(
        uri,
        headers: {
          'Content-Type': 'application/json',
          'Authorization': 'Bearer $token',
          if (widget.selectedStudentId != null) 'X-Student-Id': widget.selectedStudentId.toString(),
        },
        body: json.encode({'module': 'attendance'}),
      );
    } catch (_) {}
  }

  @override
  void dispose() {
    final roleUpper = widget.userRole.toUpperCase();
    final isTeacherRole = roleUpper == 'TEACHER' || roleUpper == 'PRINCIPAL';
    _isPrincipal = widget.isPrincipal || roleUpper == 'PRINCIPAL';
    _syncPrincipalFlag();
    if (isTeacherRole) {
      _teacherPageController.dispose();
    } else {
      _studentMonthPageController.dispose();
    }
    super.dispose();
  }

  // -----------------------------------------------------------------------------
  // Helpers
  // -----------------------------------------------------------------------------
  String _formatDisplayDate(DateTime date) {
    final months = [
      'January', 'February', 'March', 'April', 'May', 'June',
      'July', 'August', 'September', 'October', 'November', 'December'
    ];
    final day = date.day.toString().padLeft(2, '0');
    final month = months[date.month - 1];
    return '$day $month ${date.year}';
  }

  String _getMonthYearKey(DateTime date) {
    final months = [
      'January', 'February', 'March', 'April', 'May', 'June',
      'July', 'August', 'September', 'October', 'November', 'December'
    ];
    return '${months[date.month - 1]} ${date.year}';
  }



  // -----------------------------------------------------------------------------
  // Student API Handlers
  // -----------------------------------------------------------------------------
  Future<void> _loadStudentData() async {
    setState(() {
      _isLoadingStudent = true;
      _studentErrorText = null;
    });

    try {
      final data = await widget.attendanceService.getStudentAttendance(widget.selectedStudentId);
      List<dynamic> holidaysList = [];
      try {
        holidaysList = await widget.attendanceService.getHolidays();
      } catch (e) {
        debugPrint('Error loading holidays in student view: $e');
      }

      if (mounted) {
        setState(() {
          _studentRecords = data;
          if (holidaysList.isNotEmpty) {
            _holidays = holidaysList;
          }
          _studentErrorText = null;
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _studentErrorText = http.isNetworkError(e)
              ? http.kNetworkErrorMessage
              : http.formatErrorMessage(e);
        });
      }
    } finally {
      if (mounted) {
        setState(() {
          _isLoadingStudent = false;
        });
      }
    }
  }

  // -----------------------------------------------------------------------------
  // Teacher API Handlers
  // -----------------------------------------------------------------------------
  Future<void> _loadTeacherData() async {
    setState(() {
      _isLoadingTeacherData = true;
      _isLoadingAttendanceForDate = true;
      _teacherErrorText = null;
    });

    List<dynamic> rawClasses = [];
    List<dynamic> holidaysList = [];

    try {
      final ay = await widget.attendanceService.getWorkingAcademicYear();
      _workingAcademicYear = ay;
      final int? selectedAyId = ay != null ? int.tryParse(ay['id']?.toString() ?? '') : null;
      if (ay != null && ay['start_date'] != null) {
        final sDate = ay['start_date'].toString();
        final eDate = ay['end_date']?.toString();
        _applyAcademicYearBounds(sDate, eDate);
      }
      rawClasses = await widget.attendanceService.getTeacherClasses(academicYearId: selectedAyId);
      try {
        holidaysList = await widget.attendanceService.getHolidays();
      } catch (he) {
        debugPrint('Error loading holidays: $he');
      }

      _applyClassesAndHolidays(rawClasses, holidaysList);
    } catch (e) {
      final msg = http.isNetworkError(e)
          ? http.kNetworkErrorMessage
          : http.formatErrorMessage(e);
      if (mounted) {
        setState(() {
          _teacherErrorText = msg;
          _isLoadingTeacherData = false;
          _isLoadingAttendanceForDate = false;
        });
      }
    }
  }

  void _applyClassesAndHolidays(List<dynamic> rawClasses, List<dynamic> holidaysList) async {
    // Filter unsectioned classes if sectioned variants exist for the same class name
    final Set<String> classesWithSections = {};
    for (final c in rawClasses) {
      final name = (c['name'] ?? '').toString().trim().toLowerCase();
      final sec = (c['section'] ?? '').toString().trim();
      if (sec.isNotEmpty) {
        classesWithSections.add(name);
      }
    }

    final List<dynamic> classesList = sortClassesAscending(
      rawClasses.where((c) {
        final name = (c['name'] ?? '').toString().trim().toLowerCase();
        final sec = (c['section'] ?? '').toString().trim();
        if (sec.isEmpty && classesWithSections.contains(name)) {
          return false;
        }
        return true;
      }).toList(),
    );

    if (mounted) {
      setState(() {
        _classes = classesList;
        _holidays = holidaysList;
        _isLoadingTeacherData = false;
      });
    }

    if (classesList.isNotEmpty) {
      _selectedClassId = classesList[0]['id'];
      final firstClass = classesList[0];
      _selectedClassName = formatShortClassName(
        firstClass['name']?.toString(),
        section: firstClass['section']?.toString(),
      );
      await _fetchTeacherStudentsAndHistory();
    } else {
      if (mounted) {
        setState(() {
          _selectedClassId = null;
          _selectedClassName = '';
          _students = [];
          _isLoadingAttendanceForDate = false;
        });
      }
    }
  }

  String _formatYmd(DateTime d) {
    return '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
  }

  bool _isHolidayDate(DateTime d) {
    final targetStr = _formatYmd(d);

    return _holidays.any((h) {
      if (h == null) return false;
      final raw = (h['date'] ?? h['holiday_date'] ?? h['start_date'] ?? h['date_from'] ?? '').toString().trim();
      if (raw.isEmpty) return false;
      final clean = raw.split(' ')[0].split('T')[0];
      return clean == targetStr;
    });
  }

  Future<void> _fetchTeacherStudentsAndHistory() async {
    if (_selectedClassId == null) return;
    setState(() {
      _isLoadingTeacherData = true;
      _isLoadingAttendanceForDate = true;
      _teacherErrorText = null;
    });

    List<dynamic> studentsList = [];
    try {
      studentsList = await widget.attendanceService.getTeacherStudents(_selectedClassId!);
      if (mounted) {
        setState(() {
          _students = studentsList;
          _tempAttendance.clear();
          _isLoadingTeacherData = false;
        });
      }
      await _fetchTeacherAttendanceForDate(forceReload: true);
    } catch (e) {
      final msg = http.isNetworkError(e)
          ? http.kNetworkErrorMessage
          : http.formatErrorMessage(e);
      if (mounted) {
        setState(() {
          _teacherErrorText = msg;
          _isLoadingTeacherData = false;
          _isLoadingAttendanceForDate = false;
        });
      }
    }
  }

  Future<void> _fetchTeacherAttendanceForDate({bool forceReload = false}) async {
    if (_selectedClassId == null || _teacherSelectedDate == null) return;
    final dateStr = _formatYmd(_teacherSelectedDate!);

    List<dynamic> history = [];
    try {
      history = await widget.attendanceService.getTeacherAttendanceHistory(_selectedClassId!, dateStr);
    } catch (e) {
      final msg = http.isNetworkError(e)
          ? http.kNetworkErrorMessage
          : http.formatErrorMessage(e);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(msg), backgroundColor: Colors.red),
        );
      }
    } finally {

      if (mounted) {
        setState(() {
          final totalStudentsCount = _students.length;
          final markedCount = history.length;
          _isSubmittedForSelectedDate = totalStudentsCount > 0 && markedCount >= totalStudentsCount;

          // Only populate _tempAttendance if:
          // 1) forceReload is true, OR
          // 2) attendance for this date is already submitted, OR
          // 3) user has not made any selections yet (_tempAttendance.isEmpty).
          // NEVER wipe out the user's active, in-progress selections while they are taking attendance!
          if (forceReload || _isSubmittedForSelectedDate || _tempAttendance.isEmpty) {
            _tempAttendance.clear();
            for (var record in history) {
              final sId = int.tryParse(record['student_id']?.toString() ?? '') ?? 0;
              final status = (record['status'] ?? 'Present').toString();
              if (sId > 0) _tempAttendance[sId] = status;
            }
          }
          _isLoadingAttendanceForDate = false;
        });
      }
    }
  }

  Future<void> _submitAttendance() async {
    // Validations
    if (_selectedClassId == null || _teacherSelectedDate == null) return;

    // Check for unmarked students
    for (int i = 0; i < _students.length; i++) {
      final s = _students[i];
      final sId = s['id'] as int;
      if (!_tempAttendance.containsKey(sId) || _tempAttendance[sId] == null) {
        final sName = s['name'] ?? 'Student';
        
        setState(() {
          _highlightedStudentId = sId;
        });

        if (_teacherListScrollController.hasClients) {
          _teacherListScrollController.animateTo(
            i * 82.0,
            duration: const Duration(milliseconds: 500),
            curve: Curves.easeInOut,
          );
        }

        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('Please mark attendance for $sName'),
            behavior: SnackBarBehavior.floating,
            backgroundColor: Colors.red.shade700,
          ),
        );

        // Reset highlight after 3 seconds
        Timer(const Duration(seconds: 3), () {
          if (mounted) {
            setState(() {
              if (_highlightedStudentId == sId) {
                _highlightedStudentId = null;
              }
            });
          }
        });

        return;
      }
    }

    setState(() {
      _isTeacherSubmitting = true;
    });

    final dateStr = _formatYmd(_teacherSelectedDate!);
    final records = _tempAttendance.entries.map((e) => {
      'student_id': e.key,
      'status': e.value,
    }).toList();

    try {
      // Online Batch Submission
      await widget.attendanceService.markTeacherAttendanceBatch(
        classId: _selectedClassId!,
        dateYyyyMmDd: dateStr,
        records: records,
      );

      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Attendance Submitted'),
            behavior: SnackBarBehavior.floating,
            backgroundColor: Colors.green,
            duration: Duration(seconds: 1),
          ),
        );
      }

      await _fetchTeacherAttendanceForDate();
    } catch (e) {
      final errStr = http.isNetworkError(e)
          ? http.kNetworkErrorMessage
          : http.formatErrorMessage(e);
      final errLower = errStr.toLowerCase();
      if (errLower.contains('holiday') || errLower.contains('sunday') || errLower.contains('leave')) {
        if (mounted) {
          showDialog(
            context: context,
            builder: (ctx) => AlertDialog(
              title: const Text('No Attendance Required', style: TextStyle(fontWeight: FontWeight.bold)),
              content: Text('Attendance is not required for the selected date because it is a scheduled holiday or weekend.\n\n($errStr)'),
              actions: [
                TextButton(
                  onPressed: () => Navigator.of(ctx).pop(),
                  child: const Text('OK'),
                ),
              ],
            ),
          );
        }
      } else {
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text(errStr),
              behavior: SnackBarBehavior.floating,
              backgroundColor: Colors.red,
            ),
          );
        }
      }
    } finally {
      if (mounted) {
        setState(() {
          _isTeacherSubmitting = false;
        });
      }
    }
  }

  // -----------------------------------------------------------------------------
  // Student calculations helper
  // -----------------------------------------------------------------------------
  Map<String, dynamic> _calculateStatsForMonth(String monthYearKey) {
    int present = 0;
    int absent = 0;
    int leave = 0;

    for (var rec in _studentRecords) {
      final dateStr = rec['date'] as String; // YYYY-MM-DD
      try {
        final parsed = DateTime.parse(dateStr);
        final key = _getMonthYearKey(parsed);
        if (key == monthYearKey) {
          final status = (rec['status'] as String).toLowerCase();
          if (status == 'present') present++;
          if (status == 'absent') absent++;
          if (status == 'leave') leave++;
        }
      } catch (_) {}
    }

    final total = present + absent + leave;
    final rate = total > 0 ? ((present / total) * 100).round() : 0;

    return {
      'present': present,
      'absent': absent,
      'leave': leave,
      'total': total,
      'rate': rate,
    };
  }

  Map<String, dynamic> _calculateOverallStats() {
    int present = 0;
    int absent = 0;
    int leave = 0;

    for (var rec in _studentRecords) {
      final status = (rec['status'] as String).toLowerCase();
      if (status == 'present') present++;
      if (status == 'absent') absent++;
      if (status == 'leave') leave++;
    }

    final total = present + absent + leave;
    final rate = total > 0 ? ((present / total) * 100).round() : 0;

    return {
      'present': present,
      'absent': absent,
      'leave': leave,
      'total': total,
      'rate': rate,
    };
  }

  String _getStudentStatusForDate(DateTime date) {
    final year = date.year.toString();
    final month = date.month.toString().padLeft(2, '0');
    final day = date.day.toString().padLeft(2, '0');
    final targetDateStr = '$year-$month-$day';

    for (var rec in _studentRecords) {
      final recDate = rec['date'] as String?;
      if (recDate != null && recDate.startsWith(targetDateStr)) {
        return rec['status'] as String? ?? '';
      }
    }

    // Sunday is a holiday
    if (date.weekday == DateTime.sunday) {
      return 'HOLIDAY';
    }

    // Check user-created official school holidays
    if (_isHolidayDate(date)) {
      return 'HOLIDAY';
    }

    return '';
  }

  Color _getStatusColor(String status) {
    switch (status.toUpperCase()) {
      case 'PRESENT':
        return Colors.green;
      case 'ABSENT':
        return Colors.red;
      case 'LEAVE':
        return Colors.amber;
      default:
        return Colors.grey;
    }
  }

  bool get _canMarkAttendanceForSelectedDate =>
      !_isLoadingTeacherData &&
      !_isLoadingAttendanceForDate &&
      _teacherErrorText == null &&
      _classes.isNotEmpty &&
      _teacherSelectedDate != null &&
      !_teacherSelectedDate!.isBefore(_teacherAcademicYearStart) &&
      !_teacherSelectedDate!.isAfter(_teacherMaxSelectableDate) &&
      !_isSubmittedForSelectedDate &&
      _students.isNotEmpty &&
      _teacherSelectedDate!.weekday != DateTime.sunday &&
      !_isHolidayDate(_teacherSelectedDate!);

  void _markAllPresent() {
    if (!_canMarkAttendanceForSelectedDate || _isTeacherSubmitting) return;
    setState(() {
      for (final student in _students) {
        final sId = student['id'] is int
            ? student['id'] as int
            : int.tryParse(student['id']?.toString() ?? '');
        if (sId != null && sId > 0) {
          _tempAttendance[sId] = 'Present';
        }
      }
      _highlightedStudentId = null;
    });
  }

  Future<void> _downloadAttendanceRegisterPdf() async {
    if (!_isPrincipal || _isExportingRegister || _selectedClassId == null || _classes.isEmpty) {
      return;
    }

    setState(() {
      _isExportingRegister = true;
    });

    try {
      // Always resolve the currently selected working academic year freshly (Active or Archived)
      final ay = await widget.attendanceService.getWorkingAcademicYear();
      final int? prevAyId = _workingAcademicYear != null
          ? int.tryParse(_workingAcademicYear!['id']?.toString() ?? '')
          : null;
      final int? currentAyId = ay != null ? int.tryParse(ay['id']?.toString() ?? '') : null;
      if (ay != null) {
        _workingAcademicYear = ay;
      }

      // If user switched academic year, ensure we resolve classes for the active selected year
      int exportClassId = _selectedClassId!;
      List<dynamic> workingClasses = _classes;
      if (currentAyId != null && currentAyId != prevAyId) {
        workingClasses = await widget.attendanceService.getTeacherClasses(academicYearId: currentAyId);
        if (workingClasses.isNotEmpty) {
          final currentClsName = (_classes.firstWhere(
            (c) => c['id'] == _selectedClassId,
            orElse: () => <String, dynamic>{},
          )['name'] ?? '').toString().trim().toLowerCase();
          final currentClsSec = (_classes.firstWhere(
            (c) => c['id'] == _selectedClassId,
            orElse: () => <String, dynamic>{},
          )['section'] ?? '').toString().trim().toLowerCase();
          final matchedInAy = workingClasses.firstWhere(
            (c) =>
                (c['name'] ?? '').toString().trim().toLowerCase() == currentClsName &&
                (c['section'] ?? '').toString().trim().toLowerCase() == currentClsSec,
            orElse: () => workingClasses.first,
          );
          exportClassId = int.tryParse(matchedInAy['id']?.toString() ?? '') ?? exportClassId;
        }
      }

      int sessionStartYear = _teacherAcademicYearStart.month >= 4
          ? _teacherAcademicYearStart.year
          : _teacherAcademicYearStart.year - 1;
      final parsedAyStart = _parseYmdDate(ay?['start_date']?.toString());
      if (parsedAyStart != null) {
        sessionStartYear = parsedAyStart.month >= 4 ? parsedAyStart.year : parsedAyStart.year - 1;
      } else {
        final match = RegExp(r'(\d{4})').firstMatch((ay?['name'] ?? '').toString());
        if (match != null) {
          sessionStartYear = int.tryParse(match.group(1)!) ?? sessionStartYear;
        }
      }

      final String ayLabel = ((ay?['name'] ?? '').toString().trim().isNotEmpty
              ? ay!['name'].toString().trim()
              : '$sessionStartYear-${sessionStartYear + 1}')
          .replaceAll(RegExp(r'[\u2010\u2011\u2012\u2013\u2014\u2015\u2212]'), '-');

      final prefs = await SharedPreferences.getInstance();
      String schoolName = (prefs.getString('school_name') ?? '').trim();
      if (schoolName.isEmpty || schoolName.toUpperCase() == 'SHIKSHA PILOT ACADEMY') {
        try {
          final profileUri = Uri.parse('${widget.attendanceService.baseUrl}/api/school/profile');
          final profileRes = await http.get(
            profileUri,
            headers: {
              'Content-Type': 'application/json',
              'Authorization': 'Bearer ${widget.attendanceService.token}',
            },
          );
          if (profileRes.statusCode == 200) {
            final decoded = json.decode(profileRes.body);
            final data = decoded is Map ? decoded['data'] : null;
            final fetchedName = (data is Map ? (data['name'] ?? data['school_name']) : null)?.toString().trim() ?? '';
            if (fetchedName.isNotEmpty) {
              schoolName = fetchedName;
            }
          }
        } catch (_) {}
      }

      final selectedCls = workingClasses.firstWhere(
        (c) => c['id'] == exportClassId,
        orElse: () => <String, dynamic>{},
      );
      final String className = (selectedCls['name'] ?? _selectedClassName).toString().trim();
      final String sectionName = (selectedCls['section'] ?? '').toString().trim();

      final startRange = '$sessionStartYear-04-01';
      final endRange = '${sessionStartYear + 1}-03-31';

      final studentsFuture = widget.attendanceService.getTeacherStudents(exportClassId);
      final holidaysFuture = _holidays.isNotEmpty
          ? Future<List<dynamic>>.value(_holidays)
          : widget.attendanceService.getHolidays();
      final attendanceFuture = widget.attendanceService.getTeacherAttendanceRange(
        exportClassId,
        startRange,
        endRange,
      );

      final results = await Future.wait([studentsFuture, holidaysFuture, attendanceFuture]);
      final List<dynamic> studentsList = results[0];
      final List<dynamic> holidaysList = results[1];
      final List<dynamic> recordsList = results[2];

      if (holidaysList.isNotEmpty && _holidays.isEmpty) {
        _holidays = holidaysList;
      }

      final Uint8List pdfBytes = await AttendanceRegisterPdfBuilder.build(
        schoolName: schoolName.isEmpty ? 'SCHOOL' : schoolName,
        academicSessionLabel: ayLabel,
        sessionStartYear: sessionStartYear,
        className: className.isEmpty ? 'Class' : className,
        sectionName: sectionName,
        students: studentsList,
        attendanceRecords: recordsList,
        holidays: holidaysList,
      );

      final safeClass = className.replaceAll(RegExp(r'[^A-Za-z0-9_-]+'), '_');
      final safeSec = sectionName.isNotEmpty ? '_${sectionName.replaceAll(RegExp(r'[^A-Za-z0-9_-]+'), '_')}' : '';
      final safeSession = ayLabel.replaceAll(RegExp(r'[^A-Za-z0-9_-]+'), '_');
      final filename = 'Attendance_Register_$safeClass${safeSec}_$safeSession.pdf';

      if (Platform.isAndroid) {
        const platform = MethodChannel('com.shikshapilot.schoolhub/battery');
        try {
          await platform.invokeMethod<String>(
            'saveFileToDownloads',
            {
              'fileName': filename,
              'bytes': pdfBytes,
            },
          );
        } catch (_) {
          final extDir = await getExternalStorageDirectory();
          if (extDir != null) {
            final f = File('${extDir.path}/$filename');
            await f.writeAsBytes(pdfBytes);
          }
        }
      } else {
        final appDocDir = await getApplicationDocumentsDirectory();
        final f = File('${appDocDir.path}/$filename');
        await f.writeAsBytes(pdfBytes);
      }

      try {
        await NotificationHelper.showDownloadNotification(
          title: 'Attendance Register Downloaded',
          fileName: filename,
          bytes: pdfBytes,
        );
      } catch (e) {
        debugPrint('Notification trigger error: $e');
      }

      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: const Row(
              children: [
                Icon(Icons.check_circle_rounded, color: Colors.white, size: 20),
                SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'Attendance register downloaded successfully!',
                    style: TextStyle(fontWeight: FontWeight.bold),
                  ),
                ),
              ],
            ),
            action: SnackBarAction(
              label: 'OPEN',
              textColor: Colors.amber.shade200,
              onPressed: () async {
                await Printing.layoutPdf(
                  onLayout: (_) async => pdfBytes,
                  format: PdfPageFormat.a3.landscape,
                  name: filename,
                );
              },
            ),
            backgroundColor: const Color(0xFF059669),
            behavior: SnackBarBehavior.floating,
            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
          ),
        );
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              http.isNetworkError(e)
                  ? http.kNetworkErrorMessage
                  : 'Failed to export attendance register: ${http.formatErrorMessage(e)}',
            ),
            backgroundColor: Colors.red.shade700,
            behavior: SnackBarBehavior.floating,
          ),
        );
      }
    } finally {
      if (mounted) {
        setState(() {
          _isExportingRegister = false;
        });
      }
    }
  }

  // -----------------------------------------------------------------------------
  // BUILD METHOD
  // -----------------------------------------------------------------------------
  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final roleUpper = widget.userRole.toUpperCase();
    final isTeacher = roleUpper == 'TEACHER' || roleUpper == 'PRINCIPAL';

    if (!isTeacher) {
      return _buildStudentView();
    }

    return Scaffold(
      backgroundColor: isDark ? const Color(0xFF0F172A) : const Color(0xFFF8FAFC),
      appBar: AppBar(
        titleSpacing: 0,
        title: const Text(
          'MARK ATTENDANCE',
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: TextStyle(
            fontWeight: FontWeight.w900,
            fontSize: 16,
            letterSpacing: 0.4,
          ),
        ),
        centerTitle: false,
        actions: [
          if (_canMarkAttendanceForSelectedDate)
            Padding(
              padding: EdgeInsets.only(right: (_isPrincipal && _classes.isNotEmpty) ? 8 : 12),
              child: Center(
                child: Material(
                  color: const Color(0xFF15803D),
                  borderRadius: BorderRadius.circular(10),
                  child: InkWell(
                    onTap: _isTeacherSubmitting ? null : _markAllPresent,
                    borderRadius: BorderRadius.circular(10),
                    child: const Padding(
                      padding: EdgeInsets.symmetric(horizontal: 10, vertical: 7),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(Icons.done_all_rounded, color: Colors.white, size: 15),
                          SizedBox(width: 4),
                          Text(
                            'Mark All Present',
                            style: TextStyle(
                              color: Colors.white,
                              fontWeight: FontWeight.w800,
                              fontSize: 11.5,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
            ),
          if (_isPrincipal && _classes.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(right: 12),
              child: Center(
                child: Tooltip(
                  message: 'Download Attendance Register',
                  child: Material(
                    color: isDark ? const Color(0xFF334155) : const Color(0xFFF1F5F9),
                    borderRadius: BorderRadius.circular(10),
                    child: InkWell(
                      onTap: (_isLoadingTeacherData || _isExportingRegister)
                          ? null
                          : _downloadAttendanceRegisterPdf,
                      borderRadius: BorderRadius.circular(10),
                      child: Container(
                        padding: const EdgeInsets.all(7),
                        decoration: BoxDecoration(
                          borderRadius: BorderRadius.circular(10),
                          border: Border.all(
                            color: isDark ? const Color(0xFF475569) : const Color(0xFFE2E8F0),
                          ),
                        ),
                        child: _isExportingRegister
                            ? SizedBox(
                                width: 17,
                                height: 17,
                                child: CircularProgressIndicator(
                                  strokeWidth: 2,
                                  color: isDark ? Colors.white : const Color(0xFF183153),
                                ),
                              )
                            : Icon(
                                Icons.download_rounded,
                                size: 17,
                                color: isDark ? Colors.white : const Color(0xFF183153),
                              ),
                      ),
                    ),
                  ),
                ),
              ),
            ),
        ],
        backgroundColor: isDark ? const Color(0xFF1E293B) : Colors.white,
        foregroundColor: isDark ? Colors.white : Colors.black87,
        elevation: 0,
      ),
      body: _buildTeacherView(),
    );
  }

  Future<void> _openCalendarPicker(BuildContext context, bool isTeacher) async {
    if (!isTeacher) return;

    final firstDate = _teacherAcademicYearStart;
    final rawLast = _teacherMaxSelectableDate;
    final lastDate = rawLast.isBefore(firstDate) ? firstDate : rawLast;
    DateTime initialDate = _teacherSelectedDate ?? lastDate;
    if (initialDate.isBefore(firstDate)) initialDate = firstDate;
    if (initialDate.isAfter(lastDate)) initialDate = lastDate;

    final picked = await showDatePicker(
      context: context,
      initialDate: initialDate,
      firstDate: firstDate,
      lastDate: lastDate,
      helpText: 'SELECT ATTENDANCE DATE',
      builder: (context, child) {
        return Theme(
          data: Theme.of(context).copyWith(
            colorScheme: const ColorScheme.light(
              primary: Color(0xFFD97706),
              onPrimary: Colors.white,
              onSurface: Colors.black87,
            ),
          ),
          child: child!,
        );
      },
    );

    if (picked != null) {
      final pickedDay = DateTime(picked.year, picked.month, picked.day);
      final targetDays = pickedDay.difference(_teacherAcademicYearStart).inDays;
      if (targetDays >= 0 && targetDays < _teacherTotalDays) {
        final bool samePage = targetDays == _teacherCurrentPageIndex;
        setState(() {
          _hasUserPickedDate = true;
          _teacherCurrentPageIndex = targetDays;
          _teacherSelectedDate = pickedDay;
          _isLoadingAttendanceForDate = true;
          _isSubmittedForSelectedDate = false;
          _tempAttendance.clear();
        });
        if (_teacherPageController.hasClients && !samePage) {
          _teacherPageController.jumpToPage(targetDays);
        } else {
          _fetchTeacherAttendanceForDate(forceReload: true);
        }
      }
    }
  }

  Widget _buildTeacherDateHeader(DateTime date, bool isSelectedDateToday) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 16),
      child: Row(
        mainAxisAlignment: MainAxisAlignment.center,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            _formatDisplayDate(date) + (isSelectedDateToday ? ' (Today)' : ''),
            style: const TextStyle(
              fontWeight: FontWeight.w900,
              fontSize: 14,
              color: Colors.grey,
            ),
          ),
          const SizedBox(width: 8),
          Material(
            color: const Color(0xFFFEF3C7),
            borderRadius: BorderRadius.circular(8),
            child: InkWell(
              onTap: () => _openCalendarPicker(context, true),
              borderRadius: BorderRadius.circular(8),
              child: Container(
                padding: const EdgeInsets.all(6),
                decoration: BoxDecoration(
                  borderRadius: BorderRadius.circular(8),
                  border: Border.all(color: const Color(0xFFFDE68A)),
                ),
                child: const Icon(
                  Icons.calendar_month_rounded,
                  size: 18,
                  color: Color(0xFFD97706),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  // -----------------------------------------------------------------------------
  // STUDENT VIEW BUILDERS (Matching Reference Image Design)
  // -----------------------------------------------------------------------------
  Widget _buildStudentView() {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    if (_isLoadingStudent) {
      return Scaffold(
        backgroundColor: isDark ? const Color(0xFF0F172A) : Colors.white,
        appBar: AppBar(
          title: const Text('Monthly Attendance', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 18, color: Colors.white)),
          backgroundColor: isDark ? const Color(0xFF1E293B) : const Color(0xFF2196F3),
          foregroundColor: Colors.white,
          elevation: 0,
          leading: IconButton(
            icon: const Icon(Icons.arrow_back, color: Colors.white),
            onPressed: () => Navigator.of(context).pop(),
          ),
        ),
        body: const Center(child: CircularProgressIndicator()),
      );
    }

    final currentMonth = DateTime(
      _studentToday.year,
      _studentToday.month + (_studentMonthPageIndex - 500),
      1,
    );

    return Scaffold(
      backgroundColor: isDark ? const Color(0xFF0F172A) : Colors.white,
      appBar: AppBar(
        title: const Text('Monthly Attendance', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 18, color: Colors.white)),
        backgroundColor: isDark ? const Color(0xFF1E293B) : const Color(0xFF2196F3),
        foregroundColor: Colors.white,
        elevation: 0,
        leading: IconButton(
          icon: const Icon(Icons.arrow_back, color: Colors.white),
          onPressed: () => Navigator.of(context).pop(),
        ),
      ),
      body: _studentErrorText != null && _studentErrorText!.isNotEmpty
          ? Center(
              child: Padding(
                padding: const EdgeInsets.all(24.0),
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Icon(Icons.wifi_off_rounded, size: 56, color: Colors.red.shade400),
                    const SizedBox(height: 16),
                    Text(
                      _studentErrorText!,
                      textAlign: TextAlign.center,
                      style: const TextStyle(color: Colors.red, fontWeight: FontWeight.w600, fontSize: 15),
                    ),
                    const SizedBox(height: 20),
                    ElevatedButton(
                      onPressed: _loadStudentData,
                      style: ElevatedButton.styleFrom(
                        backgroundColor: const Color(0xFF2196F3),
                        foregroundColor: Colors.white,
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                        padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 12),
                      ),
                      child: const Text('Retry', style: TextStyle(fontWeight: FontWeight.bold)),
                    ),
                  ],
                ),
              ),
            )
          : Column(
              children: [
                // 1. Top Summary Stats Card (Total Present, Total Absent, Total Leaves, Total Working Days)
          _buildStudentSummaryStats(currentMonth),

          // 2. Month Navigation Control Bar (< Today Month Year 📅 >)
          _buildMonthNavigationBar(currentMonth),

          // 3. Swipable Calendar Grid View (Horizontal Left/Right Swipe Support)
          Expanded(
            child: PageView.builder(
              controller: _studentMonthPageController,
              itemCount: 1000,
              onPageChanged: (idx) {
                setState(() {
                  _studentMonthPageIndex = idx;
                });
              },
              itemBuilder: (context, index) {
                final pageMonth = DateTime(
                  _studentToday.year,
                  _studentToday.month + (index - 500),
                  1,
                );
                return _buildMonthCalendarGrid(pageMonth);
              },
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildStudentSummaryStats(DateTime month) {
    int presentCount = 0;
    int absentCount = 0;
    int leaveCount = 0;

    for (var rec in _studentRecords) {
      final dateStr = rec['date'] as String?;
      if (dateStr != null) {
        try {
          final dt = DateTime.parse(dateStr);
          if (dt.year == month.year && dt.month == month.month) {
            final status = (rec['status'] as String? ?? '').toUpperCase();
            if (status == 'PRESENT') presentCount++;
            else if (status == 'ABSENT') absentCount++;
            else if (status == 'LEAVE') leaveCount++;
          }
        } catch (_) {}
      }
    }

    final totalWorkingDays = presentCount + absentCount + leaveCount;

    return Container(
      margin: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: Colors.grey.shade300, width: 1),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withOpacity(0.03),
            blurRadius: 6,
            offset: const Offset(0, 2),
          ),
        ],
      ),
      child: Column(
        children: [
          _buildStatRow('Total Present', '$presentCount', const Color(0xFF4CAF50)),
          const Padding(
            padding: EdgeInsets.symmetric(vertical: 4),
            child: Divider(height: 1, color: Color(0xFFEEEEEE)),
          ),
          _buildStatRow('Total Absent', '$absentCount', const Color(0xFFF44336)),
          const Padding(
            padding: EdgeInsets.symmetric(vertical: 4),
            child: Divider(height: 1, color: Color(0xFFEEEEEE)),
          ),
          _buildStatRow('Total Leaves', '$leaveCount', const Color(0xFFFF9800)),
          const Padding(
            padding: EdgeInsets.symmetric(vertical: 4),
            child: Divider(height: 1, color: Color(0xFFEEEEEE)),
          ),
          _buildStatRow('Total Working Days', '$totalWorkingDays', const Color(0xFF2196F3)),
        ],
      ),
    );
  }

  Widget _buildStatRow(String label, String value, Color color) {
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: [
        Text(
          label,
          style: TextStyle(
            fontSize: 15,
            fontWeight: FontWeight.w600,
            color: color,
          ),
        ),
        Text(
          value,
          style: TextStyle(
            fontSize: 18,
            fontWeight: FontWeight.bold,
            color: color,
          ),
        ),
      ],
    );
  }

  Widget _buildMonthNavigationBar(DateTime month) {
    final monthNames = [
      'January', 'February', 'March', 'April', 'May', 'June',
      'July', 'August', 'September', 'October', 'November', 'December'
    ];
    final monthStr = '${monthNames[month.month - 1]} ${month.year}';

    return Container(
      color: const Color(0xFF2196F3),
      padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 4),
      child: Row(
        children: [
          Expanded(
            child: Align(
              alignment: Alignment.centerLeft,
              child: FittedBox(
                fit: BoxFit.scaleDown,
                alignment: Alignment.centerLeft,
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    IconButton(
                      padding: EdgeInsets.zero,
                      constraints: const BoxConstraints(minWidth: 34, minHeight: 40),
                      icon: const Icon(Icons.chevron_left_rounded, color: Colors.white, size: 28),
                      onPressed: () {
                        _studentMonthPageController.previousPage(
                          duration: const Duration(milliseconds: 300),
                          curve: Curves.easeInOut,
                        );
                      },
                    ),
                    InkWell(
                      onTap: () {
                        _studentMonthPageController.animateToPage(
                          500,
                          duration: const Duration(milliseconds: 300),
                          curve: Curves.easeInOut,
                        );
                      },
                      child: const Padding(
                        padding: EdgeInsets.symmetric(horizontal: 4, vertical: 4),
                        child: Text(
                          'Today',
                          style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 15),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 4),
            child: Text(
              monthStr,
              textAlign: TextAlign.center,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 16),
            ),
          ),
          Expanded(
            child: Align(
              alignment: Alignment.centerRight,
              child: FittedBox(
                fit: BoxFit.scaleDown,
                alignment: Alignment.centerRight,
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    IconButton(
                      padding: EdgeInsets.zero,
                      constraints: const BoxConstraints(minWidth: 34, minHeight: 40),
                      icon: const Icon(Icons.calendar_month_rounded, color: Colors.white, size: 20),
                      onPressed: () async {
                        final picked = await showDatePicker(
                          context: context,
                          initialDate: month,
                          firstDate: DateTime(2020),
                          lastDate: DateTime(2030),
                        );
                        if (picked != null) {
                          final targetMonth = DateTime(picked.year, picked.month, 1);
                          final baseMonth = DateTime(_studentToday.year, _studentToday.month, 1);
                          final diffInMonths = (targetMonth.year - baseMonth.year) * 12 + (targetMonth.month - baseMonth.month);
                          _studentMonthPageController.animateToPage(
                            500 + diffInMonths,
                            duration: const Duration(milliseconds: 300),
                            curve: Curves.easeInOut,
                          );
                        }
                      },
                    ),
                    IconButton(
                      padding: EdgeInsets.zero,
                      constraints: const BoxConstraints(minWidth: 34, minHeight: 40),
                      icon: const Icon(Icons.chevron_right_rounded, color: Colors.white, size: 28),
                      onPressed: () {
                        _studentMonthPageController.nextPage(
                          duration: const Duration(milliseconds: 300),
                          curve: Curves.easeInOut,
                        );
                      },
                    ),
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildMonthCalendarGrid(DateTime month) {
    final weekDays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    final daysInMonth = DateTime(month.year, month.month + 1, 0).day;

    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 8),
      child: GridView.builder(
        physics: const BouncingScrollPhysics(),
        padding: EdgeInsets.zero,
        gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(
          crossAxisCount: 7,
          childAspectRatio: 0.78,
          crossAxisSpacing: 4,
          mainAxisSpacing: 4,
        ),
        itemCount: daysInMonth,
        itemBuilder: (context, index) {
          final dayNumber = index + 1;
          final cellDate = DateTime(month.year, month.month, dayNumber);
          final weekdayName = weekDays[cellDate.weekday % 7];
          final isSunday = cellDate.weekday == DateTime.sunday;

          final isToday = cellDate.year == _studentToday.year &&
              cellDate.month == _studentToday.month &&
              cellDate.day == _studentToday.day;

          final status = _getStudentStatusForDate(cellDate);
          final isHoliday = isSunday || status == 'HOLIDAY';

          return Container(
            decoration: BoxDecoration(
              color: isToday
                  ? Colors.blue.shade50.withOpacity(0.5)
                  : (isHoliday ? const Color(0xFFFFF7ED) : Colors.white),
              borderRadius: BorderRadius.circular(8),
              border: Border.all(
                color: isToday
                    ? const Color(0xFF2196F3)
                    : (isHoliday ? const Color(0xFFFFEDD5) : const Color(0xFFE2E8F0)),
                width: isToday ? 1.5 : 1.0,
              ),
            ),
            child: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                Text(
                  weekdayName,
                  style: TextStyle(
                    fontSize: 9.5,
                    fontWeight: FontWeight.w700,
                    color: isHoliday ? const Color(0xFFDC2626) : const Color(0xFF64748B),
                  ),
                ),
                const SizedBox(height: 1),
                Text(
                  '$dayNumber',
                  style: TextStyle(
                    fontSize: 12.5,
                    fontWeight: FontWeight.w800,
                    color: isToday ? const Color(0xFF2196F3) : const Color(0xFF0F172A),
                  ),
                ),
                const SizedBox(height: 3),
                if (status.isNotEmpty)
                  _buildStatusBadge(status)
                else
                  const SizedBox(height: 20),
              ],
            ),
          );
        },
      ),
    );
  }

  Widget _buildStatusBadge(String status) {
    Color bg;
    String text;
    final st = status.toUpperCase();

    if (st == 'PRESENT' || st == 'P') {
      bg = const Color(0xFF4CAF50);
      text = 'P';
    } else if (st == 'ABSENT' || st == 'A') {
      bg = const Color(0xFFF44336);
      text = 'A';
    } else if (st == 'LEAVE' || st == 'L') {
      bg = const Color(0xFFFF9800);
      text = 'L';
    } else if (st == 'HOLIDAY' || st == 'H') {
      bg = const Color(0xFF64748B);
      text = 'H';
    } else {
      return const SizedBox.shrink();
    }

    return Container(
      width: 20,
      height: 20,
      decoration: BoxDecoration(
        color: bg,
        shape: BoxShape.circle,
      ),
      alignment: Alignment.center,
      child: Text(
        text,
        style: const TextStyle(
          color: Colors.white,
          fontWeight: FontWeight.bold,
          fontSize: 10,
        ),
      ),
    );
  }

  // -----------------------------------------------------------------------------
  // TEACHER VIEW BUILDERS
  // -----------------------------------------------------------------------------
  Widget _buildTeacherView() {
    if (_isLoadingTeacherData) {
      return const Center(child: CircularProgressIndicator());
    }

    if (_teacherErrorText != null && _teacherErrorText!.isNotEmpty) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24.0),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Icon(Icons.wifi_off_rounded, size: 56, color: Colors.red.shade400),
              const SizedBox(height: 16),
              Text(
                _teacherErrorText!,
                textAlign: TextAlign.center,
                style: const TextStyle(
                  fontSize: 15,
                  fontWeight: FontWeight.w600,
                  color: Colors.red,
                ),
              ),
              const SizedBox(height: 20),
              ElevatedButton(
                onPressed: _loadTeacherData,
                style: ElevatedButton.styleFrom(
                  backgroundColor: const Color(0xFFD97706),
                  foregroundColor: Colors.white,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                  padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 12),
                ),
                child: const Text('Retry', style: TextStyle(fontWeight: FontWeight.bold)),
              ),
            ],
          ),
        ),
      );
    }

    if (_classes.isEmpty) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24.0),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.center,
            children: [
              Container(
                width: 140,
                height: 140,
                decoration: BoxDecoration(
                  color: Colors.blue.shade50,
                  shape: BoxShape.circle,
                ),
                child: Icon(
                  Icons.assignment_ind_rounded,
                  size: 70,
                  color: Colors.blue.shade700,
                ),
              ),
              const SizedBox(height: 24),
              const Text(
                'No Class Assigned',
                style: TextStyle(
                  fontSize: 20,
                  fontWeight: FontWeight.w900,
                  color: Colors.black87,
                ),
              ),
              const SizedBox(height: 8),
              Text(
                'You have not been assigned as a class teacher yet. Please contact the administrator to assign you to a class.',
                textAlign: TextAlign.center,
                style: TextStyle(
                  fontSize: 14,
                  color: Colors.grey.shade600,
                  height: 1.5,
                ),
              ),
              const SizedBox(height: 32),
              Row(
                children: [
                  Expanded(
                    child: OutlinedButton(
                      style: OutlinedButton.styleFrom(
                        side: BorderSide(color: Colors.blue.shade700, width: 1.5),
                        foregroundColor: Colors.blue.shade700,
                        shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(12),
                        ),
                        padding: const EdgeInsets.symmetric(vertical: 14),
                      ),
                      onPressed: () {
                        Navigator.of(context).pop();
                      },
                      child: const Text(
                        'Back',
                        style: TextStyle(
                          fontSize: 14,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: ElevatedButton(
                      style: ElevatedButton.styleFrom(
                        backgroundColor: Colors.blue.shade700,
                        foregroundColor: Colors.white,
                        shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(12),
                        ),
                        elevation: 0,
                        padding: const EdgeInsets.symmetric(vertical: 14),
                      ),
                      onPressed: () {
                        _loadTeacherData();
                      },
                      child: const Text(
                        'Refresh',
                        style: TextStyle(
                          fontSize: 14,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      );
    }

    return Column(
      children: [
        // Class Selector dropdown + Info row
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
          child: Row(
            children: [
              Expanded(
                child: _classes.length <= 1
                    ? Container(
                        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                        decoration: BoxDecoration(
                          color: Colors.blue.shade50,
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(color: Colors.blue.shade100),
                        ),
                        child: Row(
                          children: [
                            Icon(Icons.class_rounded, color: Colors.blue.shade700, size: 18),
                            const SizedBox(width: 8),
                            Text(
                              _selectedClassName,
                              style: TextStyle(
                                fontWeight: FontWeight.bold,
                                color: Colors.blue.shade900,
                                fontSize: 14,
                              ),
                            ),
                          ],
                        ),
                      )
                    : Builder(
                        builder: (btnContext) {
                          final sortedClasses = sortClassesAscending(_classes);
                          return InkWell(
                            onTap: _isLoadingTeacherData
                                ? null
                                : () async {
                                    final renderBox = btnContext.findRenderObject() as RenderBox?;
                                    if (renderBox == null) return;
                                    final offset = renderBox.localToGlobal(Offset.zero);
                                    final size = renderBox.size;
                                    final overlay = Overlay.of(context).context.findRenderObject() as RenderBox?;
                                    if (overlay == null) return;

                                    final position = RelativeRect.fromRect(
                                      Rect.fromLTWH(offset.dx, offset.dy + size.height + 4, size.width, size.height),
                                      Offset.zero & overlay.size,
                                    );

                                    final selected = await showMenu<int>(
                                      context: context,
                                      position: position,
                                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
                                      color: Colors.white,
                                      elevation: 6,
                                      constraints: BoxConstraints(
                                        minWidth: size.width < 180 ? 180 : size.width,
                                        maxWidth: size.width < 220 ? 220 : size.width,
                                        maxHeight: 280,
                                      ),
                                      items: sortedClasses.map((cls) {
                                        final id = cls['id'] as int;
                                        final rawName = cls['name']?.toString() ?? '';
                                        final sec = cls['section']?.toString() ?? '';
                                        final displayName = formatShortClassName(rawName, section: sec);
                                        final isSelected = id == _selectedClassId;

                                        return PopupMenuItem<int>(
                                          value: id,
                                          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                                          child: Text(
                                            displayName,
                                            style: TextStyle(
                                              fontSize: 13,
                                              fontWeight: isSelected ? FontWeight.w900 : FontWeight.w600,
                                              color: isSelected ? const Color(0xFFD97706) : const Color(0xFF1E293B),
                                            ),
                                          ),
                                        );
                                      }).toList(),
                                    );

                                    if (selected != null) {
                                      setState(() {
                                        _selectedClassId = selected;
                                        final matched = _classes.firstWhere((c) => c['id'] == selected);
                                        _selectedClassName = formatShortClassName(
                                          matched['name']?.toString(),
                                          section: matched['section']?.toString(),
                                        );
                                        _tempAttendance.clear();
                                      });
                                      _fetchTeacherStudentsAndHistory();
                                    }
                                  },
                            borderRadius: BorderRadius.circular(12),
                            child: Container(
                              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                              decoration: BoxDecoration(
                                color: Colors.white,
                                borderRadius: BorderRadius.circular(12),
                                border: Border.all(color: Colors.grey.shade200),
                              ),
                              child: Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Text(
                                    _selectedClassName,
                                    style: const TextStyle(fontWeight: FontWeight.bold, color: Colors.black87, fontSize: 14),
                                  ),
                                  const SizedBox(width: 6),
                                  const Icon(Icons.keyboard_arrow_down_rounded, color: Color(0xFF64748B), size: 18),
                                ],
                              ),
                            ),
                          );
                        },
                      ),
              ),
              const SizedBox(width: 12),
              // Status Badge
              _buildTeacherStatusBadge(),
            ],
          ),
        ),

        // Swipable Days Page Area for teacher
        Expanded(
          child: PageView.builder(
            controller: _teacherPageController,
            itemCount: _teacherTotalDays,
            onPageChanged: (idx) {
              setState(() {
                _hasUserPickedDate = true;
                _teacherCurrentPageIndex = idx;
                _teacherSelectedDate = _teacherAcademicYearStart.add(Duration(days: idx));
                _isLoadingAttendanceForDate = true;
                _isSubmittedForSelectedDate = false;
                _tempAttendance.clear();
              });
              _fetchTeacherAttendanceForDate(forceReload: true);
            },
            itemBuilder: (context, index) {
              final date = _teacherAcademicYearStart.add(Duration(days: index));
              final isSelectedDateToday = date.day == _teacherToday.day && date.month == _teacherToday.month && date.year == _teacherToday.year;
              final isSunday = date.weekday == DateTime.sunday;
              final dateStr = _formatYmd(date);
              final isHoliday = _isHolidayDate(date);

              if (_isLoadingTeacherData) {
                return const Center(child: CircularProgressIndicator());
              }

              if (isSunday || isHoliday) {
                return Column(
                  children: [
                    _buildTeacherDateHeader(date, isSelectedDateToday),
                    Expanded(
                      child: Center(
                        child: Padding(
                          padding: const EdgeInsets.all(32.0),
                          child: Column(
                            mainAxisAlignment: MainAxisAlignment.center,
                            children: [
                              Container(
                                padding: const EdgeInsets.all(16),
                                decoration: BoxDecoration(
                                  color: Colors.amber.shade50,
                                  shape: BoxShape.circle,
                                ),
                                child: Icon(
                                  Icons.calendar_today_rounded,
                                  size: 48,
                                  color: Colors.amber.shade800,
                                ),
                              ),
                              const SizedBox(height: 24),
                              const Text(
                                'No Attendance Required',
                                textAlign: TextAlign.center,
                                style: TextStyle(
                                  fontSize: 18,
                                  fontWeight: FontWeight.w900,
                                  color: Colors.black87,
                                ),
                              ),
                              const SizedBox(height: 12),
                              Text(
                                'Attendance is not required for the selected date because it is a scheduled holiday or weekend.\n\nPlease choose another working day to mark student attendance.',
                                textAlign: TextAlign.center,
                                style: TextStyle(
                                  fontSize: 14,
                                  color: Colors.grey.shade600,
                                  height: 1.5,
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                    ),
                  ],
                );
              }

              if (_students.isEmpty) {
                return Column(
                  children: [
                    _buildTeacherDateHeader(date, isSelectedDateToday),
                    const Expanded(
                      child: Center(
                        child: Text(
                          'No active students found in this class.',
                          style: TextStyle(color: Colors.grey, fontWeight: FontWeight.bold),
                        ),
                      ),
                    ),
                  ],
                );
              }

              return Column(
                children: [
                  // Heading showing Swipe date with calendar picker
                  _buildTeacherDateHeader(date, isSelectedDateToday),
                  
                  Expanded(
                    child: ListView.builder(
                      controller: _teacherListScrollController,
                      padding: const EdgeInsets.symmetric(horizontal: 16),
                      itemCount: _students.length,
                      itemBuilder: (context, idx) {
                        final student = _students[idx];
                        final sId = student['id'] as int;
                        final rollNo = student['roll_no'] ?? student['roll_number'] ?? '—';
                        final sName = student['name'] ?? '';
                        final sPhoto = (student['photo_path'] ??
                                student['photo'] ??
                                student['student_photo'] ??
                                student['photo_url'] ??
                                '')
                            .toString();
                        final currentMark = _tempAttendance[sId];

                        final isEditable = !_isSubmittedForSelectedDate && !_isLoadingAttendanceForDate;
                        final isHighlighted = sId == _highlightedStudentId;

                        return Container(
                          margin: const EdgeInsets.symmetric(vertical: 6),
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(
                            color: isHighlighted ? Colors.red.shade50 : Colors.white,
                            borderRadius: BorderRadius.circular(12),
                            border: Border.all(
                              color: isHighlighted
                                ? Colors.red
                                : (currentMark != null 
                                    ? _getStatusColor(currentMark).withOpacity(0.3) 
                                    : Colors.grey.shade200),
                              width: isHighlighted ? 2.5 : (currentMark != null ? 1.5 : 1.0),
                            ),
                          ),
                          child: Row(
                            children: [
                              // Student Profile Avatar with Full-View Zoom
                              ProfileAvatarView(
                                photoUrl: sPhoto,
                                baseUrl: widget.attendanceService.baseUrl,
                                name: sName,
                                size: 40,
                                entityType: 'student',
                                heroTag: 'attendance_student_avatar_${sId}_$sPhoto',
                              ),
                              const SizedBox(width: 12),

                              // Roll & Name block
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text(
                                      'Roll No. $rollNo',
                                      style: const TextStyle(fontSize: 10, fontWeight: FontWeight.bold, color: Colors.grey),
                                    ),
                                    const SizedBox(height: 2),
                                    Text(
                                      sName,
                                      style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w900, color: Colors.black87),
                                    ),
                                  ],
                                ),
                              ),

                              // Middle Green Check Indicator (Instantly shown when P, A, or L is selected!)
                              if (currentMark != null && currentMark.isNotEmpty)
                                Padding(
                                  padding: const EdgeInsets.symmetric(horizontal: 6),
                                  child: Container(
                                    padding: const EdgeInsets.all(2),
                                    decoration: const BoxDecoration(
                                      color: Color(0xFFE8F5E9),
                                      shape: BoxShape.circle,
                                    ),
                                    child: const Icon(
                                      Icons.check_circle_rounded,
                                      color: Color(0xFF2E7D32),
                                      size: 22,
                                    ),
                                  ),
                                ),

                              const SizedBox(width: 4),
                              
                              // Segmented Controls (50% larger PAL Boxes!)
                              Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  _buildStatusChip('Present', 'Present', sId, isEditable),
                                  const SizedBox(width: 6),
                                  _buildStatusChip('Absent', 'Absent', sId, isEditable),
                                  const SizedBox(width: 6),
                                  _buildStatusChip('Leave', 'Leave', sId, isEditable),
                                ],
                              ),
                            ],
                          ),
                        );
                      },
                    ),
                  ),
                ],
              );
            },
          ),
        ),

        // Submit Button (only for past/today if not already submitted, and not Sunday/holiday)
        if (_canMarkAttendanceForSelectedDate)
          Padding(
            padding: const EdgeInsets.all(16),
            child: SizedBox(
              width: double.infinity,
              height: 50,
              child: ElevatedButton(
                onPressed: _isTeacherSubmitting ? null : _submitAttendance,
                style: ElevatedButton.styleFrom(
                  backgroundColor: const Color(0xFFD97706),
                  foregroundColor: Colors.white,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                  elevation: 0,
                ),
                child: _isTeacherSubmitting
                    ? const CircularProgressIndicator(valueColor: AlwaysStoppedAnimation(Colors.white))
                    : const Text(
                        'Submit Attendance',
                        style: TextStyle(fontWeight: FontWeight.w900, fontSize: 16),
                      ),
              ),
            ),
          ),
      ],
    );
  }

  Widget _buildStatusChip(String label, String value, int studentId, bool isEditable) {
    final isSelected = _tempAttendance[studentId] == value;
    final color = _getStatusColor(value);

    return InkWell(
      onTap: isEditable 
          ? () {
              setState(() {
                _tempAttendance[studentId] = value;
              });
            }
          : null,
      borderRadius: BorderRadius.circular(10),
      child: Container(
        width: 42,
        height: 42,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: isSelected ? color.withOpacity(0.18) : Colors.grey.shade100,
          borderRadius: BorderRadius.circular(10),
          border: Border.all(
            color: isSelected ? color : Colors.grey.shade300,
            width: isSelected ? 2.0 : 1.0,
          ),
          boxShadow: isSelected ? [
            BoxShadow(
              color: color.withOpacity(0.18),
              blurRadius: 4,
              offset: const Offset(0, 2),
            )
          ] : [],
        ),
        child: Text(
          label[0], // P / A / L
          style: TextStyle(
            fontWeight: FontWeight.w900,
            fontSize: 16,
            color: isSelected ? color : Colors.grey.shade700,
          ),
        ),
      ),
    );
  }

  Widget _buildTeacherStatusBadge() {
    if (_isSubmittedForSelectedDate) {
      return Container(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
        decoration: BoxDecoration(
          color: Colors.blue.shade50,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: Colors.blue.shade200),
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.check_circle_rounded, size: 16, color: Colors.blue.shade700),
            const SizedBox(width: 6),
            Text(
              'Attendance Submitted',
              style: TextStyle(
                color: Colors.blue.shade700,
                fontWeight: FontWeight.bold,
                fontSize: 12,
              ),
            ),
          ],
        ),
      );
    }

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
      decoration: BoxDecoration(
        color: Colors.amber.shade50,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: Colors.amber.shade200),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(
            Icons.pending_actions_rounded,
            size: 16,
            color: Colors.amber.shade800,
          ),
          const SizedBox(width: 6),
          Text(
            'Attendance Pending',
            style: TextStyle(
              color: Colors.amber.shade800,
              fontWeight: FontWeight.bold,
              fontSize: 12,
            ),
          ),
        ],
      ),
    );
  }
}
