import 'dart:typed_data';
import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;

class AttendanceRegisterPdfBuilder {
  static const int maxStudentsPerPage = 30;

  static const PdfColor _navyHeader = PdfColor(0x18 / 255, 0x31 / 255, 0x53 / 255); // #183153
  static const PdfColor _borderGrey = PdfColor(0xB8 / 255, 0xC4 / 255, 0xD1 / 255); // #B8C4D1
  static const PdfColor _studentText = PdfColor(0x24 / 255, 0x3B / 255, 0x53 / 255); // #243B53

  static const PdfColor _presentBg = PdfColor(0xDD / 255, 0xF3 / 255, 0xE4 / 255); // #DDF3E4
  static const PdfColor _absentBg = PdfColor(0xFC / 255, 0xE2 / 255, 0xE2 / 255); // #FCE2E2
  static const PdfColor _leaveBg = PdfColor(0xFF / 255, 0xF0 / 255, 0xCC / 255); // #FFF0CC
  static const PdfColor _sundayBg = PdfColor(0xF1 / 255, 0xF5 / 255, 0xF9 / 255); // Subtle grey

  static const PdfColor _presentText = PdfColor(0x16 / 255, 0x80 / 255, 0x3C / 255); // #16803C
  static const PdfColor _absentText = PdfColor(0xC6 / 255, 0x28 / 255, 0x28 / 255); // #C62828
  static const PdfColor _leaveText = PdfColor(0xB7 / 255, 0x79 / 255, 0x1F / 255); // #B7791F
  static const PdfColor _offText = PdfColor(0x7B / 255, 0x87 / 255, 0x94 / 255); // #7B8794

  static const List<String> _monthNames = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
  ];

  static String _formatYmd(DateTime d) {
    final y = d.year.toString().padLeft(4, '0');
    final m = d.month.toString().padLeft(2, '0');
    final day = d.day.toString().padLeft(2, '0');
    return '$y-$m-$day';
  }

  static String _normalizeStatusCode(dynamic rawStatus) {
    final upper = (rawStatus ?? '').toString().trim().toUpperCase();
    if (upper == 'PRESENT' || upper == 'P' || upper == 'LATE') return 'P';
    if (upper == 'ABSENT' || upper == 'A') return 'A';
    if (upper == 'LEAVE' || upper == 'L') return 'L';
    return '';
  }

  static String _sanitizePdfText(String value) {
    return value
        .replaceAll(RegExp(r'[\u2010\u2011\u2012\u2013\u2014\u2015\u2212]'), '-')
        .replaceAll('\u00A0', ' ')
        .trim();
  }

  static String _extractRollNo(Map<String, dynamic> student) {
    final raw = _sanitizePdfText((student['roll_no'] ?? student['roll_number'] ?? '').toString());
    return raw.isEmpty ? '-' : raw;
  }

  static String _extractStudentName(Map<String, dynamic> student) {
    final explicit = _sanitizePdfText((student['name'] ?? student['student_name'] ?? '').toString());
    if (explicit.isNotEmpty) return explicit;
    final parts = [
      _sanitizePdfText((student['first_name'] ?? '').toString()),
      _sanitizePdfText((student['middle_name'] ?? '').toString()),
      _sanitizePdfText((student['last_name'] ?? '').toString()),
    ].where((p) => p.isNotEmpty && p != '.').toList();
    return parts.isEmpty ? 'Student' : parts.join(' ');
  }

  static Set<String> _extractHolidayDates(List<dynamic> holidays) {
    final set = <String>{};
    for (final h in holidays) {
      if (h is! Map) continue;
      final raw = (h['date'] ?? h['holiday_date'] ?? h['start_date'] ?? h['date_from'] ?? '')
          .toString()
          .trim();
      if (raw.isEmpty) continue;
      final clean = raw.split(' ')[0].split('T')[0];
      if (clean.length == 10) set.add(clean);
    }
    return set;
  }

  static Map<int, Map<String, String>> _buildAttendanceLookup(List<dynamic> records) {
    final Map<int, Map<String, String>> lookup = {};
    for (final rec in records) {
      if (rec is! Map) continue;
      final studentId = int.tryParse(rec['student_id']?.toString() ?? '') ?? 0;
      if (studentId <= 0) continue;
      final rawDate = (rec['date'] ?? '').toString().trim();
      if (rawDate.isEmpty) continue;
      final ymd = rawDate.split(' ')[0].split('T')[0];
      final code = _normalizeStatusCode(rec['status']);
      if (code.isEmpty) continue;
      final studentMap = lookup.putIfAbsent(studentId, () => <String, String>{});
      // Query is ordered DESC by date/id; keep the latest row if duplicates exist.
      studentMap.putIfAbsent(ymd, () => code);
    }
    return lookup;
  }

  /// Generates an A3 Landscape 12-month (April-March) Attendance Register PDF.
  static Future<Uint8List> build({
    required String schoolName,
    required String academicSessionLabel,
    required int sessionStartYear,
    required String className,
    required String sectionName,
    required List<dynamic> students,
    required List<dynamic> attendanceRecords,
    required List<dynamic> holidays,
  }) async {
    final cleanSchoolName = _sanitizePdfText(schoolName);
    final displaySchoolName = cleanSchoolName.isNotEmpty ? cleanSchoolName.toUpperCase() : 'SCHOOL';
    final cleanSessionLabel = _sanitizePdfText(academicSessionLabel);
    final cleanClassName = _sanitizePdfText(className);
    final cleanSectionName = _sanitizePdfText(sectionName);

    final pdf = pw.Document(
      title: 'Monthly Attendance Register - $cleanClassName ($cleanSessionLabel)',
      author: displaySchoolName,
    );

    final holidayDates = _extractHolidayDates(holidays);
    final attendanceByStudent = _buildAttendanceLookup(attendanceRecords);

    final List<Map<String, dynamic>> studentRows = students
        .whereType<Map>()
        .map((e) => Map<String, dynamic>.from(e))
        .toList();

    // Precompute all (monthDate, studentSlice, startSerialNo, isContinued) pages
    final List<_RegisterPageSpec> pageSpecs = [];
    for (int mOffset = 0; mOffset < 12; mOffset++) {
      final monthDate = DateTime(sessionStartYear, 4 + mOffset, 1);
      if (studentRows.isEmpty) {
        pageSpecs.add(
          _RegisterPageSpec(
            monthDate: monthDate,
            studentsSlice: const [],
            startSerialNo: 1,
            isContinued: false,
          ),
        );
      } else {
        for (int start = 0; start < studentRows.length; start += maxStudentsPerPage) {
          final end = (start + maxStudentsPerPage < studentRows.length)
              ? start + maxStudentsPerPage
              : studentRows.length;
          pageSpecs.add(
            _RegisterPageSpec(
              monthDate: monthDate,
              studentsSlice: studentRows.sublist(start, end),
              startSerialNo: start + 1,
              isContinued: start > 0,
            ),
          );
        }
      }
    }

    final int totalPages = pageSpecs.length;
    for (int pageIdx = 0; pageIdx < totalPages; pageIdx++) {
      final spec = pageSpecs[pageIdx];
      pdf.addPage(
        pw.Page(
          pageFormat: PdfPageFormat.a3.landscape,
          margin: const pw.EdgeInsets.symmetric(horizontal: 18, vertical: 14),
          build: (_) => _buildRegisterPage(
            spec: spec,
            pageNumber: pageIdx + 1,
            totalPages: totalPages,
            schoolName: displaySchoolName,
            academicSessionLabel: cleanSessionLabel,
            className: cleanClassName,
            sectionName: cleanSectionName,
            attendanceByStudent: attendanceByStudent,
            holidayDates: holidayDates,
          ),
        ),
      );
    }

    return pdf.save();
  }

  static pw.Widget _buildRegisterPage({
    required _RegisterPageSpec spec,
    required int pageNumber,
    required int totalPages,
    required String schoolName,
    required String academicSessionLabel,
    required String className,
    required String sectionName,
    required Map<int, Map<String, String>> attendanceByStudent,
    required Set<String> holidayDates,
  }) {
    final monthName = _monthNames[spec.monthDate.month - 1];
    final monthHeader = spec.isContinued
        ? '$monthName ${spec.monthDate.year} (CONTINUED)'
        : '$monthName ${spec.monthDate.year}';
    final daysInMonth = DateTime(spec.monthDate.year, spec.monthDate.month + 1, 0).day;

    return pw.Column(
      crossAxisAlignment: pw.CrossAxisAlignment.stretch,
      children: [
        _buildPageHeader(
          schoolName: schoolName,
          academicSessionLabel: academicSessionLabel,
          className: className,
          sectionName: sectionName,
          monthLabel: monthHeader,
        ),
        pw.SizedBox(height: 8),
        pw.Expanded(
          child: pw.Align(
            alignment: pw.Alignment.topCenter,
            child: _buildMonthTable(
              spec: spec,
              daysInMonth: daysInMonth,
              attendanceByStudent: attendanceByStudent,
              holidayDates: holidayDates,
            ),
          ),
        ),
        pw.SizedBox(height: 6),
        _buildPageFooter(pageNumber: pageNumber, totalPages: totalPages),
      ],
    );
  }

  static pw.Widget _buildPageHeader({
    required String schoolName,
    required String academicSessionLabel,
    required String className,
    required String sectionName,
    required String monthLabel,
  }) {
    final cleanSection = _sanitizePdfText(sectionName);
    final hasSection = cleanSection.isNotEmpty &&
        cleanSection != '-' &&
        cleanSection.toLowerCase() != 'null';
    final metaStyle = pw.TextStyle(
      fontSize: 9.5,
      fontWeight: pw.FontWeight.bold,
      color: _studentText,
    );

    return pw.Container(
      padding: const pw.EdgeInsets.symmetric(vertical: 6, horizontal: 12),
      decoration: pw.BoxDecoration(
        border: pw.Border(
          bottom: pw.BorderSide(color: _navyHeader, width: 1.5),
        ),
      ),
      child: pw.Column(
        crossAxisAlignment: pw.CrossAxisAlignment.center,
        children: [
          pw.Text(
            schoolName,
            style: pw.TextStyle(
              fontSize: 15,
              fontWeight: pw.FontWeight.bold,
              color: _navyHeader,
              letterSpacing: 1.4,
            ),
          ),
          pw.SizedBox(height: 2),
          pw.Text(
            'MONTHLY ATTENDANCE REGISTER',
            style: pw.TextStyle(
              fontSize: 11,
              fontWeight: pw.FontWeight.bold,
              color: _studentText,
              letterSpacing: 0.8,
            ),
          ),
          pw.SizedBox(height: 5),
          pw.Wrap(
            alignment: pw.WrapAlignment.center,
            spacing: 22,
            runSpacing: 2,
            children: [
              pw.Text('Academic Session: $academicSessionLabel', style: metaStyle),
              pw.Text('Class: $className', style: metaStyle),
              if (hasSection) pw.Text('Section: $cleanSection', style: metaStyle),
              pw.Text('Month: $monthLabel', style: metaStyle),
            ],
          ),
        ],
      ),
    );
  }

  static pw.Widget _buildMonthTable({
    required _RegisterPageSpec spec,
    required int daysInMonth,
    required Map<int, Map<String, String>> attendanceByStudent,
    required Set<String> holidayDates,
  }) {
    final Map<int, pw.TableColumnWidth> columnWidths = {
      0: const pw.FixedColumnWidth(28), // S.No.
      1: const pw.FixedColumnWidth(38), // Roll No.
      2: const pw.FlexColumnWidth(1), // Student Name
    };
    for (int d = 1; d <= daysInMonth; d++) {
      columnWidths[2 + d] = const pw.FixedColumnWidth(26);
    }
    columnWidths[3 + daysInMonth] = const pw.FixedColumnWidth(32); // P
    columnWidths[4 + daysInMonth] = const pw.FixedColumnWidth(32); // A
    columnWidths[5 + daysInMonth] = const pw.FixedColumnWidth(32); // L

    final List<pw.TableRow> rows = [];

    // Header Row
    final headerCells = <pw.Widget>[
      _headerCell('S.No.'),
      _headerCell('Roll No.'),
      _headerCell('Student Name', align: pw.Alignment.centerLeft, horizontalPadding: 6),
    ];
    for (int d = 1; d <= daysInMonth; d++) {
      headerCells.add(_headerCell('$d'));
    }
    headerCells.add(_summaryHeaderCell('P', _presentBg, _presentText));
    headerCells.add(_summaryHeaderCell('A', _absentBg, _absentText));
    headerCells.add(_summaryHeaderCell('L', _leaveBg, _leaveText));

    rows.add(
      pw.TableRow(
        repeat: true,
        children: headerCells,
      ),
    );

    if (spec.studentsSlice.isEmpty) {
      final emptyCells = <pw.Widget>[
        _dataCell('-', _studentText, PdfColors.white),
        _dataCell('-', _studentText, PdfColors.white),
        _dataCell(
          'No active students found in this class.',
          _offText,
          PdfColors.white,
          align: pw.Alignment.centerLeft,
          horizontalPadding: 6,
        ),
      ];
      for (int d = 1; d <= daysInMonth; d++) {
        final date = DateTime(spec.monthDate.year, spec.monthDate.month, d);
        final ymd = _formatYmd(date);
        final isOff = date.weekday == DateTime.sunday || holidayDates.contains(ymd);
        emptyCells.add(
          _dataCell(
            isOff ? '-' : '',
            _offText,
            isOff ? _sundayBg : PdfColors.white,
          ),
        );
      }
      emptyCells.add(_dataCell('0', _presentText, _presentBg, bold: true));
      emptyCells.add(_dataCell('0', _absentText, _absentBg, bold: true));
      emptyCells.add(_dataCell('0', _leaveText, _leaveBg, bold: true));
      rows.add(pw.TableRow(children: emptyCells));
    } else {
      for (int i = 0; i < spec.studentsSlice.length; i++) {
        final student = spec.studentsSlice[i];
        final serialNo = spec.startSerialNo + i;
        final studentId = int.tryParse(student['id']?.toString() ?? '') ?? 0;
        final rollNo = _extractRollNo(student);
        final studentName = _extractStudentName(student);
        final studentMap = attendanceByStudent[studentId] ?? const <String, String>{};

        int presentTotal = 0;
        int absentTotal = 0;
        int leaveTotal = 0;

        final rowCells = <pw.Widget>[
          _dataCell('$serialNo', _studentText, PdfColors.white),
          _dataCell(rollNo, _studentText, PdfColors.white),
          _dataCell(
            studentName,
            _studentText,
            PdfColors.white,
            align: pw.Alignment.centerLeft,
            horizontalPadding: 6,
          ),
        ];

        for (int d = 1; d <= daysInMonth; d++) {
          final date = DateTime(spec.monthDate.year, spec.monthDate.month, d);
          final ymd = _formatYmd(date);
          final recorded = studentMap[ymd] ?? '';

          if (recorded == 'P') {
            presentTotal++;
            rowCells.add(_dataCell('P', _presentText, PdfColors.white, bold: true));
          } else if (recorded == 'A') {
            absentTotal++;
            rowCells.add(_dataCell('A', _absentText, PdfColors.white, bold: true));
          } else if (recorded == 'L') {
            leaveTotal++;
            rowCells.add(_dataCell('L', _leaveText, PdfColors.white, bold: true));
          } else {
            final isOff = date.weekday == DateTime.sunday || holidayDates.contains(ymd);
            if (isOff) {
              rowCells.add(_dataCell('-', _offText, _sundayBg));
            } else {
              rowCells.add(_dataCell('', _studentText, PdfColors.white));
            }
          }
        }

        rowCells.add(_dataCell('$presentTotal', _presentText, _presentBg, bold: true));
        rowCells.add(_dataCell('$absentTotal', _absentText, _absentBg, bold: true));
        rowCells.add(_dataCell('$leaveTotal', _leaveText, _leaveBg, bold: true));

        rows.add(pw.TableRow(children: rowCells));
      }
    }

    return pw.Table(
      border: pw.TableBorder.all(color: _borderGrey, width: 0.6),
      columnWidths: columnWidths,
      defaultVerticalAlignment: pw.TableCellVerticalAlignment.middle,
      children: rows,
    );
  }

  static pw.Widget _headerCell(
    String text, {
    pw.Alignment align = pw.Alignment.center,
    double horizontalPadding = 2,
  }) {
    return pw.Container(
      height: 24,
      color: _navyHeader,
      alignment: align,
      padding: pw.EdgeInsets.symmetric(horizontal: horizontalPadding, vertical: 3),
      child: pw.Text(
        text,
        maxLines: 1,
        style: pw.TextStyle(
          color: PdfColors.white,
          fontSize: 8.5,
          fontWeight: pw.FontWeight.bold,
        ),
      ),
    );
  }

  static pw.Widget _summaryHeaderCell(String text, PdfColor bg, PdfColor textColor) {
    return pw.Container(
      height: 24,
      color: bg,
      alignment: pw.Alignment.center,
      padding: const pw.EdgeInsets.symmetric(horizontal: 2, vertical: 3),
      child: pw.Text(
        text,
        maxLines: 1,
        style: pw.TextStyle(
          color: textColor,
          fontSize: 9,
          fontWeight: pw.FontWeight.bold,
        ),
      ),
    );
  }

  static pw.Widget _dataCell(
    String text,
    PdfColor textColor,
    PdfColor bgColor, {
    pw.Alignment align = pw.Alignment.center,
    double horizontalPadding = 2,
    bool bold = false,
  }) {
    return pw.Container(
      height: 20,
      color: bgColor,
      alignment: align,
      padding: pw.EdgeInsets.symmetric(horizontal: horizontalPadding, vertical: 2),
      child: pw.Text(
        text,
        maxLines: 1,
        overflow: pw.TextOverflow.clip,
        style: pw.TextStyle(
          color: textColor,
          fontSize: 8.2,
          fontWeight: bold ? pw.FontWeight.bold : pw.FontWeight.normal,
        ),
      ),
    );
  }

  static pw.Widget _buildPageFooter({
    required int pageNumber,
    required int totalPages,
  }) {
    final legendLabelStyle = pw.TextStyle(
      fontSize: 8.5,
      fontWeight: pw.FontWeight.bold,
      color: _navyHeader,
    );

    return pw.Row(
      mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
      children: [
        pw.Row(
          children: [
            pw.Text('Legend:  ', style: legendLabelStyle),
            pw.Text('P = Present', style: pw.TextStyle(fontSize: 8.5, fontWeight: pw.FontWeight.bold, color: _presentText)),
            pw.SizedBox(width: 14),
            pw.Text('A = Absent', style: pw.TextStyle(fontSize: 8.5, fontWeight: pw.FontWeight.bold, color: _absentText)),
            pw.SizedBox(width: 14),
            pw.Text('L = Leave', style: pw.TextStyle(fontSize: 8.5, fontWeight: pw.FontWeight.bold, color: _leaveText)),
            pw.SizedBox(width: 14),
            pw.Text('- = Sunday / Weekly Off', style: pw.TextStyle(fontSize: 8.5, fontWeight: pw.FontWeight.bold, color: _offText)),
          ],
        ),
        pw.Text(
          'Page $pageNumber of $totalPages',
          style: pw.TextStyle(fontSize: 8, color: _offText),
        ),
      ],
    );
  }
}

class _RegisterPageSpec {
  final DateTime monthDate;
  final List<Map<String, dynamic>> studentsSlice;
  final int startSerialNo;
  final bool isContinued;

  const _RegisterPageSpec({
    required this.monthDate,
    required this.studentsSlice,
    required this.startSerialNo,
    required this.isContinued,
  });
}
