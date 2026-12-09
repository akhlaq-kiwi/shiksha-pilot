import 'dart:convert';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:school_hub/services/http_service.dart' as http;

class AttendanceService {
  final String baseUrl;
  final String token;

  AttendanceService({required this.baseUrl, required this.token});

  Map<String, String> _headers([int? studentId]) => {
        'Content-Type': 'application/json',
        'Authorization': 'Bearer $token',
        if (studentId != null) 'X-Student-Id': studentId.toString(),
      };

  // Student/Parent: Fetch student attendance history
  Future<List<dynamic>> getStudentAttendance(int? studentId) async {
    final uri = Uri.parse('$baseUrl/api/student/attendance').replace(
      queryParameters: studentId != null ? {'student_id': studentId.toString()} : null,
    );
    final response = await http.get(uri, headers: _headers(studentId));

    if (response.statusCode == 200) {
      return http.decodeJson(response, fallbackError: 'Failed to load attendance.')['data'] ?? [];
    } else {
      throw Exception(http.extractErrorMessage(response, fallback: 'Failed to load attendance.'));
    }
  }

  // Teacher: Fetch assigned classes (respecting selected/working academic year)
  Future<List<dynamic>> getTeacherClasses({int? academicYearId}) async {
    int? targetAyId = academicYearId;
    if (targetAyId == null) {
      try {
        final prefs = await SharedPreferences.getInstance();
        final raw = prefs.get('selected_academic_year_id');
        if (raw != null) {
          targetAyId = int.tryParse(raw.toString());
        }
      } catch (_) {}
    }

    final queryParams = <String, String>{
      'only_assigned': '1',
      if (targetAyId != null) 'academic_year_id': targetAyId.toString(),
    };
    final uri = Uri.parse('$baseUrl/api/teacher/classes').replace(
      queryParameters: queryParams,
    );
    final response = await http.get(uri, headers: _headers());

    if (response.statusCode == 200) {
      return http.decodeJson(response, fallbackError: 'Failed to load classes.')['data'] ?? [];
    } else {
      throw Exception(http.extractErrorMessage(response, fallback: 'Failed to load classes.'));
    }
  }

  // Teacher: Fetch students list for a class
  Future<List<dynamic>> getTeacherStudents(int classId) async {
    final uri = Uri.parse('$baseUrl/api/teacher/students?class_id=$classId');
    final response = await http.get(uri, headers: _headers());

    if (response.statusCode == 200) {
      return http.decodeJson(response, fallbackError: 'Failed to load students.')['data'] ?? [];
    } else {
      throw Exception(http.extractErrorMessage(response, fallback: 'Failed to load students.'));
    }
  }

  // Teacher: Fetch attendance marked for a class on a date
  Future<List<dynamic>> getTeacherAttendanceHistory(int classId, String dateYyyyMmDd) async {
    final uri = Uri.parse('$baseUrl/api/teacher/attendance?class_id=$classId&date=$dateYyyyMmDd');
    final response = await http.get(uri, headers: _headers());

    if (response.statusCode == 200) {
      return http.decodeJson(response, fallbackError: 'Failed to load attendance history.')['data'] ?? [];
    } else {
      throw Exception(http.extractErrorMessage(response, fallback: 'Failed to load attendance history.'));
    }
  }

  // Teacher: Fetch all attendance records for a class across an academic session date range
  Future<List<dynamic>> getTeacherAttendanceRange(
    int classId,
    String startDateYyyyMmDd,
    String endDateYyyyMmDd,
  ) async {
    final uri = Uri.parse('$baseUrl/api/teacher/attendance').replace(
      queryParameters: {
        'class_id': classId.toString(),
        'start_date': startDateYyyyMmDd,
        'end_date': endDateYyyyMmDd,
      },
    );
    final response = await http.get(uri, headers: _headers());

    if (response.statusCode == 200) {
      return http.decodeJson(response, fallbackError: 'Failed to load attendance register.')['data'] ?? [];
    } else {
      throw Exception(http.extractErrorMessage(response, fallback: 'Failed to load attendance register.'));
    }
  }

  Never _throwAttendanceError(http.Response response) {
    try {
      final decoded = http.decodeJson(response, fallbackError: 'Failed to mark attendance.');
      if (decoded is Map) {
        final msg = (decoded['message'] ?? 'Failed to mark attendance.').toString();
        final errors = decoded['errors'];
        if (errors is Map && errors.isNotEmpty) {
          final details = errors.values.join(', ');
          throw Exception('$msg: $details');
        }
        throw Exception(msg);
      }
    } catch (e) {
      if (e is http.AppServerException || e is Exception) rethrow;
    }
    throw Exception(http.extractErrorMessage(response, fallback: 'Failed to mark attendance.'));
  }

  // Teacher: Mark attendance for a student on a date
  Future<void> markTeacherAttendance({
    required int studentId,
    required int classId,
    required String dateYyyyMmDd,
    required String status, // 'Present', 'Absent', 'Leave'
  }) async {
    final uri = Uri.parse('$baseUrl/api/teacher/attendance');
    final body = {
      'student_id': studentId,
      'class_id': classId,
      'date': dateYyyyMmDd,
      'status': status,
    };
    final response = await http.post(
      uri,
      headers: _headers(),
      body: json.encode(body),
    );

    if (response.statusCode != 200 && response.statusCode != 201) {
      _throwAttendanceError(response);
    }
  }

  // Teacher: Mark attendance for an entire class on a date in batch
  Future<void> markTeacherAttendanceBatch({
    required int classId,
    required String dateYyyyMmDd,
    required List<Map<String, dynamic>> records,
  }) async {
    final uri = Uri.parse('$baseUrl/api/teacher/attendance');
    final body = {
      'class_id': classId,
      'date': dateYyyyMmDd,
      'records': records,
    };
    final response = await http.post(
      uri,
      headers: _headers(),
      body: json.encode(body),
    );

    if (response.statusCode != 200 && response.statusCode != 201) {
      _throwAttendanceError(response);
    }
  }

  // Fetch working academic year (user-selected session first, then active/current fallback)
  Future<Map<String, dynamic>?> getWorkingAcademicYear() async {
    final uri = Uri.parse('$baseUrl/api/school/academic-years');
    final response = await http.get(uri, headers: _headers());
    if (response.statusCode == 200) {
      final decoded = http.decodeJson(response, fallbackError: 'Failed to load academic years.');
      final rawList = (decoded is Map ? decoded['data'] : null) as List<dynamic>? ?? [];
      if (rawList.isEmpty) return null;

      int? selectedAyId;
      try {
        final prefs = await SharedPreferences.getInstance();
        final raw = prefs.get('selected_academic_year_id');
        if (raw != null) {
          selectedAyId = int.tryParse(raw.toString());
        }
      } catch (_) {}

      if (selectedAyId != null) {
        for (final item in rawList) {
          if (item is Map && int.tryParse(item['id']?.toString() ?? '') == selectedAyId) {
            return Map<String, dynamic>.from(item);
          }
        }
      }

      for (final item in rawList) {
        if (item is Map && (item['is_current'] == 1 || item['is_current'] == true)) {
          return Map<String, dynamic>.from(item);
        }
      }
      for (final item in rawList) {
        if (item is Map && item['status']?.toString().toUpperCase() == 'ACTIVE') {
          return Map<String, dynamic>.from(item);
        }
      }
      final first = rawList.first;
      return first is Map ? Map<String, dynamic>.from(first) : null;
    }
    return null;
  }

  // Fetch school holidays
  Future<List<dynamic>> getHolidays() async {
    final uri = Uri.parse('$baseUrl/api/school/holidays');
    final response = await http.get(uri, headers: _headers());
    if (response.statusCode == 200) {
      return http.decodeJson(response, fallbackError: 'Failed to load holidays.')['data'] ?? [];
    } else {
      throw Exception(http.extractErrorMessage(response, fallback: 'Failed to load holidays.'));
    }
  }
}
