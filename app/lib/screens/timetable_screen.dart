import 'package:flutter/material.dart';
import 'dart:convert';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:school_hub/services/http_service.dart' as http;
import '../constants/app_colors.dart';
import '../services/timetable_service.dart';
import '../widgets/profile_avatar_view.dart';
import '../widgets/test_series_shared.dart';
import 'principal_timetable_manage_screen.dart';

class TimetableScreen extends StatefulWidget {
  final String baseUrl;
  final String token;
  final String userRole;
  final int? selectedStudentId;
  final DateTime? targetDate;
  final bool? isPrincipal;

  const TimetableScreen({
    super.key,
    required this.baseUrl,
    required this.token,
    required this.userRole,
    this.selectedStudentId,
    this.targetDate,
    this.isPrincipal,
  });

  @override
  State<TimetableScreen> createState() => _TimetableScreenState();
}

class _TimetableScreenState extends State<TimetableScreen> {
  late TimetableService _service;
  late DateTime _selectedDate;
  final ScrollController _scrollController = ScrollController();
  
  List<dynamic> _periods = [];
  List<dynamic> _holidays = [];
  bool _isLoading = true;
  bool _isOffline = false;
  String _errorText = '';

  late bool _isPrincipal;
  bool _canManageTimetable = false;

  @override
  void initState() {
    super.initState();
    _markTimetableNotificationsRead();
    _isPrincipal = widget.isPrincipal ??
        (widget.userRole.toUpperCase() == 'PRINCIPAL');
    _service = TimetableService(baseUrl: widget.baseUrl, token: widget.token);
    _checkTimetableAccess();
    final initialDate = widget.targetDate ?? DateTime.now();
    _selectedDate = DateTime(initialDate.year, initialDate.month, initialDate.day);
    // If target day is Sunday, default to Monday
    if (_selectedDate.weekday == DateTime.sunday) {
      _selectedDate = _selectedDate.add(const Duration(days: 1));
      _selectedDate = DateTime(_selectedDate.year, _selectedDate.month, _selectedDate.day);
    }
    _loadSchedule();
  }

  Future<void> _markTimetableNotificationsRead() async {
    try {
      final roleUpper = widget.userRole.toUpperCase();
      final bool isSchoolStaff = (roleUpper == 'TEACHER' ||
          roleUpper == 'PRINCIPAL' ||
          roleUpper == 'SCHOOL_ADMIN' ||
          roleUpper == 'SUPER_ADMIN');
      final String path = isSchoolStaff
          ? ((roleUpper == 'SCHOOL_ADMIN' || roleUpper == 'SUPER_ADMIN')
              ? '/api/school/notifications/0/read'
              : '/api/teacher/notifications/0/read')
          : '/api/student/notifications/0/read';

      final uri = Uri.parse('${widget.baseUrl}$path').replace(
        queryParameters: (!isSchoolStaff && widget.selectedStudentId != null)
            ? {'student_id': widget.selectedStudentId.toString()}
            : null,
      );
      final headers = {
        'Content-Type': 'application/json',
        'Authorization': 'Bearer ${widget.token}',
        if (!isSchoolStaff && widget.selectedStudentId != null) 'X-Student-Id': widget.selectedStudentId.toString(),
      };

      await http.post(
        uri,
        headers: headers,
        body: json.encode({'module': 'timetable'}),
      );
    } catch (_) {}
  }

  Future<void> _checkTimetableAccess() async {
    final prefs = await SharedPreferences.getInstance();
    final roleUpper = widget.userRole.toUpperCase();
    final isPrincLocal = (prefs.getBool('is_principal') ?? false) ||
        (roleUpper == 'PRINCIPAL') ||
        (widget.isPrincipal ?? false);
    if (mounted && _isPrincipal != isPrincLocal) {
      setState(() {
        _isPrincipal = isPrincLocal;
      });
    }

    if (roleUpper == 'TEACHER' || roleUpper == 'PRINCIPAL' || roleUpper == 'SCHOOL_ADMIN') {
      try {
        final access = await _service.getTimetableAccess();
        if (!mounted) return;
        setState(() {
          _isPrincipal = access['is_principal'] == true || isPrincLocal;
          _canManageTimetable = access['can_manage'] == true;
        });
      } catch (_) {}
    }
  }

  void _openTimetablePermissionsSheet() {
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.transparent,
      builder: (_) => TimetablePermissionsSheet(service: _service),
    );
  }

  void _openManageTimetableScreen() {
    Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) => PrincipalTimetableManageScreen(
          baseUrl: widget.baseUrl,
          token: widget.token,
        ),
      ),
    ).then((_) {
      _checkTimetableAccess();
      _loadSchedule();
    });
  }

  @override
  void dispose() {
    _scrollController.dispose();
    super.dispose();
  }

  String _getWeekdayName(int weekday) {
    switch (weekday) {
      case DateTime.monday: return 'Monday';
      case DateTime.tuesday: return 'Tuesday';
      case DateTime.wednesday: return 'Wednesday';
      case DateTime.thursday: return 'Thursday';
      case DateTime.friday: return 'Friday';
      case DateTime.saturday: return 'Saturday';
      case DateTime.sunday: return 'Sunday';
      default: return '';
    }
  }

  String _getMonthName(int month) {
    const months = [
      'January', 'February', 'March', 'April', 'May', 'June',
      'July', 'August', 'September', 'October', 'November', 'December'
    ];
    if (month >= 1 && month <= 12) {
      return months[month - 1];
    }
    return '';
  }

  String _formatDateYYYYMMDD(DateTime date) {
    final year = date.year;
    final month = date.month.toString().padLeft(2, '0');
    final day = date.day.toString().padLeft(2, '0');
    return '$year-$month-$day';
  }

  String _formatDateFriendly(DateTime date) {
    final day = date.day;
    final month = _getMonthName(date.month);
    final year = date.year;
    return '$day $month $year';
  }

  Future<void> _loadSchedule() async {
    setState(() {
      _isLoading = true;
      _errorText = '';
    });

    final dateStr = _formatDateYYYYMMDD(_selectedDate);

    try {
      try {
        final list = await _service.getHolidays();
        _holidays = list;
      } catch (_) {}

      final roleUpper = widget.userRole.toUpperCase();
      if (roleUpper == 'PARENT' || roleUpper == 'STUDENT') {
        final res = await _service.getStudentTimetable(
          studentId: widget.selectedStudentId,
          date: dateStr,
        );
        if (mounted) {
          setState(() {
            _periods = res['data'] ?? [];
            _isOffline = res['isOffline'] ?? false;
            _isLoading = false;
          });
        }
      } else {
        // Teacher
        final prefs = await SharedPreferences.getInstance();
        final userId = prefs.getInt('user_id') ?? 0;
        final res = await _service.getTeacherSchedule(
          teacherId: userId,
          date: dateStr,
        );
        if (mounted) {
          setState(() {
            _periods = res['data'] ?? [];
            _isOffline = res['isOffline'] ?? false;
            _isLoading = false;
          });

          // Auto scroll to current period if today is selected
          _scrollToCurrentPeriod();
        }
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _errorText = http.formatErrorMessage(e, fallback: 'Failed to load timetable.');
          _isLoading = false;
        });
      }
    }
  }

  bool _isFreePeriod(dynamic p) => p['is_free'] == true || p['is_free'] == 1;

  ({int total, int completed, int remaining}) _computeTeacherStats(DateTime now) {
    int total = 0;
    int completed = 0;
    int remaining = 0;

    final todayStr = _formatDateYYYYMMDD(now);
    final selectedStr = _formatDateYYYYMMDD(_selectedDate);
    final isToday = selectedStr == todayStr;

    for (var p in _periods) {
      if (_isFreePeriod(p)) continue;
      total++;

      final status = _getPeriodStatus(p['start_time'], p['end_time'], isToday, _selectedDate, now);
      if (status == 'Completed') {
        completed++;
      } else {
        remaining++;
      }
    }

    return (total: total, completed: completed, remaining: remaining);
  }

  void _scrollToCurrentPeriod() {
    if (_periods.isEmpty) return;
    
    final now = DateTime.now();
    final todayStr = _formatDateYYYYMMDD(now);
    final selectedStr = _formatDateYYYYMMDD(_selectedDate);
    if (selectedStr != todayStr) return;

    int currentIndex = -1;
    for (int i = 0; i < _periods.length; i++) {
      final p = _periods[i];
      if (_isFreePeriod(p)) continue;
      final status = _getPeriodStatus(p['start_time'], p['end_time'], true, _selectedDate, now);
      if (status == 'Current') {
        currentIndex = i;
        break;
      }
    }

    if (currentIndex != -1) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (_scrollController.hasClients) {
          final targetOffset = currentIndex * 125.0;
          _scrollController.animateTo(
            targetOffset.clamp(0.0, _scrollController.position.maxScrollExtent),
            duration: const Duration(milliseconds: 600),
            curve: Curves.easeInOut,
          );
        }
      });
    }
  }

  String _getPeriodStatus(
    dynamic startTime,
    dynamic endTime,
    bool isToday,
    DateTime selectedDate,
    DateTime now,
  ) {
    if (startTime == null || endTime == null) return 'Upcoming';

    final selectedDay = DateTime(selectedDate.year, selectedDate.month, selectedDate.day);
    final todayDay = DateTime(now.year, now.month, now.day);

    // If it's a past day, all are completed
    if (selectedDay.isBefore(todayDay)) {
      return 'Completed';
    }
    // If it's a future day, all are upcoming
    if (selectedDay.isAfter(todayDay)) {
      return 'Upcoming';
    }

    try {
      final startParts = startTime.toString().trim().split(':');
      final endParts = endTime.toString().trim().split(':');
      if (startParts.length < 2 || endParts.length < 2) {
        return 'Upcoming';
      }

      final startMin = int.parse(startParts[0].trim()) * 60 + int.parse(startParts[1].trim());
      final endMin = int.parse(endParts[0].trim()) * 60 + int.parse(endParts[1].trim());
      final currentMin = now.hour * 60 + now.minute;

      if (currentMin >= endMin) {
        return 'Completed';
      } else if (currentMin >= startMin && currentMin < endMin) {
        return 'Current';
      } else {
        return 'Upcoming';
      }
    } catch (e) {
      return 'Upcoming';
    }
  }

  String _formatTime12Hr(dynamic timeStr) {
    if (timeStr == null || timeStr.toString().isEmpty) return '';
    try {
      final parts = timeStr.toString().split(':');
      final hour = int.parse(parts[0]);
      final minute = int.parse(parts[1]);
      final period = hour >= 12 ? 'PM' : 'AM';
      final formattedHour = hour % 12 == 0 ? 12 : hour % 12;
      final formattedMinute = minute.toString().padLeft(2, '0');
      return '$formattedHour:$formattedMinute $period';
    } catch (e) {
      return timeStr.toString();
    }
  }

  void _onSwipe(DragEndDetails details) {
    if (details.primaryVelocity == null) return;
    if (details.primaryVelocity! < 0) {
      // Swipe Left -> Next Day
      _changeDate(1);
    } else if (details.primaryVelocity! > 0) {
      // Swipe Right -> Previous Day
      _changeDate(-1);
    }
  }

  void _changeDate(int offset) {
    DateTime target = DateTime(_selectedDate.year, _selectedDate.month, _selectedDate.day).add(Duration(days: offset));
    if (target.weekday == DateTime.sunday) {
      target = target.add(Duration(days: offset > 0 ? 1 : -1));
    }
    setState(() {
      _selectedDate = DateTime(target.year, target.month, target.day);
    });
    _loadSchedule();
  }

  DateTime get _mondayDate {
    final diff = _selectedDate.weekday - DateTime.monday;
    return DateTime(_selectedDate.year, _selectedDate.month, _selectedDate.day).subtract(Duration(days: diff));
  }

  void _selectWeekday(int index) {
    final target = _mondayDate.add(Duration(days: index));
    setState(() {
      _selectedDate = DateTime(target.year, target.month, target.day);
    });
    _loadSchedule();
  }

  Future<void> _pickDate() async {
    final picked = await showDatePicker(
      context: context,
      initialDate: _selectedDate,
      firstDate: DateTime.now().subtract(const Duration(days: 90)),
      lastDate: DateTime.now().add(const Duration(days: 90)),
      selectableDayPredicate: (date) => date.weekday != DateTime.sunday,
      builder: (context, child) {
        return Theme(
          data: Theme.of(context).copyWith(
            colorScheme: const ColorScheme.light(
              primary: Color(0xFFC26600),
              onPrimary: Colors.white,
              onSurface: Color(0xFF1E293B),
            ),
          ),
          child: child!,
        );
      },
    );

    if (picked != null) {
      final pickedDay = DateTime(picked.year, picked.month, picked.day);
      if (pickedDay != _selectedDate) {
        setState(() {
          _selectedDate = pickedDay;
        });
        _loadSchedule();
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final roleUpper = widget.userRole.toUpperCase();
    final isTeacher = roleUpper == 'TEACHER' || roleUpper == 'PRINCIPAL';
    final now = DateTime.now();
    final isTodaySelected = _formatDateYYYYMMDD(now) == _formatDateYYYYMMDD(_selectedDate);
    final dateStr = _formatDateYYYYMMDD(_selectedDate);
    final isHoliday = _holidays.any((h) => h['date'] == dateStr);
    final isSunday = _selectedDate.weekday == DateTime.sunday;

    return Scaffold(
      backgroundColor: const Color(0xFFF9F6EE),
      appBar: AppBar(
        title: Text(
          isTeacher ? "TODAY'S SCHEDULE" : "TODAY'S TIMETABLE",
          style: const TextStyle(
            fontSize: 18,
            fontWeight: FontWeight.w900,
            letterSpacing: 0.5,
            color: Color(0xFF1E293B),
          ),
        ),
        backgroundColor: Colors.transparent,
        elevation: 0,
        iconTheme: const IconThemeData(color: Color(0xFF1E293B)),
        actions: [
          if (_isPrincipal) ...[
            TextButton.icon(
              onPressed: _openTimetablePermissionsSheet,
              icon: const Icon(Icons.admin_panel_settings_rounded, size: 18),
              label: const Text(
                'Access',
                style: TextStyle(fontWeight: FontWeight.w800),
              ),
              style: TextButton.styleFrom(
                foregroundColor: TsColors.accent,
                padding: const EdgeInsets.symmetric(horizontal: 6),
              ),
            ),
            IconButton(
              icon: const Icon(Icons.settings_outlined, color: Color(0xFF1E293B)),
              tooltip: 'Manage Timetable',
              onPressed: _openManageTimetableScreen,
            ),
          ] else if (isTeacher && _canManageTimetable) ...[
            IconButton(
              icon: const Icon(Icons.calendar_today_rounded, color: Color(0xFF1E293B)),
              onPressed: _pickDate,
            ),
            IconButton(
              icon: const Icon(Icons.settings_outlined, color: Color(0xFF1E293B)),
              tooltip: 'Manage Timetable',
              onPressed: _openManageTimetableScreen,
            ),
          ] else ...[
            IconButton(
              icon: const Icon(Icons.calendar_today_rounded, color: Color(0xFF1E293B)),
              onPressed: _pickDate,
            ),
          ],
        ],
      ),
      body: Column(
        children: [
          // Weekly Nav Row (Mon-Sat identical to PrincipalTimetableManageScreen)
          _buildWeekdaySelector(),

          // Date display bar
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 6, 16, 6),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      _getWeekdayName(_selectedDate.weekday),
                      style: const TextStyle(
                        fontSize: 22,
                        fontWeight: FontWeight.w900,
                        color: Color(0xFF1E293B),
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      _formatDateFriendly(_selectedDate),
                      style: const TextStyle(
                        fontSize: 13,
                        fontWeight: FontWeight.bold,
                        color: Color(0xFF64748B),
                      ),
                    ),
                  ],
                ),
                if (isTodaySelected)
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
                    decoration: BoxDecoration(
                      color: const Color(0xFFFEF3C7),
                      borderRadius: BorderRadius.circular(20),
                    ),
                    child: const Text(
                      'TODAY',
                      style: TextStyle(
                        fontSize: 11,
                        fontWeight: FontWeight.w900,
                        color: Color(0xFFD97706),
                        letterSpacing: 0.5,
                      ),
                    ),
                  ),
              ],
            ),
          ),

          // Offline Banner
          if (_isOffline)
            Container(
              width: double.infinity,
              padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 16),
              color: Colors.amber.shade700,
              child: Row(
                children: const [
                  Icon(Icons.wifi_off_rounded, size: 16, color: Colors.white),
                  SizedBox(width: 8),
                  Text(
                    'Offline Mode. Showing last synced timetable.',
                    style: TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.bold,
                      color: Colors.white,
                    ),
                  ),
                ],
              ),
            ),

          // Teacher Summary Card
          if (isTeacher && _periods.isNotEmpty && !_isLoading && _errorText.isEmpty)
            _buildTeacherSummaryCard(now),

          // Main List
          Expanded(
            child: RefreshIndicator(
              color: const Color(0xFFC26600),
              onRefresh: _loadSchedule,
              child: GestureDetector(
                onHorizontalDragEnd: _onSwipe,
                child: _isLoading
                    ? const Center(child: CircularProgressIndicator(color: Color(0xFFC26600)))
                    : _errorText.isNotEmpty
                        ? ListView(
                            physics: const AlwaysScrollableScrollPhysics(),
                            children: [_buildErrorWidget()],
                          )
                        : (_periods.isEmpty || isHoliday || isSunday)
                            ? ListView(
                                physics: const AlwaysScrollableScrollPhysics(),
                                children: [_buildEmptyStateWidget()],
                              )
                            : ListView.builder(
                                controller: _scrollController,
                                physics: const AlwaysScrollableScrollPhysics(),
                                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
                                itemCount: _periods.length,
                                itemBuilder: (context, index) {
                                  final p = _periods[index];
                                  if (_isFreePeriod(p)) {
                                    return _buildFreePeriodCard(p);
                                  }
                                  return isTeacher 
                                      ? _buildTeacherPeriodCard(p, isTodaySelected, now)
                                      : _buildStudentPeriodCard(p);
                                },
                              ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildWeekdaySelector() {
    final monday = _mondayDate;
    const days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
      child: Row(
        children: List.generate(6, (idx) {
          final dayShort = days[idx];
          final date = monday.add(Duration(days: idx));
          final isSelected = _selectedDate.weekday == (idx + 1);

          return Expanded(
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 2.5),
              child: InkWell(
                onTap: () => _selectWeekday(idx),
                borderRadius: BorderRadius.circular(16),
                child: Container(
                  height: 54,
                  decoration: BoxDecoration(
                    color: isSelected ? const Color(0xFF1E293B) : Colors.white,
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(
                      color: isSelected ? const Color(0xFF1E293B) : const Color(0xFFE2E8F0),
                      width: isSelected ? 1.5 : 1,
                    ),
                  ),
                  child: Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Text(
                        dayShort,
                        style: TextStyle(
                          fontSize: 12.5,
                          fontWeight: FontWeight.w900,
                          color: isSelected ? Colors.white : const Color(0xFF1E293B),
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        '${date.day}',
                        style: TextStyle(
                          fontSize: 11,
                          fontWeight: FontWeight.bold,
                          color: isSelected ? Colors.white70 : const Color(0xFF64748B),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          );
        }),
      ),
    );
  }

  Widget _buildTeacherSummaryCard(DateTime now) {
    final stats = _computeTeacherStats(now);
    return Container(
      margin: const EdgeInsets.fromLTRB(16, 6, 16, 8),
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: const Color(0xFFFFFDF7),
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: const Color(0xFFE2E8F0), width: 1.5),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withOpacity(0.03),
            blurRadius: 10,
            offset: const Offset(0, 4),
          ),
        ],
      ),
      child: Row(
        mainAxisAlignment: MainAxisAlignment.spaceAround,
        children: [
          _buildSummaryItem('Today\'s Classes', stats.total.toString(), const Color(0xFF1E293B)),
          _buildSummaryItem('Completed', stats.completed.toString(), const Color(0xFF16A34A)),
          _buildSummaryItem('Remaining', stats.remaining.toString(), const Color(0xFFC26600)),
        ],
      ),
    );
  }

  Widget _buildSummaryItem(String label, String val, Color valColor) {
    return Column(
      children: [
        Text(
          val,
          style: TextStyle(fontSize: 22, fontWeight: FontWeight.w900, color: valColor),
        ),
        const SizedBox(height: 4),
        Text(
          label,
          style: const TextStyle(fontSize: 11.5, fontWeight: FontWeight.bold, color: Color(0xFF64748B)),
        ),
      ],
    );
  }

  Widget _buildStudentPeriodCard(dynamic p) {
    final isSub = p['is_substitute'] == true;
    final tName = p['teacher_name'] ?? 'No Teacher';

    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      padding: const EdgeInsets.all(16.0),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: const Color(0xFFE2E8F0)),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withOpacity(0.02),
            blurRadius: 8,
            offset: const Offset(0, 2),
          ),
        ],
      ),
      child: Row(
        children: [
          // Period Number circle
          Container(
            width: 44,
            height: 44,
            decoration: const BoxDecoration(
              color: Color(0xFFFEF3C7),
              shape: BoxShape.circle,
            ),
            child: Center(
              child: Text(
                'P${p['period_number']}',
                style: const TextStyle(
                  fontSize: 15,
                  fontWeight: FontWeight.w900,
                  color: Color(0xFFC26600),
                ),
              ),
            ),
          ),
          const SizedBox(width: 16),
          // Middle Details
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        (p['subject_name'] ?? 'No Subject').toString().toUpperCase(),
                        style: const TextStyle(
                          fontSize: 16,
                          fontWeight: FontWeight.w900,
                          color: Color(0xFF1E293B),
                        ),
                      ),
                    ),
                    if (isSub)
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                        decoration: BoxDecoration(
                          color: const Color(0xFFFEF3C7),
                          borderRadius: BorderRadius.circular(6),
                        ),
                        child: const Text(
                          'Substitute',
                          style: TextStyle(
                            fontSize: 10,
                            fontWeight: FontWeight.w900,
                            color: Color(0xFFD97706),
                          ),
                        ),
                      ),
                  ],
                ),
                const SizedBox(height: 6),
                Row(
                  children: [
                    const Icon(Icons.person_outline, size: 14, color: Color(0xFF64748B)),
                    const SizedBox(width: 4),
                    Text(
                      tName,
                      style: TextStyle(
                        fontSize: 13,
                        fontWeight: FontWeight.bold,
                        color: isSub ? const Color(0xFFD97706) : const Color(0xFF475569),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 4),
                Row(
                  children: [
                    const Icon(Icons.access_time_rounded, size: 14, color: Color(0xFF64748B)),
                    const SizedBox(width: 4),
                    Text(
                      '${_formatTime12Hr(p['start_time'])} – ${_formatTime12Hr(p['end_time'])}',
                      style: const TextStyle(
                        fontSize: 12,
                        fontWeight: FontWeight.bold,
                        color: Color(0xFF64748B),
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
          const SizedBox(width: 12),
        ],
      ),
    );
  }

  Widget _buildTeacherPeriodCard(dynamic p, bool isTodaySelected, DateTime now) {
    final status = _getPeriodStatus(p['start_time'], p['end_time'], isTodaySelected, _selectedDate, now);
    final isBackup = p['is_backup'] == true;
    final hasConflict = p['has_conflict'] == true;
    final isCurrent = status == 'Current';

    final className = p['class_name'] ?? '';
    final classSection = p['class_section'] ?? '';
    String classDisplay = classSection.isNotEmpty 
        ? '$className-$classSection' 
        : className;
    if (classDisplay.isNotEmpty && !classDisplay.toLowerCase().startsWith('class')) {
      classDisplay = 'Class $classDisplay';
    }

    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      padding: const EdgeInsets.all(16.0),
      decoration: BoxDecoration(
        color: isCurrent ? const Color(0xFFFFFDF7) : Colors.white,
        borderRadius: BorderRadius.circular(20),
        border: Border.all(
          color: isCurrent ? const Color(0xFFC26600) : const Color(0xFFE2E8F0), 
          width: isCurrent ? 2 : 1,
        ),
        boxShadow: [
          BoxShadow(
            color: isCurrent 
                ? const Color(0xFFC26600).withOpacity(0.08)
                : Colors.black.withOpacity(0.02),
            blurRadius: isCurrent ? 12 : 6,
            offset: const Offset(0, 3),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 42,
                height: 42,
                decoration: BoxDecoration(
                  color: isCurrent ? const Color(0xFFFEF3C7) : const Color(0xFFF1F5F9),
                  shape: BoxShape.circle,
                ),
                child: Center(
                  child: Text(
                    'P${p['period_number']}',
                    style: TextStyle(
                      fontSize: 14,
                      fontWeight: FontWeight.w900,
                      color: isCurrent ? const Color(0xFFC26600) : const Color(0xFF1E293B),
                    ),
                  ),
                ),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      (p['subject_name'] ?? 'No Subject').toString().toUpperCase(),
                      style: const TextStyle(
                        fontSize: 15.5,
                        fontWeight: FontWeight.w900,
                        color: Color(0xFF1E293B),
                      ),
                    ),
                    const SizedBox(height: 3),
                    Text(
                      '${_formatTime12Hr(p['start_time'])} – ${_formatTime12Hr(p['end_time'])}',
                      style: const TextStyle(
                        fontSize: 12,
                        fontWeight: FontWeight.bold,
                        color: Color(0xFF64748B),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 16),
              Column(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  if (classDisplay.isNotEmpty)
                    Text(
                      classDisplay,
                      style: const TextStyle(
                        fontSize: 14,
                        fontWeight: FontWeight.w900,
                        color: Color(0xFFC26600),
                      ),
                    ),
                  if (isBackup) ...[
                    const SizedBox(height: 4),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2.5),
                      decoration: BoxDecoration(
                        color: const Color(0xFFFEF3C7),
                        borderRadius: BorderRadius.circular(6),
                      ),
                      child: const Text(
                        'Backup',
                        style: TextStyle(
                          fontSize: 9,
                          fontWeight: FontWeight.w900,
                          color: Color(0xFFD97706),
                        ),
                      ),
                    ),
                  ],
                ],
              ),
            ],
          ),
          if (hasConflict) ...[
            const SizedBox(height: 12),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(10),
              decoration: BoxDecoration(
                color: Colors.red.shade50,
                borderRadius: BorderRadius.circular(8),
              ),
              child: Row(
                children: [
                  Icon(Icons.warning_amber_rounded, size: 16, color: Colors.red.shade900),
                  const SizedBox(width: 8),
                  const Expanded(
                    child: Text(
                      'Schedule Conflict. Please contact School Administration.',
                      style: TextStyle(
                        fontSize: 11,
                        fontWeight: FontWeight.w900,
                        color: Color(0xFFB71C1C),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }

  Widget _buildFreePeriodCard(dynamic p) {
    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      padding: const EdgeInsets.all(16.0),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: const Color(0xFFE2E8F0), width: 1),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withOpacity(0.02),
            blurRadius: 6,
            offset: const Offset(0, 2),
          ),
        ],
      ),
      child: Row(
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: [
          Row(
            children: [
              Container(
                width: 42,
                height: 42,
                decoration: const BoxDecoration(
                  color: Color(0xFFF1F5F9),
                  shape: BoxShape.circle,
                ),
                child: Center(
                  child: Text(
                    'P${p['period_number']}',
                    style: const TextStyle(
                      fontSize: 14,
                      fontWeight: FontWeight.w900,
                      color: Color(0xFF64748B),
                    ),
                  ),
                ),
              ),
              const SizedBox(width: 14),
              Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Free Period',
                    style: TextStyle(
                      fontSize: 15,
                      fontWeight: FontWeight.bold,
                      color: Color(0xFF64748B),
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    '${_formatTime12Hr(p['start_time'])} – ${_formatTime12Hr(p['end_time'])}',
                    style: const TextStyle(
                      fontSize: 11.5,
                      fontWeight: FontWeight.bold,
                      color: Color(0xFF94A3B8),
                    ),
                  ),
                ],
              ),
            ],
          ),
          const Icon(Icons.coffee_rounded, size: 20, color: Color(0xFF94A3B8)),
        ],
      ),
    );
  }

  Widget _buildEmptyStateWidget() {
    final dateStr = _formatDateYYYYMMDD(_selectedDate);
    final isHoliday = _holidays.any((h) => h['date'] == dateStr);
    final isSunday = _selectedDate.weekday == DateTime.sunday;

    String msg = 'No classes scheduled today.';
    IconData icon = Icons.schedule_rounded;

    if (isSunday) {
      msg = 'No timetable scheduled for today.';
      icon = Icons.calendar_today_rounded;
    } else if (isHoliday) {
      final hName = _holidays.firstWhere((h) => h['date'] == dateStr, orElse: () => null)?['name'] ?? 'School Holiday';
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24.0),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              const Icon(Icons.beach_access_rounded, size: 64, color: Color(0xFFC26600)),
              const SizedBox(height: 16),
              Text(
                hName,
                style: const TextStyle(
                  fontSize: 20,
                  fontWeight: FontWeight.w900,
                  color: Color(0xFF1E293B),
                ),
              ),
              const SizedBox(height: 8),
              const Text(
                'No periods are scheduled today.',
                textAlign: TextAlign.center,
                style: TextStyle(
                  fontSize: 14,
                  fontWeight: FontWeight.bold,
                  color: Color(0xFF64748B),
                ),
              ),
            ],
          ),
        ),
      );
    }

    return Center(
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          Icon(icon, size: 64, color: const Color(0xFFCBD5E1)),
          const SizedBox(height: 16),
          Text(
            msg,
            textAlign: TextAlign.center,
            style: const TextStyle(
              fontSize: 16,
              fontWeight: FontWeight.bold,
              color: Color(0xFF64748B),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildErrorWidget() {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24.0),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Text(
              _errorText,
              textAlign: TextAlign.center,
              style: const TextStyle(color: Colors.red, fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 16),
            ElevatedButton(
              onPressed: _loadSchedule,
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFF1E293B),
                foregroundColor: Colors.white,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 12),
              ),
              child: const Text('Retry'),
            ),
          ],
        ),
      ),
    );
  }
}

class TimetablePermissionsSheet extends StatefulWidget {
  final TimetableService service;

  const TimetablePermissionsSheet({super.key, required this.service});

  @override
  State<TimetablePermissionsSheet> createState() =>
      _TimetablePermissionsSheetState();
}

class _TimetablePermissionsSheetState
    extends State<TimetablePermissionsSheet> {
  bool _loading = true;
  String _error = '';
  String _search = '';
  List<Map<String, dynamic>> _teachers = [];
  final Set<int> _savingIds = {};

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = '';
    });
    try {
      final list = await widget.service.getTimetablePermissions();
      if (!mounted) return;
      setState(() {
        final Map<String, Map<String, dynamic>> deduped = {};
        for (final raw in list) {
          final t = Map<String, dynamic>.from(raw);
          final isPrin = t['is_principal'] == true ||
              (t['designation'] ?? '').toString().toLowerCase().contains('principal') ||
              (t['role'] ?? '').toString().toLowerCase().contains('principal');
          if (isPrin) continue;

          final phone = (t['phone'] ?? '').toString().replaceAll(RegExp(r'\D'), '');
          final key = phone.length >= 10
              ? phone.substring(phone.length - 10)
              : (t['name'] ?? '').toString().trim().toLowerCase();

          if (deduped.containsKey(key)) {
            if (t['can_manage'] == true) {
              deduped[key]!['can_manage'] = true;
            }
          } else {
            deduped[key] = t;
          }
        }
        _teachers = deduped.values.toList();
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _error = http.isNetworkError(e)
            ? http.kNetworkErrorMessage
            : http.formatErrorMessage(e);
        _loading = false;
      });
    }
  }

  Future<void> _toggleTeacher(Map<String, dynamic> teacher, bool newVal) async {
    final staffId = (teacher['staff_id'] as num).toInt();
    final oldVal = teacher['can_manage'] == true;
    setState(() {
      teacher['can_manage'] = newVal;
      _savingIds.add(staffId);
    });

    try {
      await widget.service.setTimetablePermission(
        staffId: staffId,
        canManage: newVal,
      );
      if (!mounted) return;
      setState(() {
        _savingIds.remove(staffId);
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        teacher['can_manage'] = oldVal;
        _savingIds.remove(staffId);
      });
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(http.isNetworkError(e)
              ? http.kNetworkErrorMessage
              : http.formatErrorMessage(e)),
          backgroundColor: AppColors.danger600,
          behavior: SnackBarBehavior.floating,
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final filtered = _teachers.where((t) {
      final isPrin = t['is_principal'] == true ||
          (t['designation'] ?? '').toString().toLowerCase().contains('principal') ||
          (t['role'] ?? '').toString().toLowerCase().contains('principal');
      if (isPrin) return false;
      if (_search.isEmpty) return true;
      final q = _search.toLowerCase();
      final name = (t['name'] ?? '').toString().toLowerCase();
      final subj = (t['designation'] ?? '').toString().toLowerCase();
      final phone = (t['phone'] ?? '').toString().toLowerCase();
      return name.contains(q) || subj.contains(q) || phone.contains(q);
    }).toList();

    return DraggableScrollableSheet(
      initialChildSize: 0.78,
      minChildSize: 0.5,
      maxChildSize: 0.94,
      builder: (_, scrollCtrl) {
        return Container(
          decoration: BoxDecoration(
            color: isDark ? AppColors.darkSurfaceRaised : Colors.white,
            borderRadius: const BorderRadius.vertical(top: Radius.circular(24)),
          ),
          child: Column(
            children: [
              const SizedBox(height: 10),
              Container(
                width: 44,
                height: 4,
                decoration: BoxDecoration(
                  color: isDark ? TsColors.darkBorder : AppColors.borderStrong,
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(20, 14, 16, 10),
                child: Row(
                  children: [
                    const Icon(Icons.admin_panel_settings_rounded,
                        color: TsColors.accent),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            'Teacher Creator Access',
                            style: TextStyle(
                              fontSize: 17,
                              fontWeight: FontWeight.w800,
                              color: isDark
                                  ? AppColors.darkTextPrimary
                                  : AppColors.textPrimary,
                            ),
                          ),
                          Text(
                            'Grant teachers permission to create & update Timetable',
                            style: TextStyle(
                              fontSize: 12,
                              color: isDark
                                  ? AppColors.darkTextSecondary
                                  : AppColors.textMuted,
                            ),
                          ),
                        ],
                      ),
                    ),
                    IconButton(
                      onPressed: () => Navigator.pop(context),
                      icon: const Icon(Icons.close_rounded),
                    ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 16),
                child: TextField(
                  onChanged: (v) => setState(() => _search = v.trim()),
                  decoration: InputDecoration(
                    hintText: 'Search teacher by name or subject...',
                    prefixIcon: const Icon(Icons.search_rounded, size: 20),
                    isDense: true,
                    filled: true,
                    fillColor: isDark
                        ? TsColors.darkSurfaceElevated
                        : AppColors.surfaceSunken,
                    border: OutlineInputBorder(
                      borderRadius: BorderRadius.circular(12),
                      borderSide: BorderSide.none,
                    ),
                  ),
                ),
              ),
              const SizedBox(height: 10),
              Expanded(
                child: _loading
                    ? const Center(child: CircularProgressIndicator())
                    : _error.isNotEmpty
                        ? Center(
                            child: Padding(
                              padding: const EdgeInsets.all(20),
                              child: Text(_error, textAlign: TextAlign.center),
                            ),
                          )
                        : filtered.isEmpty
                            ? const Center(child: Text('No teachers found.'))
                            : ListView.separated(
                                controller: scrollCtrl,
                                padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
                                itemCount: filtered.length,
                                separatorBuilder: (_, __) =>
                                    const SizedBox(height: 8),
                                itemBuilder: (_, i) {
                                  final t = filtered[i];
                                  final staffId = (t['staff_id'] as num).toInt();
                                  final isPrincipalStaff =
                                      t['is_principal'] == true;
                                  final canManage = t['can_manage'] == true;
                                  final saving = _savingIds.contains(staffId);
                                  final name = (t['name'] ?? 'Teacher').toString();
                                  final subj =
                                      (t['designation'] ?? '')
                                          .toString()
                                          .trim();

                                  return Container(
                                    padding: const EdgeInsets.symmetric(
                                        horizontal: 12, vertical: 10),
                                    decoration: BoxDecoration(
                                      color: isDark
                                          ? TsColors.darkSurfaceElevated
                                          : AppColors.surfaceSunken,
                                      borderRadius: BorderRadius.circular(14),
                                      border: Border.all(
                                        color: isDark
                                            ? TsColors.darkBorder
                                            : AppColors.borderSubtle,
                                      ),
                                    ),
                                    child: Row(
                                      children: [
                                        ProfileAvatarView(
                                          photoUrl: widget.service
                                              .resolveMediaUrl(
                                                  t['photo_path']?.toString()),
                                          baseUrl: widget.service.baseUrl,
                                          name: name,
                                          size: 42,
                                          entityType: 'teacher',
                                          heroTag:
                                              'tt_perm_teacher_${staffId}_$name',
                                          fallbackColor: TsColors.accent,
                                          fallbackBgColor: TsColors.accentSoft,
                                          borderColor: TsColors.accentBorder,
                                          enableZoom: true,
                                        ),
                                        const SizedBox(width: 12),
                                        Expanded(
                                          child: Column(
                                            crossAxisAlignment:
                                                CrossAxisAlignment.start,
                                            children: [
                                              Text(
                                                name,
                                                style: TextStyle(
                                                  fontSize: 14,
                                                  fontWeight: FontWeight.w800,
                                                  color: isDark
                                                      ? AppColors.darkTextPrimary
                                                      : AppColors.textPrimary,
                                                ),
                                              ),
                                              Text(
                                                isPrincipalStaff
                                                    ? 'Principal (Always Allowed)'
                                                    : (subj.isNotEmpty
                                                        ? subj
                                                        : 'Teacher'),
                                                style: TextStyle(
                                                  fontSize: 11.5,
                                                  color: isDark
                                                      ? AppColors
                                                          .darkTextSecondary
                                                      : AppColors.textMuted,
                                                ),
                                              ),
                                            ],
                                          ),
                                        ),
                                        if (saving)
                                          const SizedBox(
                                            width: 24,
                                            height: 24,
                                            child: CircularProgressIndicator(
                                              strokeWidth: 2,
                                              color: TsColors.accent,
                                            ),
                                          )
                                        else
                                          Switch.adaptive(
                                            value: canManage,
                                            activeTrackColor: TsColors.accent,
                                            onChanged: isPrincipalStaff
                                                ? null
                                                : (v) => _toggleTeacher(t, v),
                                          ),
                                      ],
                                    ),
                                  );
                                },
                              ),
              ),
            ],
          ),
        );
      },
    );
  }
}
