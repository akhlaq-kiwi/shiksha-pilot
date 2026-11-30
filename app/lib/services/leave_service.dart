import 'dart:convert';
import 'dart:io';
import 'package:school_hub/services/http_service.dart' as http;
import 'package:path/path.dart' as path;
import '../models/leave_request.dart';

class LeaveService {
  final String baseUrl;
  final String token;

  LeaveService({required this.baseUrl, required this.token});

  Map<String, String> get _headers => {
        'Content-Type': 'application/json',
        'Authorization': 'Bearer $token',
      };

  Future<List<LeaveRequest>> getLeaveRequests({
    String? viewType,
    int? studentId,
    String? status,
    String? applicantRole,
    int? classId,
  }) async {
    final queryParams = <String, String>{};
    if (viewType != null) queryParams['view_type'] = viewType;
    if (studentId != null) queryParams['student_id'] = studentId.toString();
    if (status != null && status != 'ALL') queryParams['status'] = status;
    if (applicantRole != null && applicantRole != 'ALL') queryParams['applicant_role'] = applicantRole;
    if (classId != null) queryParams['class_id'] = classId.toString();

    final uri = Uri.parse('$baseUrl/api/school/leave-requests').replace(queryParameters: queryParams);
    final response = await http.get(uri, headers: _headers);

    if (response.statusCode == 200) {
      final List<dynamic> data = json.decode(response.body)['data'] ?? [];
      return data.map((json) => LeaveRequest.fromJson(json)).toList();
    } else {
      _handleErrorResponse(response, 'Failed to load leave history.');
      throw Exception('Failed to load leave history.');
    }
  }

  Future<void> updateLeaveRequestStatus(
    int id, {
    required String status,
    String? rejectReason,
  }) async {
    final body = {
      'status': status,
      if (rejectReason != null && rejectReason.trim().isNotEmpty) 'reject_reason': rejectReason.trim(),
    };
    final uri = Uri.parse('$baseUrl/api/school/leave-requests/$id/status');
    final response = await http.put(uri, headers: _headers, body: json.encode(body));

    if (response.statusCode != 200) {
      _handleErrorResponse(response, 'Failed to update leave request status.');
      throw Exception('Failed to update leave request status.');
    }
  }

  Future<void> createHoliday({
    required String name,
    required String startDate,
    String? endDate,
  }) async {
    final body = {
      'name': name.trim(),
      'start_date': startDate,
      'end_date': (endDate != null && endDate.trim().isNotEmpty) ? endDate.trim() : startDate,
      'date': startDate,
    };
    final uri = Uri.parse('$baseUrl/api/school/holidays');
    final response = await http.post(uri, headers: _headers, body: json.encode(body));

    if (response.statusCode != 200 && response.statusCode != 201) {
      _handleErrorResponse(response, 'Failed to create holiday.');
      throw Exception('Failed to create holiday.');
    }
  }

  Future<void> updateHoliday({
    required int id,
    required String name,
    required String date,
  }) async {
    final uri = Uri.parse('$baseUrl/api/school/holidays/$id');
    final response = await http.put(
      uri,
      headers: _headers,
      body: json.encode({
        'name': name,
        'date': date,
      }),
    );

    if (response.statusCode != 200) {
      _handleErrorResponse(response, 'Failed to update holiday.');
      throw Exception('Failed to update holiday.');
    }
  }

  Future<void> deleteHoliday(int id) async {
    final uri = Uri.parse('$baseUrl/api/school/holidays/$id');
    final response = await http.delete(uri, headers: _headers);

    if (response.statusCode != 200) {
      _handleErrorResponse(response, 'Failed to delete holiday.');
      throw Exception('Failed to delete holiday.');
    }
  }

  Future<LeaveRequest> applyLeaveRequest({
    required String leaveType,
    required String fromDate,
    required String toDate,
    required String reason,
    int? studentId,
    File? attachment,
    String? attachmentPath,
  }) async {
    String? finalAttachmentPath = attachmentPath;

    if (finalAttachmentPath == null && attachment != null) {
      finalAttachmentPath = await uploadAttachment(attachment);
    }

    final body = {
      'leave_type': leaveType,
      'from_date': fromDate,
      'to_date': toDate,
      'reason': reason,
      if (studentId != null) 'student_id': studentId,
      if (finalAttachmentPath != null) 'attachment_path': finalAttachmentPath,
    };

    final uri = Uri.parse('$baseUrl/api/school/leave-requests');
    final response = await http.post(uri, headers: _headers, body: json.encode(body));

    if (response.statusCode == 200 || response.statusCode == 201) {
      return LeaveRequest.fromJson(json.decode(response.body)['data']);
    } else {
      _handleErrorResponse(response, 'Failed to submit leave request.');
      throw Exception('Failed to submit leave request.');
    }
  }

  Future<void> cancelLeaveRequest(int id) async {
    final uri = Uri.parse('$baseUrl/api/school/leave-requests/$id/cancel');
    final response = await http.put(uri, headers: _headers);

    if (response.statusCode != 200) {
      _handleErrorResponse(response, 'Failed to cancel leave request.');
    }
  }

  Future<String> uploadAttachment(File file) async {
    final uri = Uri.parse('$baseUrl/api/school/leave-requests/upload');
    final request = http.MultipartRequest('POST', uri);
    
    request.headers.addAll({
      'Authorization': 'Bearer $token',
    });

    final stream = http.ByteStream(file.openRead());
    final length = await file.length();
    
    final multipartFile = http.MultipartFile(
      'file',
      stream,
      length,
      filename: path.basename(file.path),
    );

    request.files.add(multipartFile);

    final response = await http.sendMultipart(request);

    if (response.statusCode == 200) {
      final resData = json.decode(response.body)['data'];
      return resData['url'];
    } else {
      _handleErrorResponse(response, 'Attachment upload failed.');
      throw Exception('Attachment upload failed.');
    }
  }

  Future<List<dynamic>> getChildren() async {
    final uri = Uri.parse('$baseUrl/api/parent/children');
    final response = await http.get(uri, headers: _headers);

    if (response.statusCode == 200) {
      return json.decode(response.body)['data'] ?? [];
    } else {
      _handleErrorResponse(response, 'Failed to load children.');
      throw Exception('Failed to load children.');
    }
  }

  Future<List<dynamic>> getHolidays() async {
    final uri = Uri.parse('$baseUrl/api/school/holidays');
    final response = await http.get(uri, headers: _headers);

    if (response.statusCode == 200) {
      return json.decode(response.body)['data'] ?? [];
    } else {
      _handleErrorResponse(response, 'Failed to load holidays.');
      throw Exception('Failed to load holidays.');
    }
  }

  Future<Map<String, dynamic>> getDisabledDates({int? studentId}) async {
    final queryParams = <String, String>{};
    if (studentId != null) queryParams['student_id'] = studentId.toString();

    final uri = Uri.parse('$baseUrl/api/school/leave-requests/disabled-dates').replace(queryParameters: queryParams);
    final response = await http.get(uri, headers: _headers);

    if (response.statusCode == 200) {
      final decoded = json.decode(response.body);
      return (decoded['data'] is Map<String, dynamic>) ? decoded['data'] : <String, dynamic>{};
    } else {
      return <String, dynamic>{};
    }
  }

  void _handleErrorResponse(http.Response response, String defaultMsg) {
    try {
      final decoded = json.decode(response.body);
      final msg = decoded['message'] ?? defaultMsg;
      final errors = decoded['errors'];
      if (errors is Map && errors.isNotEmpty) {
        final details = errors.values.join(', ');
        throw Exception('$msg: $details');
      }
      throw Exception(msg);
    } catch (e) {
      if (e is Exception) rethrow;
      throw Exception(defaultMsg);
    }
  }
}
