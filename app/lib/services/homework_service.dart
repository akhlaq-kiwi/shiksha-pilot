import 'dart:convert';
import 'dart:io';
import 'package:school_hub/services/http_service.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import '../config.dart';

class HomeworkService {
  final String baseUrl;
  final String token;

  HomeworkService({required this.baseUrl, required this.token});

  static Future<HomeworkService> create() async {
    final prefs = await SharedPreferences.getInstance();
    final baseUrl = resolveBaseUrlFrom(prefs);
    final token = prefs.getString('auth_token') ?? '';
    return HomeworkService(baseUrl: baseUrl, token: token);
  }

  Map<String, String> _getHeaders({int? selectedStudentId}) {
    return {
      'Content-Type': 'application/json',
      'Authorization': 'Bearer $token',
      if (selectedStudentId != null) 'X-Student-Id': selectedStudentId.toString(),
    };
  }

  Future<List<dynamic>> fetchHomeworkList({
    required String userRole,
    int? selectedStudentId,
    int? classId,
  }) async {
    final roleUpper = userRole.toUpperCase();
    final isTeacher = roleUpper == 'TEACHER' || roleUpper == 'SCHOOL_ADMIN' || roleUpper == 'PRINCIPAL';

    final endpoint = isTeacher ? '/api/teacher/homework' : '/api/student/homework';
    final queryParams = <String, String>{};
    if (!isTeacher && selectedStudentId != null) {
      queryParams['student_id'] = selectedStudentId.toString();
    } else if (isTeacher && classId != null && classId > 0) {
      queryParams['class_id'] = classId.toString();
    }

    final uri = Uri.parse('$baseUrl$endpoint').replace(
      queryParameters: queryParams.isNotEmpty ? queryParams : null,
    );

    final response = await http.get(uri, headers: _getHeaders(selectedStudentId: selectedStudentId));

    if (response.statusCode == 200) {
      final decoded = json.decode(response.body);
      if (decoded['status'] == 'success' && decoded['data'] is List) {
        return decoded['data'];
      }
      return [];
    } else {
      throw Exception('Failed to fetch homework list');
    }
  }

  Future<List<dynamic>> fetchTeacherClasses() async {
    final uri = Uri.parse('$baseUrl/api/teacher/classes');
    final response = await http.get(uri, headers: _getHeaders());
    if (response.statusCode == 200) {
      final decoded = json.decode(response.body);
      final list = decoded['data'] ?? decoded['classes'] ?? [];
      if (list is List) {
        final Set<int> seenIds = {};
        final List<dynamic> unique = [];
        for (final c in list) {
          final int? id = c['id'] is int ? c['id'] : int.tryParse(c['id']?.toString() ?? '');
          if (id != null && !seenIds.contains(id)) {
            seenIds.add(id);
            unique.add(c);
          }
        }
        return unique;
      }
    }
    return [];
  }

  Future<List<dynamic>> fetchSubjects({int? classId}) async {
    final queryParams = <String, String>{};
    if (classId != null) queryParams['class_id'] = classId.toString();
    final uri = Uri.parse('$baseUrl/api/school/subjects').replace(
      queryParameters: queryParams.isNotEmpty ? queryParams : null,
    );
    final response = await http.get(uri, headers: _getHeaders());
    if (response.statusCode == 200) {
      final decoded = json.decode(response.body);
      final list = decoded['data'] ?? decoded['subjects'] ?? [];
      if (list is List) {
        return list;
      }
    }
    return [];
  }

  Future<Map<String, dynamic>> uploadAttachment(File file) async {
    final fileName = file.path.split(Platform.pathSeparator).last;
    final ext = fileName.contains('.') ? fileName.split('.').last.toLowerCase() : '';
    final allowedExts = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'm4a', 'mp3', 'aac', 'wav'];

    if (!allowedExts.contains(ext)) {
      throw Exception('Unsupported file format.');
    }

    final fileSize = await file.length();
    if (fileSize > 25 * 1024 * 1024) {
      throw Exception('File size exceeds the allowed limit.');
    }

    final uri = Uri.parse('$baseUrl/api/homework/upload-attachment');
    final request = http.MultipartRequest('POST', uri);
    request.headers['Authorization'] = 'Bearer $token';

    final multipartFile = await http.MultipartFile.fromPath(
      'file',
      file.path,
      filename: fileName,
    );
    request.files.add(multipartFile);

    final response = await http.sendMultipart(request);

    if (response.statusCode == 200 || response.statusCode == 201) {
      final decoded = json.decode(response.body);
      if (decoded['status'] == 'success' && decoded['data'] != null) {
        return decoded['data'];
      }
      throw Exception(decoded['message'] ?? 'Unable to upload attachment. Please try again.');
    } else {
      try {
        final decoded = json.decode(response.body);
        throw Exception(decoded['message'] ?? 'Unable to upload attachment. Please try again.');
      } catch (_) {
        throw Exception('Unable to upload attachment. Please try again.');
      }
    }
  }

  Future<Map<String, dynamic>> createHomework({
    String? title,
    int? subjectId,
    String? description,
    int? classId,
    required List<Map<String, dynamic>> attachments,
  }) async {
    final uri = Uri.parse('$baseUrl/api/teacher/homework');

    final body = json.encode({
      'title': title,
      if (subjectId != null) 'subject_id': subjectId,
      'description': description,
      'class_id': classId,
      'attachments': attachments,
    });

    final response = await http.post(uri, headers: _getHeaders(), body: body);
    final decoded = json.decode(response.body);

    if (response.statusCode == 200 || response.statusCode == 201) {
      if (decoded['status'] == 'success') {
        return decoded['data'] ?? {};
      }
      throw Exception(decoded['message'] ?? 'Unable to create homework');
    } else {
      final msg = decoded['message'] ?? 'Failed to create homework';
      if (decoded['data'] is Map && decoded['data']['description'] != null) {
        throw Exception(decoded['data']['description']);
      }
      throw Exception(msg);
    }
  }

  Future<Map<String, dynamic>> updateHomework(
    int id, {
    String? title,
    int? subjectId,
    String? description,
    int? classId,
    required List<Map<String, dynamic>> attachments,
  }) async {
    final uri = Uri.parse('$baseUrl/api/teacher/homework/$id');

    final body = json.encode({
      'title': title,
      if (subjectId != null) 'subject_id': subjectId,
      'description': description,
      'class_id': classId,
      'attachments': attachments,
    });

    final response = await http.put(uri, headers: _getHeaders(), body: body);
    final decoded = json.decode(response.body);

    if (response.statusCode == 200) {
      if (decoded['status'] == 'success') {
        return decoded['data'] ?? {};
      }
      throw Exception(decoded['message'] ?? 'Unable to update homework');
    } else {
      final msg = decoded['message'] ?? 'Failed to update homework';
      if (decoded['data'] is Map && decoded['data']['description'] != null) {
        throw Exception(decoded['data']['description']);
      }
      throw Exception(msg);
    }
  }

  Future<void> deleteHomework(int id) async {
    final uri = Uri.parse('$baseUrl/api/teacher/homework/$id');
    final response = await http.delete(uri, headers: _getHeaders());

    if (response.statusCode != 200) {
      final decoded = json.decode(response.body);
      throw Exception(decoded['message'] ?? 'Unable to delete homework');
    }
  }
}
