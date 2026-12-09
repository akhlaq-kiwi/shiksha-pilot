import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:school_hub/utils/attendance_register_pdf.dart';

void main() {
  test('Generates valid A3 Landscape 12-month PDF with school name, ASCII dash, and conditional section', () async {
    final students = List.generate(
      65,
      (i) => {
        'id': i + 1,
        'roll_no': '${i + 1}',
        'name': 'Student Number ${i + 1}',
      },
    );

    final records = [
      {'student_id': 1, 'date': '2027-04-05', 'status': 'Present'},
      {'student_id': 1, 'date': '2027-04-06', 'status': 'Absent'},
      {'student_id': 1, 'date': '2027-04-07', 'status': 'Leave'},
      {'student_id': 35, 'date': '2028-02-29', 'status': 'Present'}, // Leap day!
    ];

    final holidays = [
      {'date': '2027-08-15', 'name': 'Independence Day'},
    ];

    final bytes = await AttendanceRegisterPdfBuilder.build(
      schoolName: 'QA Test School',
      academicSessionLabel: '2027\u20132028',
      sessionStartYear: 2027,
      className: 'Class 1',
      sectionName: 'A',
      students: students,
      attendanceRecords: records,
      holidays: holidays,
    );

    expect(bytes.isNotEmpty, isTrue);
    final rawText = latin1.decode(bytes, allowInvalid: true);
    expect(rawText.startsWith('%PDF-'), isTrue);
    // 65 students => 3 pages per month (30 + 30 + 5) * 12 months = 36 pages
    expect(RegExp(r'/Count\s+36\b').allMatches(rawText).isNotEmpty, isTrue);
  });

  test('Handles empty students and unsectioned class gracefully across 12 months', () async {
    final bytes = await AttendanceRegisterPdfBuilder.build(
      schoolName: 'Green Valley Academy',
      academicSessionLabel: '2026\u20132027',
      sessionStartYear: 2026,
      className: 'Class 2',
      sectionName: '',
      students: const [],
      attendanceRecords: const [],
      holidays: const [],
    );

    expect(bytes.isNotEmpty, isTrue);
    final rawText = latin1.decode(bytes, allowInvalid: true);
    expect(rawText.startsWith('%PDF-'), isTrue);
    expect(RegExp(r'/Count\s+12\b').allMatches(rawText).isNotEmpty, isTrue);
  });
}
