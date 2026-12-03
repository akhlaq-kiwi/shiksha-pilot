import 'dart:async';
import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:school_hub/services/http_service.dart' as http;
import 'package:school_hub/services/school_examination_service.dart';

class ReportCardThemeConfig {
  final String key;
  final String displayName;
  final String subtitle;
  final String tag;
  final int templateId;
  final Color primary;
  final Color secondary;
  final Color accent;
  final Color swatchBg;
  final Color swatchBorder;
  final Color swatchLabel;
  final Color chipTextColor;
  final Color cardBg;
  final Color outerBorder;
  final Color headerBorder;
  final Color logoBorder;
  final Color logoBg;
  final Color logoText;
  final Color schoolNameText;
  final Color schoolAddressText;
  final Color bannerBg;
  final Color bannerBorder;
  final Color bannerText;
  final Color studentTableBorder;
  final Color studentCellBorder;
  final Color studentLabelBg;
  final Color studentLabelText;
  final Color studentValueText;
  final Color marksTableBorder;
  final Color marksHeaderBg1;
  final Color marksHeaderBg2;
  final Color marksHeaderText1;
  final Color marksHeaderText2;
  final Color marksHeaderDivider;
  final Color marksCellBorder;
  final Color marksCellText;
  final Color marksRowEvenBg;
  final Color marksRowOddBg;
  final Color marksGradeAccentText;
  final Color marksTotalRowBg;
  final Color marksTotalRowBorder;
  final Color statBg;
  final Color statAltBg;
  final Color statBorder;
  final Color statAltBorder;
  final Color statLabelText;
  final Color statValueText;
  final Color statGradeValueText;
  final Color remarksBoxBg;
  final Color remarksBoxBorder;
  final Color remarksBoxLeft;
  final Color remarksLabel;
  final Color remarksText;
  final Color signatureBorder;
  final Color signatureText;

  const ReportCardThemeConfig({
    required this.key,
    required this.displayName,
    required this.subtitle,
    required this.tag,
    required this.templateId,
    required this.primary,
    required this.secondary,
    required this.accent,
    required this.swatchBg,
    required this.swatchBorder,
    required this.swatchLabel,
    required this.chipTextColor,
    required this.cardBg,
    required this.outerBorder,
    required this.headerBorder,
    required this.logoBorder,
    required this.logoBg,
    required this.logoText,
    required this.schoolNameText,
    required this.schoolAddressText,
    required this.bannerBg,
    required this.bannerBorder,
    required this.bannerText,
    required this.studentTableBorder,
    required this.studentCellBorder,
    required this.studentLabelBg,
    required this.studentLabelText,
    required this.studentValueText,
    required this.marksTableBorder,
    required this.marksHeaderBg1,
    required this.marksHeaderBg2,
    required this.marksHeaderText1,
    required this.marksHeaderText2,
    required this.marksHeaderDivider,
    required this.marksCellBorder,
    required this.marksCellText,
    required this.marksRowEvenBg,
    required this.marksRowOddBg,
    required this.marksGradeAccentText,
    required this.marksTotalRowBg,
    required this.marksTotalRowBorder,
    required this.statBg,
    required this.statAltBg,
    required this.statBorder,
    required this.statAltBorder,
    required this.statLabelText,
    required this.statValueText,
    required this.statGradeValueText,
    required this.remarksBoxBg,
    required this.remarksBoxBorder,
    required this.remarksBoxLeft,
    required this.remarksLabel,
    required this.remarksText,
    required this.signatureBorder,
    required this.signatureText,
  });
}

const List<ReportCardThemeConfig> kReportCardThemes = [
  ReportCardThemeConfig(
    key: 'classic',
    displayName: 'Classic CBSE Slate',
    subtitle: 'Warm amber & cream CBSE format with honey amber accents, cream sheet, and crisp tabular highlights.',
    tag: 'Formal Monochrome',
    templateId: 2,
    primary: Color(0xFFCB6804),
    secondary: Color(0xFFFAF8F5),
    accent: Color(0xFFF5EFE6),
    swatchBg: Color(0xFFFAF8F5),
    swatchBorder: Color(0xFFD97706),
    swatchLabel: Color(0xFFCB6804),
    chipTextColor: Colors.white,
    cardBg: Color(0xFFFAF8F5),
    outerBorder: Color(0xFFD97706),
    headerBorder: Color(0xFFD97706),
    logoBorder: Color(0xFFD97706),
    logoBg: Color(0xFF0F172A),
    logoText: Colors.white,
    schoolNameText: Color(0xFF0F172A),
    schoolAddressText: Color(0xFF475569),
    bannerBg: Color(0xFFCB6804),
    bannerBorder: Color(0xFFB45309),
    bannerText: Colors.white,
    studentTableBorder: Color(0xFFCBD5E1),
    studentCellBorder: Color(0xFFCBD5E1),
    studentLabelBg: Color(0xFFF5EFE6),
    studentLabelText: Color(0xFF475569),
    studentValueText: Color(0xFF0F172A),
    marksTableBorder: Color(0xFFCBD5E1),
    marksHeaderBg1: Color(0xFFF5EFE6),
    marksHeaderBg2: Color(0xFFFAF8F5),
    marksHeaderText1: Color(0xFF475569),
    marksHeaderText2: Color(0xFF475569),
    marksHeaderDivider: Color(0xFFCBD5E1),
    marksCellBorder: Color(0xFFCBD5E1),
    marksCellText: Color(0xFF0F172A),
    marksRowEvenBg: Colors.white,
    marksRowOddBg: Color(0xFFFAF8F5),
    marksGradeAccentText: Color(0xFFCB6804),
    marksTotalRowBg: Color(0xFFFFFBEB),
    marksTotalRowBorder: Color(0xFFD97706),
    statBg: Colors.white,
    statAltBg: Colors.white,
    statBorder: Color(0xFFCBD5E1),
    statAltBorder: Color(0xFFCBD5E1),
    statLabelText: Color(0xFF475569),
    statValueText: Color(0xFF0F172A),
    statGradeValueText: Color(0xFFCB6804),
    remarksBoxBg: Colors.white,
    remarksBoxBorder: Color(0xFFE2E8F0),
    remarksBoxLeft: Color(0xFFCB6804),
    remarksLabel: Color(0xFF0F172A),
    remarksText: Color(0xFF475569),
    signatureBorder: Color(0xFF0F172A),
    signatureText: Color(0xFF475569),
  ),
  ReportCardThemeConfig(
    key: 'royal_blue',
    displayName: 'Soft Sky Sapphire',
    subtitle: 'Light pastel sky blue double border with gentle ice-blue tables and crystal accents.',
    tag: 'Sky & Azure Pastel',
    templateId: 2,
    primary: Color(0xFF38BDF8),
    secondary: Color(0xFF7DD3FC),
    accent: Color(0xFFBAE6FD),
    swatchBg: Color(0xFFF0F9FF),
    swatchBorder: Color(0xFFBAE6FD),
    swatchLabel: Color(0xFF0369A1),
    chipTextColor: Colors.white,
    cardBg: Colors.white,
    outerBorder: Color(0xFF38BDF8),
    headerBorder: Color(0xFF7DD3FC),
    logoBorder: Color(0xFF38BDF8),
    logoBg: Colors.white,
    logoText: Color(0xFF075985),
    schoolNameText: Color(0xFF082F49),
    schoolAddressText: Color(0xFF64748B),
    bannerBg: Color(0xFFF0F9FF),
    bannerBorder: Color(0xFFBAE6FD),
    bannerText: Color(0xFF0C4A6E),
    studentTableBorder: Color(0xFFBAE6FD),
    studentCellBorder: Color(0xFFE0F2FE),
    studentLabelBg: Color(0xFFF0F9FF),
    studentLabelText: Color(0xFF0C4A6E),
    studentValueText: Color(0xFF1E293B),
    marksTableBorder: Color(0xFF7DD3FC),
    marksHeaderBg1: Color(0xFFE0F2FE),
    marksHeaderBg2: Color(0xFFF0F9FF),
    marksHeaderText1: Color(0xFF082F49),
    marksHeaderText2: Color(0xFF0C4A6E),
    marksHeaderDivider: Color(0xFFBAE6FD),
    marksCellBorder: Color(0xFFE0F2FE),
    marksCellText: Color(0xFF1E293B),
    marksRowEvenBg: Colors.white,
    marksRowOddBg: Colors.white,
    marksGradeAccentText: Color(0xFF0369A1),
    marksTotalRowBg: Color(0xFFF0F9FF),
    marksTotalRowBorder: Color(0xFF7DD3FC),
    statBg: Color(0xFFF0F9FF),
    statAltBg: Color(0xFFEFF6FF),
    statBorder: Color(0xFFBAE6FD),
    statAltBorder: Color(0xFFBFDBFE),
    statLabelText: Color(0xFF0C4A6E),
    statValueText: Color(0xFF082F49),
    statGradeValueText: Color(0xFF082F49),
    remarksBoxBg: Color(0xFFF0F9FF),
    remarksBoxBorder: Color(0xFFBAE6FD),
    remarksBoxLeft: Color(0xFF38BDF8),
    remarksLabel: Color(0xFF082F49),
    remarksText: Color(0xFF0369A1),
    signatureBorder: Color(0xFF7DD3FC),
    signatureText: Color(0xFF0C4A6E),
  ),
  ReportCardThemeConfig(
    key: 'emerald_green',
    displayName: 'Soft Sage Mint',
    subtitle: 'Light botanical pastel mint double border with delicate sage headers and fresh highlights.',
    tag: 'Sage & Mint Pastel',
    templateId: 2,
    primary: Color(0xFF34D399),
    secondary: Color(0xFF6EE7B7),
    accent: Color(0xFFA7F3D0),
    swatchBg: Color(0xFFECFDF5),
    swatchBorder: Color(0xFFA7F3D0),
    swatchLabel: Color(0xFF047857),
    chipTextColor: Colors.white,
    cardBg: Colors.white,
    outerBorder: Color(0xFF34D399),
    headerBorder: Color(0xFF6EE7B7),
    logoBorder: Color(0xFF34D399),
    logoBg: Colors.white,
    logoText: Color(0xFF065F46),
    schoolNameText: Color(0xFF022C22),
    schoolAddressText: Color(0xFF64748B),
    bannerBg: Color(0xFFECFDF5),
    bannerBorder: Color(0xFFA7F3D0),
    bannerText: Color(0xFF064E3B),
    studentTableBorder: Color(0xFFA7F3D0),
    studentCellBorder: Color(0xFFD1FAE5),
    studentLabelBg: Color(0xFFECFDF5),
    studentLabelText: Color(0xFF064E3B),
    studentValueText: Color(0xFF1E293B),
    marksTableBorder: Color(0xFF6EE7B7),
    marksHeaderBg1: Color(0xFFD1FAE5),
    marksHeaderBg2: Color(0xFFECFDF5),
    marksHeaderText1: Color(0xFF064E3B),
    marksHeaderText2: Color(0xFF065F46),
    marksHeaderDivider: Color(0xFFA7F3D0),
    marksCellBorder: Color(0xFFD1FAE5),
    marksCellText: Color(0xFF1E293B),
    marksRowEvenBg: Colors.white,
    marksRowOddBg: Colors.white,
    marksGradeAccentText: Color(0xFF047857),
    marksTotalRowBg: Color(0xFFECFDF5),
    marksTotalRowBorder: Color(0xFF6EE7B7),
    statBg: Color(0xFFECFDF5),
    statAltBg: Color(0xFFF0FDFA),
    statBorder: Color(0xFFA7F3D0),
    statAltBorder: Color(0xFF99F6E4),
    statLabelText: Color(0xFF064E3B),
    statValueText: Color(0xFF064E3B),
    statGradeValueText: Color(0xFF064E3B),
    remarksBoxBg: Color(0xFFECFDF5),
    remarksBoxBorder: Color(0xFFA7F3D0),
    remarksBoxLeft: Color(0xFF34D399),
    remarksLabel: Color(0xFF022C22),
    remarksText: Color(0xFF047857),
    signatureBorder: Color(0xFF6EE7B7),
    signatureText: Color(0xFF064E3B),
  ),
  ReportCardThemeConfig(
    key: 'warm_amber',
    displayName: 'Soft Peach Amber',
    subtitle: 'Deep forest green and rose copper accents with crisp pure white sheet and soft sage gridlines.',
    tag: 'Peach & Honey Pastel',
    templateId: 2,
    primary: Color(0xFF0F3D32),
    secondary: Color(0xFFD97746),
    accent: Color(0xFFDCE8E2),
    swatchBg: Color(0xFFFFFFFF),
    swatchBorder: Color(0xFFC4D7CE),
    swatchLabel: Color(0xFF0F3D32),
    chipTextColor: Colors.white,
    cardBg: Colors.white,
    outerBorder: Color(0xFF0F3D32),
    headerBorder: Color(0xFF0F3D32),
    logoBorder: Color(0xFFD97746),
    logoBg: Color(0xFF0F3D32),
    logoText: Colors.white,
    schoolNameText: Color(0xFF0F3D32),
    schoolAddressText: Color(0xFF475569),
    bannerBg: Color(0xFF0F3D32),
    bannerBorder: Color(0xFF0F3D32),
    bannerText: Colors.white,
    studentTableBorder: Color(0xFFC4D7CE),
    studentCellBorder: Color(0xFFC4D7CE),
    studentLabelBg: Color(0xFFF3F7F5),
    studentLabelText: Color(0xFF0F3D32),
    studentValueText: Color(0xFF0F3D32),
    marksTableBorder: Color(0xFFC4D7CE),
    marksHeaderBg1: Color(0xFFDCE8E2),
    marksHeaderBg2: Color(0xFFF3F7F5),
    marksHeaderText1: Color(0xFF0F3D32),
    marksHeaderText2: Color(0xFF0F3D32),
    marksHeaderDivider: Color(0xFFC4D7CE),
    marksCellBorder: Color(0xFFC4D7CE),
    marksCellText: Color(0xFF0F3D32),
    marksRowEvenBg: Colors.white,
    marksRowOddBg: Colors.white,
    marksGradeAccentText: Color(0xFFD97746),
    marksTotalRowBg: Color(0xFFF3F7F5),
    marksTotalRowBorder: Color(0xFF0F3D32),
    statBg: Colors.white,
    statAltBg: Colors.white,
    statBorder: Color(0xFFC4D7CE),
    statAltBorder: Color(0xFFC4D7CE),
    statLabelText: Color(0xFF475569),
    statValueText: Color(0xFF0F3D32),
    statGradeValueText: Color(0xFFD97746),
    remarksBoxBg: Color(0xFFF3F8F5),
    remarksBoxBorder: Color(0xFFC4D7CE),
    remarksBoxLeft: Color(0xFFD97746),
    remarksLabel: Color(0xFF0F3D32),
    remarksText: Color(0xFF0F3D32),
    signatureBorder: Color(0xFF0F3D32),
    signatureText: Color(0xFF0F3D32),
  ),
  ReportCardThemeConfig(
    key: 'burgundy_plum',
    displayName: 'Soft Rose Plum',
    subtitle: 'Light blush rose double border with delicate mauve styling and soft lavender highlights.',
    tag: 'Blush & Rose Pastel',
    templateId: 2,
    primary: Color(0xFFF472B6),
    secondary: Color(0xFFF9A8D4),
    accent: Color(0xFFFBCFE8),
    swatchBg: Color(0xFFFDF2F8),
    swatchBorder: Color(0xFFFBCFE8),
    swatchLabel: Color(0xFF9D174D),
    chipTextColor: Colors.white,
    cardBg: Colors.white,
    outerBorder: Color(0xFFF472B6),
    headerBorder: Color(0xFFF9A8D4),
    logoBorder: Color(0xFFF472B6),
    logoBg: Colors.white,
    logoText: Color(0xFF9D174D),
    schoolNameText: Color(0xFF500724),
    schoolAddressText: Color(0xFF64748B),
    bannerBg: Color(0xFFFDF2F8),
    bannerBorder: Color(0xFFFBCFE8),
    bannerText: Color(0xFF831843),
    studentTableBorder: Color(0xFFFBCFE8),
    studentCellBorder: Color(0xFFFCE7F3),
    studentLabelBg: Color(0xFFFDF2F8),
    studentLabelText: Color(0xFF831843),
    studentValueText: Color(0xFF1E293B),
    marksTableBorder: Color(0xFFF9A8D4),
    marksHeaderBg1: Color(0xFFFCE7F3),
    marksHeaderBg2: Color(0xFFFDF2F8),
    marksHeaderText1: Color(0xFF831843),
    marksHeaderText2: Color(0xFF9D174D),
    marksHeaderDivider: Color(0xFFFBCFE8),
    marksCellBorder: Color(0xFFFCE7F3),
    marksCellText: Color(0xFF1E293B),
    marksRowEvenBg: Colors.white,
    marksRowOddBg: Colors.white,
    marksGradeAccentText: Color(0xFFBE185D),
    marksTotalRowBg: Color(0xFFFDF2F8),
    marksTotalRowBorder: Color(0xFFF9A8D4),
    statBg: Color(0xFFFDF2F8),
    statAltBg: Color(0xFFFAF5FF),
    statBorder: Color(0xFFFBCFE8),
    statAltBorder: Color(0xFFE9D5FF),
    statLabelText: Color(0xFF831843),
    statValueText: Color(0xFF831843),
    statGradeValueText: Color(0xFF831843),
    remarksBoxBg: Color(0xFFFDF2F8),
    remarksBoxBorder: Color(0xFFFBCFE8),
    remarksBoxLeft: Color(0xFFF472B6),
    remarksLabel: Color(0xFF500724),
    remarksText: Color(0xFFBE185D),
    signatureBorder: Color(0xFFF9A8D4),
    signatureText: Color(0xFF831843),
  ),
  ReportCardThemeConfig(
    key: 'ocean_teal',
    displayName: 'Dark Black',
    subtitle: 'Report card in exact Manage Finance container color (#FAFAFA) with crisp dark black borders on all tables.',
    tag: 'Dark Black',
    templateId: 2,
    primary: Color(0xFF000000),
    secondary: Color(0xFFFAFAFA),
    accent: Color(0xFF27272A),
    swatchBg: Color(0xFFFAFAFA),
    swatchBorder: Color(0xFF000000),
    swatchLabel: Color(0xFF000000),
    chipTextColor: Colors.white,
    cardBg: Color(0xFFFAFAFA),
    outerBorder: Color(0xFF000000),
    headerBorder: Color(0xFF000000),
    logoBorder: Color(0xFF000000),
    logoBg: Colors.white,
    logoText: Color(0xFF000000),
    schoolNameText: Color(0xFF000000),
    schoolAddressText: Color(0xFF27272A),
    bannerBg: Color(0xFFF4F4F5),
    bannerBorder: Color(0xFF000000),
    bannerText: Color(0xFF000000),
    studentTableBorder: Color(0xFF000000),
    studentCellBorder: Color(0xFF000000),
    studentLabelBg: Color(0xFFF4F4F5),
    studentLabelText: Color(0xFF000000),
    studentValueText: Color(0xFF000000),
    marksTableBorder: Color(0xFF000000),
    marksHeaderBg1: Color(0xFFE4E4E7),
    marksHeaderBg2: Color(0xFFF4F4F5),
    marksHeaderText1: Color(0xFF000000),
    marksHeaderText2: Color(0xFF000000),
    marksHeaderDivider: Color(0xFF000000),
    marksCellBorder: Color(0xFF000000),
    marksCellText: Color(0xFF000000),
    marksRowEvenBg: Color(0xFFFAFAFA),
    marksRowOddBg: Color(0xFFFAFAFA),
    marksGradeAccentText: Color(0xFF000000),
    marksTotalRowBg: Color(0xFFE4E4E7),
    marksTotalRowBorder: Color(0xFF000000),
    statBg: Color(0xFFF4F4F5),
    statAltBg: Color(0xFFF4F4F5),
    statBorder: Color(0xFF000000),
    statAltBorder: Color(0xFF000000),
    statLabelText: Color(0xFF000000),
    statValueText: Color(0xFF000000),
    statGradeValueText: Color(0xFF000000),
    remarksBoxBg: Color(0xFFF4F4F5),
    remarksBoxBorder: Color(0xFF000000),
    remarksBoxLeft: Color(0xFF000000),
    remarksLabel: Color(0xFF000000),
    remarksText: Color(0xFF000000),
    signatureBorder: Color(0xFF000000),
    signatureText: Color(0xFF000000),
  ),
];

class ReportCardTemplatesScreen extends StatefulWidget {
  final SchoolExaminationService examService;
  final Map<String, dynamic>? initialSchoolProfile;

  const ReportCardTemplatesScreen({
    super.key,
    required this.examService,
    this.initialSchoolProfile,
  });

  @override
  State<ReportCardTemplatesScreen> createState() => _ReportCardTemplatesScreenState();
}

class _ReportCardTemplatesScreenState extends State<ReportCardTemplatesScreen> with WidgetsBindingObserver {
  bool _loading = true;
  bool _saving = false;
  bool _isLiveSyncing = false;
  Timer? _liveSyncTimer;
  String _currentThemeKey = 'classic';
  Map<String, dynamic>? _schoolProfile;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _schoolProfile = widget.initialSchoolProfile;
    _currentThemeKey = _resolveInitialTheme(_schoolProfile);
    _loadTemplates();
    _liveSyncTimer = Timer.periodic(const Duration(seconds: 4), (_) => _silentSyncTemplates());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      _silentSyncTemplates();
    }
  }

  @override
  void dispose() {
    _liveSyncTimer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  Future<void> _silentSyncTemplates() async {
    if (!mounted || _loading || _saving || _isLiveSyncing) return;
    _isLiveSyncing = true;
    try {
      final results = await Future.wait([
        widget.examService.getReportCardTemplates(),
        widget.examService.getSchoolProfile(),
      ]);
      if (!mounted || _saving) return;
      final tplData = results[0] as Map<String, dynamic>;
      final profile = results[1];
      final serverTheme = tplData['currentTheme']?.toString().trim();
      final nextTheme = (serverTheme != null && serverTheme.isNotEmpty)
          ? serverTheme
          : _resolveInitialTheme(profile ?? _schoolProfile);
      final nextRemark = profile?['report_card_remark']?.toString().trim();
      final prevRemark = _schoolProfile?['report_card_remark']?.toString().trim();
      if (nextTheme != _currentThemeKey || (nextRemark != null && nextRemark != prevRemark)) {
        setState(() {
          if (profile != null) _schoolProfile = profile;
          _currentThemeKey = nextTheme;
        });
      }
    } catch (_) {
    } finally {
      _isLiveSyncing = false;
    }
  }

  String _resolveInitialTheme(Map<String, dynamic>? profile) {
    final direct = profile?['report_card_color_theme']?.toString().trim();
    if (direct != null && direct.isNotEmpty) return direct;
    final layoutTheme = profile?['report_card_template']?['layout_config']?['color_theme']?.toString().trim();
    if (layoutTheme != null && layoutTheme.isNotEmpty) return layoutTheme;
    return 'classic';
  }

  Future<void> _loadTemplates() async {
    setState(() {
      _loading = true;
      _errorMessage = null;
    });
    try {
      final results = await Future.wait([
        widget.examService.getReportCardTemplates(),
        widget.examService.getSchoolProfile(),
      ]);
      final tplData = results[0] as Map<String, dynamic>;
      final profile = results[1];
      if (!mounted) return;
      setState(() {
        if (profile != null) _schoolProfile = profile;
        final serverTheme = tplData['currentTheme']?.toString().trim();
        if (serverTheme != null && serverTheme.isNotEmpty) {
          _currentThemeKey = serverTheme;
        } else {
          _currentThemeKey = _resolveInitialTheme(_schoolProfile);
        }
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _errorMessage = http.formatErrorMessage(e, fallback: 'Failed to load templates.');
      });
    }
  }

  Future<void> _selectTemplate(ReportCardThemeConfig theme) async {
    setState(() => _saving = true);
    try {
      final updated = await widget.examService.selectReportCardTemplate(
        themeKey: theme.key,
        templateId: theme.templateId,
      );
      if (!mounted) return;
      setState(() {
        _currentThemeKey = theme.key;
        _schoolProfile = {
          ...?_schoolProfile,
          ...updated,
          'report_card_color_theme': theme.key,
        };
        _saving = false;
      });
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Row(
            children: [
              const Icon(Icons.check_circle, color: Colors.white, size: 18),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  'Report card template set to "${theme.displayName}" successfully!',
                  style: const TextStyle(fontWeight: FontWeight.bold),
                ),
              ),
            ],
          ),
          backgroundColor: const Color(0xFF16A34A),
          behavior: SnackBarBehavior.floating,
        ),
      );
    } catch (e) {
      if (!mounted) return;
      setState(() => _saving = false);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(http.formatErrorMessage(e, fallback: 'Failed to update report card template.')),
          backgroundColor: Colors.red.shade700,
          behavior: SnackBarBehavior.floating,
        ),
      );
    }
  }

  Future<void> _openPreview(ReportCardThemeConfig theme) async {
    final initialIdx = kReportCardThemes.indexWhere((t) => t.key == theme.key);
    await Navigator.push(
      context,
      MaterialPageRoute(
        fullscreenDialog: true,
        builder: (ctx) => _ReportCardTemplatePreviewPage(
          themes: kReportCardThemes,
          initialIndex: initialIdx >= 0 ? initialIdx : 0,
          currentThemeKey: _currentThemeKey,
          schoolProfile: _schoolProfile,
          baseUrl: widget.examService.baseUrl,
          isSaving: _saving,
          onApply: (selectedTheme) async {
            Navigator.pop(ctx);
            await _selectTemplate(selectedTheme);
          },
        ),
      ),
    );
  }

  String _colorToHex(Color c) {
    final hex = c.toARGB32().toRadixString(16).padLeft(8, '0').substring(2).toUpperCase();
    return '#$hex';
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: const Color(0xFFFAF8F5),
      appBar: AppBar(
        backgroundColor: Colors.white,
        elevation: 0.5,
        leading: IconButton(
          icon: const Icon(Icons.arrow_back_ios_new_rounded, color: Color(0xFF0F172A), size: 18),
          onPressed: () => Navigator.pop(context),
        ),
        title: const Text(
          'REPORT CARD TEMPLATES',
          style: TextStyle(
            color: Color(0xFF0F172A),
            fontWeight: FontWeight.w800,
            fontSize: 15,
            letterSpacing: 0.4,
          ),
        ),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator(color: Color(0xFFD97706)))
          : _errorMessage != null
              ? Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Icon(Icons.error_outline_rounded, size: 52, color: Colors.red.shade400),
                        const SizedBox(height: 12),
                        Text(
                          _errorMessage!,
                          textAlign: TextAlign.center,
                          style: const TextStyle(color: Colors.red, fontWeight: FontWeight.w600),
                        ),
                        const SizedBox(height: 16),
                        ElevatedButton(
                          onPressed: _loadTemplates,
                          style: ElevatedButton.styleFrom(
                            backgroundColor: const Color(0xFFD97706),
                            foregroundColor: Colors.white,
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                          ),
                          child: const Text('Retry'),
                        ),
                      ],
                    ),
                  ),
                )
              : ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    Container(
                      padding: const EdgeInsets.all(14),
                      decoration: BoxDecoration(
                        color: Colors.white,
                        borderRadius: BorderRadius.circular(14),
                        border: Border.all(color: const Color(0xFFE2E8F0)),
                      ),
                      child: const Text(
                        'Choose a report card template for your school. All 6 templates share the official CBSE format with distinct premium, light color themes.',
                        style: TextStyle(fontSize: 12.5, color: Color(0xFF475569), height: 1.4),
                      ),
                    ),
                    const SizedBox(height: 14),
                    ...kReportCardThemes.map((themeItem) {
                      final bool isActive = _currentThemeKey == themeItem.key;
                      return Container(
                        margin: const EdgeInsets.only(bottom: 14),
                        padding: const EdgeInsets.all(16),
                        decoration: BoxDecoration(
                          color: isActive ? const Color(0xFFFFFBEB) : Colors.white,
                          borderRadius: BorderRadius.circular(16),
                          border: Border.all(
                            color: isActive ? const Color(0xFFD97706) : const Color(0xFFE2E8F0),
                            width: isActive ? 1.8 : 1.0,
                          ),
                          boxShadow: [
                            BoxShadow(
                              color: Colors.black.withValues(alpha: 0.03),
                              blurRadius: 8,
                              offset: const Offset(0, 2),
                            ),
                          ],
                        ),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            // Top Badge Row
                            Row(
                              mainAxisAlignment: MainAxisAlignment.spaceBetween,
                              children: [
                                Container(
                                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                                  decoration: BoxDecoration(
                                    color: themeItem.swatchBg,
                                    borderRadius: BorderRadius.circular(20),
                                    border: Border.all(color: themeItem.swatchBorder),
                                  ),
                                  child: Text(
                                    themeItem.tag,
                                    style: TextStyle(
                                      fontSize: 11,
                                      fontWeight: FontWeight.bold,
                                      color: themeItem.swatchLabel,
                                    ),
                                  ),
                                ),
                                if (isActive)
                                  Container(
                                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                                    decoration: BoxDecoration(
                                      color: const Color(0xFFD1FAE5),
                                      borderRadius: BorderRadius.circular(20),
                                      border: Border.all(color: const Color(0xFF6EE7B7)),
                                    ),
                                    child: const Row(
                                      mainAxisSize: MainAxisSize.min,
                                      children: [
                                        Icon(Icons.check_rounded, size: 13, color: Color(0xFF047857)),
                                        SizedBox(width: 4),
                                        Text(
                                          'Active',
                                          style: TextStyle(
                                            fontSize: 11,
                                            fontWeight: FontWeight.bold,
                                            color: Color(0xFF047857),
                                          ),
                                        ),
                                      ],
                                    ),
                                  )
                                else
                                  const Text(
                                    'CBSE Standard',
                                    style: TextStyle(fontSize: 10.5, color: Color(0xFF94A3B8), fontWeight: FontWeight.w600),
                                  ),
                              ],
                            ),
                            const SizedBox(height: 12),

                            // Swatch Preview Strip
                            Container(
                              padding: const EdgeInsets.all(12),
                              decoration: BoxDecoration(
                                color: themeItem.swatchBg,
                                borderRadius: BorderRadius.circular(12),
                                border: Border.all(color: themeItem.swatchBorder),
                              ),
                              child: Row(
                                children: [
                                  Container(
                                    width: 4,
                                    height: 28,
                                    decoration: BoxDecoration(
                                      color: themeItem.primary,
                                      borderRadius: BorderRadius.circular(2),
                                    ),
                                  ),
                                  const SizedBox(width: 10),
                                  Container(
                                    width: 28,
                                    height: 28,
                                    alignment: Alignment.center,
                                    decoration: BoxDecoration(
                                      color: themeItem.primary,
                                      borderRadius: BorderRadius.circular(8),
                                      border: Border.all(color: Colors.black12),
                                    ),
                                    child: Text(
                                      'A',
                                      style: TextStyle(
                                        fontSize: 12,
                                        fontWeight: FontWeight.bold,
                                        color: themeItem.chipTextColor,
                                      ),
                                    ),
                                  ),
                                  const SizedBox(width: 6),
                                  Container(
                                    width: 28,
                                    height: 28,
                                    decoration: BoxDecoration(
                                      color: themeItem.secondary,
                                      borderRadius: BorderRadius.circular(8),
                                      border: Border.all(color: Colors.black12),
                                    ),
                                  ),
                                  const SizedBox(width: 6),
                                  Container(
                                    width: 28,
                                    height: 28,
                                    decoration: BoxDecoration(
                                      color: themeItem.accent,
                                      borderRadius: BorderRadius.circular(8),
                                      border: Border.all(color: Colors.black12),
                                    ),
                                  ),
                                  const Spacer(),
                                  Column(
                                    crossAxisAlignment: CrossAxisAlignment.end,
                                    children: [
                                      Text(
                                        'DOUBLE BORDER',
                                        style: TextStyle(
                                          fontSize: 9.5,
                                          fontWeight: FontWeight.w800,
                                          letterSpacing: 0.4,
                                          color: themeItem.swatchLabel,
                                        ),
                                      ),
                                      Text(
                                        _colorToHex(themeItem.primary),
                                        style: const TextStyle(
                                          fontSize: 11,
                                          fontWeight: FontWeight.bold,
                                          fontFamily: 'monospace',
                                          color: Color(0xFF475569),
                                        ),
                                      ),
                                    ],
                                  ),
                                ],
                              ),
                            ),
                            const SizedBox(height: 12),

                            Text(
                              themeItem.displayName,
                              style: const TextStyle(
                                fontSize: 15,
                                fontWeight: FontWeight.w800,
                                color: Color(0xFF0F172A),
                              ),
                            ),
                            const SizedBox(height: 4),
                            Text(
                              themeItem.subtitle,
                              style: const TextStyle(
                                fontSize: 12,
                                color: Color(0xFF64748B),
                                height: 1.4,
                              ),
                            ),
                            const SizedBox(height: 14),

                            // Action Buttons: Preview & Use This Template
                            Row(
                              children: [
                                Expanded(
                                  child: OutlinedButton.icon(
                                    onPressed: () => _openPreview(themeItem),
                                    icon: const Icon(Icons.visibility_outlined, size: 16, color: Color(0xFF334155)),
                                    label: const Text(
                                      'Preview',
                                      style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.bold, color: Color(0xFF334155)),
                                    ),
                                    style: OutlinedButton.styleFrom(
                                      padding: const EdgeInsets.symmetric(vertical: 10),
                                      side: const BorderSide(color: Color(0xFFCBD5E1)),
                                      backgroundColor: Colors.white,
                                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                                    ),
                                  ),
                                ),
                                const SizedBox(width: 10),
                                Expanded(
                                  flex: 2,
                                  child: ElevatedButton.icon(
                                    onPressed: (isActive || _saving) ? null : () => _selectTemplate(themeItem),
                                    icon: Icon(
                                      isActive ? Icons.check_circle_rounded : Icons.check_rounded,
                                      size: 16,
                                      color: isActive ? const Color(0xFF047857) : Colors.white,
                                    ),
                                    label: Text(
                                      isActive ? 'Currently Applied' : 'Use This Template',
                                      style: TextStyle(
                                        fontSize: 12.5,
                                        fontWeight: FontWeight.bold,
                                        color: isActive ? const Color(0xFF047857) : Colors.white,
                                      ),
                                    ),
                                    style: ElevatedButton.styleFrom(
                                      backgroundColor: isActive ? const Color(0xFFECFDF5) : const Color(0xFFD97706),
                                      disabledBackgroundColor: isActive ? const Color(0xFFECFDF5) : Colors.grey.shade300,
                                      elevation: 0,
                                      padding: const EdgeInsets.symmetric(vertical: 10),
                                      side: isActive ? const BorderSide(color: Color(0xFF6EE7B7)) : BorderSide.none,
                                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                                    ),
                                  ),
                                ),
                              ],
                            ),
                          ],
                        ),
                      );
                    }),
                  ],
                ),
    );
  }
}

class _ReportCardTemplatePreviewPage extends StatefulWidget {
  final List<ReportCardThemeConfig> themes;
  final int initialIndex;
  final String currentThemeKey;
  final Map<String, dynamic>? schoolProfile;
  final String baseUrl;
  final bool isSaving;
  final Future<void> Function(ReportCardThemeConfig theme) onApply;

  const _ReportCardTemplatePreviewPage({
    required this.themes,
    required this.initialIndex,
    required this.currentThemeKey,
    required this.schoolProfile,
    required this.baseUrl,
    required this.isSaving,
    required this.onApply,
  });

  @override
  State<_ReportCardTemplatePreviewPage> createState() =>
      _ReportCardTemplatePreviewPageState();
}

class _ReportCardTemplatePreviewPageState
    extends State<_ReportCardTemplatePreviewPage> {
  late PageController _pageController;
  late int _currentIndex;
  final TransformationController _transformController = TransformationController();
  bool _isZoomed = false;

  static const List<List<dynamic>> _previewSubjects = [
    ['English Language', 26, 27, 35, 27, 28, 37, 'A'],
    ['Hindi Literature', 25, 26, 34, 26, 27, 36, 'A'],
    ['Mathematics', 28, 29, 38, 29, 30, 39, 'A+'],
    ['Science & Technology', 27, 26, 36, 28, 28, 37, 'A'],
    ['Social Studies', 24, 25, 33, 25, 26, 35, 'B+'],
    ['Sanskrit', 26, 27, 36, 27, 27, 36, 'A'],
    ['Computer Applications', 29, 28, 39, 30, 29, 39, 'A+'],
    ['Environmental Studies', 25, 26, 35, 26, 27, 36, 'A'],
    ['General Knowledge', 27, 28, 37, 28, 29, 38, 'A'],
    ['Moral Science & Ethics', 28, 28, 38, 29, 29, 38, 'A+'],
  ];

  @override
  void initState() {
    super.initState();
    _currentIndex = widget.initialIndex.clamp(0, widget.themes.length - 1);
    _pageController = PageController(initialPage: _currentIndex);
    _transformController.addListener(_handleTransformChanged);
  }

  void _handleTransformChanged() {
    final scale = _transformController.value.getMaxScaleOnAxis();
    final zoomed = scale > 1.03;
    if (zoomed != _isZoomed && mounted) {
      setState(() => _isZoomed = zoomed);
    }
  }

  @override
  void dispose() {
    _transformController.removeListener(_handleTransformChanged);
    _transformController.dispose();
    _pageController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final theme = widget.themes[_currentIndex];
    final isActive = widget.currentThemeKey == theme.key;
    final schoolProfile = widget.schoolProfile;

    final String schoolName = (schoolProfile?['name']?.toString().trim().isNotEmpty == true)
        ? schoolProfile!['name'].toString().trim()
        : 'SPLENDID PUBLIC SCHOOL';
    final String street = schoolProfile?['street_address']?.toString().trim() ?? '';
    final String city = schoolProfile?['city']?.toString().trim() ?? '';
    final String state = schoolProfile?['state']?.toString().trim() ?? '';
    final String combinedAddr = [street, city, state].where((s) => s.isNotEmpty).join(', ');
    final String schoolAddress = (schoolProfile?['address']?.toString().trim().isNotEmpty == true)
        ? schoolProfile!['address'].toString().trim()
        : (combinedAddr.isNotEmpty ? combinedAddr : 'MAIN CAMPUS, CIVIL LINES');
    final String? logoPath = schoolProfile?['logo_path']?.toString().trim();

    return Scaffold(
      backgroundColor: const Color(0xFFE2E8F0),
      appBar: AppBar(
        backgroundColor: Colors.white,
        elevation: 0.5,
        leading: IconButton(
          icon: const Icon(Icons.close_rounded, color: Color(0xFF0F172A)),
          onPressed: () => Navigator.pop(context),
        ),
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text(
              'PREVIEW',
              style: TextStyle(
                color: Color(0xFF0F172A),
                fontWeight: FontWeight.w800,
                fontSize: 13,
                letterSpacing: 0.5,
              ),
            ),
            Text(
              theme.displayName,
              style: const TextStyle(color: Color(0xFF64748B), fontSize: 11, fontWeight: FontWeight.w600),
            ),
          ],
        ),
      ),
      body: PageView.builder(
        controller: _pageController,
        physics: _isZoomed ? const NeverScrollableScrollPhysics() : const PageScrollPhysics(),
        itemCount: widget.themes.length,
        onPageChanged: (idx) {
          _transformController.value = Matrix4.identity();
          setState(() {
            _currentIndex = idx;
            _isZoomed = false;
          });
        },
        itemBuilder: (ctx, pageIndex) {
          final pageTheme = widget.themes[pageIndex];
          return _buildPreviewSheet(
            context: ctx,
            theme: pageTheme,
            schoolName: schoolName,
            schoolAddress: schoolAddress,
            logoPath: logoPath,
          );
        },
      ),
      bottomNavigationBar: Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: Colors.white,
          boxShadow: [
            BoxShadow(color: Colors.black.withValues(alpha: 0.06), blurRadius: 8, offset: const Offset(0, -2)),
          ],
        ),
        child: SafeArea(
          top: false,
          child: SizedBox(
            width: double.infinity,
            height: 46,
            child: ElevatedButton.icon(
              onPressed: (isActive || widget.isSaving) ? null : () => widget.onApply(theme),
              icon: Icon(
                isActive ? Icons.check_circle_rounded : Icons.check_rounded,
                size: 18,
                color: isActive ? const Color(0xFF047857) : Colors.white,
              ),
              label: Text(
                isActive ? 'Currently Applied' : 'Use This Template',
                style: TextStyle(
                  fontSize: 13.5,
                  fontWeight: FontWeight.bold,
                  color: isActive ? const Color(0xFF047857) : Colors.white,
                ),
              ),
              style: ElevatedButton.styleFrom(
                backgroundColor: isActive ? const Color(0xFFECFDF5) : const Color(0xFFD97706),
                disabledBackgroundColor: isActive ? const Color(0xFFECFDF5) : Colors.grey.shade300,
                elevation: 0,
                side: isActive ? const BorderSide(color: Color(0xFF6EE7B7)) : BorderSide.none,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _buildPreviewSheet({
    required BuildContext context,
    required ReportCardThemeConfig theme,
    required String schoolName,
    required String schoolAddress,
    required String? logoPath,
  }) {
    return InteractiveViewer(
        transformationController: _transformController,
        panEnabled: _isZoomed,
        minScale: 0.65,
        maxScale: 2.8,
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(12),
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 680),
              child: Container(
                // Double Border Effect matching Web CBSE Template
                padding: const EdgeInsets.all(2.5),
                decoration: BoxDecoration(
                  color: theme.cardBg,
                  borderRadius: BorderRadius.circular(4),
                  border: Border.all(color: theme.outerBorder, width: 2.0),
                  boxShadow: [
                    BoxShadow(
                      color: Colors.black.withValues(alpha: 0.14),
                      blurRadius: 16,
                      offset: const Offset(0, 6),
                    ),
                  ],
                ),
                child: Container(
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: theme.cardBg,
                    border: Border.all(color: theme.outerBorder, width: 1.2),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      // 1. School Header Block
                      Center(
                        child: Container(
                          width: 44,
                          height: 44,
                          decoration: BoxDecoration(
                            shape: BoxShape.circle,
                            color: theme.logoBg,
                            border: Border.all(color: theme.logoBorder, width: 1.8),
                          ),
                          clipBehavior: Clip.antiAlias,
                          alignment: Alignment.center,
                          child: (logoPath != null && logoPath.isNotEmpty)
                              ? CachedNetworkImage(
                                  imageUrl: logoPath.startsWith('http')
                                      ? logoPath
                                      : '${widget.baseUrl}${logoPath.startsWith('/') ? '' : '/'}$logoPath',
                                  fit: BoxFit.contain,
                                  errorWidget: (_, __, ___) => Text(
                                    schoolName[0].toUpperCase(),
                                    style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: theme.logoText),
                                  ),
                                )
                              : Text(
                                  schoolName[0].toUpperCase(),
                                  style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: theme.logoText),
                                ),
                        ),
                      ),
                      const SizedBox(height: 6),
                      Text(
                        schoolName.toUpperCase(),
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontSize: 15,
                          fontWeight: FontWeight.w800,
                          color: theme.schoolNameText,
                          letterSpacing: 0.4,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        schoolAddress.toUpperCase(),
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontSize: 8.5,
                          fontWeight: FontWeight.w600,
                          color: theme.schoolAddressText,
                          letterSpacing: 0.5,
                        ),
                      ),
                      const SizedBox(height: 6),
                      Center(
                        child: Container(
                          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
                          decoration: BoxDecoration(
                            color: theme.bannerBg,
                            borderRadius: BorderRadius.circular(4),
                            border: Border.all(color: theme.bannerBorder),
                          ),
                          child: Text(
                            'FINAL ACADEMIC REPORT CARD (2026–2027)',
                            style: TextStyle(
                              fontSize: 8.5,
                              fontWeight: FontWeight.w800,
                              color: theme.bannerText,
                              letterSpacing: 0.6,
                            ),
                          ),
                        ),
                      ),
                      const SizedBox(height: 8),
                      Container(height: 1.5, color: theme.headerBorder),
                      const SizedBox(height: 8),

                      // 2. Student Info Grid
                      Container(
                        decoration: BoxDecoration(
                          color: Colors.white,
                          border: Border.all(color: theme.studentTableBorder),
                        ),
                        child: Column(
                          children: [
                            _buildStudentRow(theme, 'Student Name', 'AARAV SHARMA', 'Class & Sec', 'Class 5 (A)'),
                            _buildStudentRow(theme, "Father's Name", 'Vikram Sharma', "Mother's Name", 'Meenakshi Sharma'),
                            _buildStudentRow(theme, 'Date of Birth', '12/04/2016', 'Roll / SR No', '01 | SR-2026-104', isLast: true),
                          ],
                        ),
                      ),
                      const SizedBox(height: 10),

                      // 3. Scholastic Achievements Marks Table (2 Terms x 3 Unit Tests)
                      Container(
                        decoration: BoxDecoration(
                          color: Colors.white,
                          border: Border.all(color: theme.marksTableBorder),
                        ),
                        child: Column(
                          children: [
                            // Merged Header (SUBJECT & GRADE span both rows cleanly like Web rowSpan={2})
                            Container(
                              decoration: BoxDecoration(
                                border: Border(
                                  bottom: BorderSide(color: theme.marksHeaderDivider, width: 0.8),
                                ),
                              ),
                              child: IntrinsicHeight(
                                child: Row(
                                  crossAxisAlignment: CrossAxisAlignment.stretch,
                                  children: [
                                    Expanded(
                                      flex: 26,
                                      child: Container(
                                        color: theme.marksHeaderBg1,
                                        alignment: Alignment.centerLeft,
                                        padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 6),
                                        child: Text(
                                          'SUBJECT',
                                          style: TextStyle(
                                            fontSize: 7.5,
                                            fontWeight: FontWeight.bold,
                                            color: theme.marksHeaderText1,
                                          ),
                                        ),
                                      ),
                                    ),
                                    Expanded(
                                      flex: 60,
                                      child: Column(
                                        children: [
                                          Container(
                                            color: theme.marksHeaderBg1,
                                            child: Row(
                                              children: [
                                                Expanded(
                                                  flex: 30,
                                                  child: Container(
                                                    decoration: BoxDecoration(
                                                      border: Border(
                                                        left: BorderSide(color: theme.marksHeaderDivider, width: 0.8),
                                                        right: BorderSide(color: theme.marksHeaderDivider, width: 0.8),
                                                      ),
                                                    ),
                                                    child: _cellText('FIRST TERM (100)', theme.marksHeaderText1, fontSize: 6.5, isBold: true, padV: 4.5),
                                                  ),
                                                ),
                                                Expanded(
                                                  flex: 30,
                                                  child: _cellText('SECOND TERM (100)', theme.marksHeaderText1, fontSize: 6.5, isBold: true, padV: 4.5),
                                                ),
                                              ],
                                            ),
                                          ),
                                          Container(
                                            decoration: BoxDecoration(
                                              color: theme.marksHeaderBg2,
                                              border: Border(
                                                top: BorderSide(color: theme.marksHeaderDivider, width: 0.8),
                                              ),
                                            ),
                                            child: Row(
                                              children: [
                                                for (int i = 0; i < 6; i++)
                                                  Expanded(
                                                    flex: 10,
                                                    child: Container(
                                                      decoration: BoxDecoration(
                                                        border: Border(left: BorderSide(color: theme.marksHeaderDivider, width: 0.6)),
                                                      ),
                                                      padding: const EdgeInsets.symmetric(horizontal: 1, vertical: 3),
                                                      child: Column(
                                                        mainAxisSize: MainAxisSize.min,
                                                        children: [
                                                          Text(
                                                            'UT ${(i % 3) + 1}',
                                                            style: TextStyle(
                                                              fontSize: 6.0,
                                                              fontWeight: FontWeight.bold,
                                                              color: theme.marksHeaderText2,
                                                            ),
                                                          ),
                                                          Text(
                                                            (i % 3 == 2) ? '(40)' : '(30)',
                                                            style: TextStyle(
                                                              fontSize: 5.4,
                                                              color: theme.marksHeaderText2.withValues(alpha: 0.85),
                                                            ),
                                                          ),
                                                        ],
                                                      ),
                                                    ),
                                                  ),
                                              ],
                                            ),
                                          ),
                                        ],
                                      ),
                                    ),
                                    Expanded(
                                      flex: 12,
                                      child: Container(
                                        decoration: BoxDecoration(
                                          color: theme.marksHeaderBg1,
                                          border: Border(
                                            left: BorderSide(color: theme.marksHeaderDivider, width: 0.8),
                                          ),
                                        ),
                                        alignment: Alignment.center,
                                        padding: const EdgeInsets.symmetric(horizontal: 2, vertical: 6),
                                        child: Text(
                                          'GRADE',
                                          style: TextStyle(
                                            fontSize: 7.0,
                                            fontWeight: FontWeight.bold,
                                            color: theme.marksHeaderText1,
                                          ),
                                        ),
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ),
                            // Subject Rows
                            ..._previewSubjects.asMap().entries.map((entry) {
                              final idx = entry.key;
                              final s = entry.value;
                              final bg = idx % 2 == 0 ? theme.marksRowEvenBg : theme.marksRowOddBg;
                              final bool isTop = s[7] == 'A+';
                              return Container(
                                decoration: BoxDecoration(
                                  color: bg,
                                  border: Border(bottom: BorderSide(color: theme.marksCellBorder, width: 0.6)),
                                ),
                                child: Row(
                                  children: [
                                    Expanded(
                                      flex: 26,
                                      child: _cellText(s[0].toString(), theme.marksCellText, align: TextAlign.left, fontSize: 7.0, isBold: true, padV: 3.5),
                                    ),
                                    for (int i = 1; i <= 6; i++)
                                      Expanded(
                                        flex: 10,
                                        child: Container(
                                          decoration: BoxDecoration(
                                            border: Border(left: BorderSide(color: theme.marksCellBorder, width: 0.6)),
                                          ),
                                          child: _cellText('${s[i]}', theme.marksCellText, fontSize: 7.0, padV: 3.5),
                                        ),
                                      ),
                                    Expanded(
                                      flex: 12,
                                      child: Container(
                                        decoration: BoxDecoration(
                                          border: Border(left: BorderSide(color: theme.marksCellBorder, width: 0.6)),
                                        ),
                                        child: _cellText(
                                          s[7].toString(),
                                          isTop ? theme.marksGradeAccentText : theme.marksCellText,
                                          fontSize: 7.0,
                                          isBold: true,
                                          padV: 3.5,
                                        ),
                                      ),
                                    ),
                                  ],
                                ),
                              );
                            }),
                            // Grand Total Row
                            Container(
                              decoration: BoxDecoration(
                                color: theme.marksTotalRowBg,
                                border: Border(top: BorderSide(color: theme.marksTotalRowBorder, width: 1.5)),
                              ),
                              child: Row(
                                children: [
                                  Expanded(
                                    flex: 26,
                                    child: _cellText('Grand Total', theme.marksCellText, align: TextAlign.left, fontSize: 7.2, isBold: true, padV: 4.5),
                                  ),
                                  for (final tot in ['265', '271', '361', '275', '280', '370'])
                                    Expanded(
                                      flex: 10,
                                      child: Container(
                                        decoration: BoxDecoration(
                                          border: Border(left: BorderSide(color: theme.marksCellBorder, width: 0.6)),
                                        ),
                                        child: _cellText(tot, theme.marksCellText, fontSize: 7.0, isBold: true, padV: 4.5),
                                      ),
                                    ),
                                  Expanded(
                                    flex: 12,
                                    child: Container(
                                      decoration: BoxDecoration(
                                        border: Border(left: BorderSide(color: theme.marksCellBorder, width: 0.6)),
                                      ),
                                      child: _cellText('A+', theme.marksGradeAccentText, fontSize: 7.5, isBold: true, padV: 4.5),
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 8),

                      // 4. 5 Performance Summary Cards
                      Row(
                        children: [
                          _buildStatBox(theme, 'TOTAL MARKS', '1822 / 2000', theme.statBg, theme.statBorder, theme.statValueText),
                          const SizedBox(width: 4),
                          _buildStatBox(theme, 'PERCENTAGE', '91.1%', theme.statAltBg, theme.statAltBorder, theme.statValueText),
                          const SizedBox(width: 4),
                          _buildStatBox(theme, 'GRADE', 'Grade A+', theme.statBg, theme.statBorder, theme.statGradeValueText),
                          const SizedBox(width: 4),
                          _buildStatBox(theme, 'ATTENDANCE', '96%', theme.statAltBg, theme.statAltBorder, theme.statValueText),
                          const SizedBox(width: 4),
                          _buildStatBox(theme, 'RANK', '1', theme.statBg, theme.statBorder, theme.statValueText),
                        ],
                      ),
                      const SizedBox(height: 8),

                      // 5. Teacher Remarks Box
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 7),
                        decoration: BoxDecoration(
                          color: theme.remarksBoxBg,
                          borderRadius: BorderRadius.circular(5),
                          border: Border.all(color: theme.remarksBoxBorder),
                        ),
                        child: Row(
                          children: [
                            Container(width: 3, height: 24, color: theme.remarksBoxLeft),
                            const SizedBox(width: 8),
                            Expanded(
                              child: RichText(
                                text: TextSpan(
                                  children: [
                                    TextSpan(
                                      text: 'Teacher Remarks: ',
                                      style: TextStyle(fontSize: 8.5, fontWeight: FontWeight.bold, color: theme.remarksLabel),
                                    ),
                                    TextSpan(
                                      text: 'Outstanding academic performance throughout the session! Demonstrates exemplary dedication, discipline, and leadership.',
                                      style: TextStyle(fontSize: 8.5, fontStyle: FontStyle.italic, fontWeight: FontWeight.w600, color: theme.remarksText),
                                    ),
                                  ],
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 22),

                      // 6. Dual Signatures
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 10),
                        child: Row(
                          mainAxisAlignment: MainAxisAlignment.spaceBetween,
                          children: [
                            Column(
                              children: [
                                Container(width: 110, height: 1, color: theme.signatureBorder),
                                const SizedBox(height: 4),
                                Text(
                                  'CLASS TEACHER SIGNATURE',
                                  style: TextStyle(fontSize: 7, fontWeight: FontWeight.bold, color: theme.signatureText),
                                ),
                              ],
                            ),
                            Column(
                              children: [
                                Container(width: 120, height: 1, color: theme.signatureBorder),
                                const SizedBox(height: 4),
                                Text(
                                  'PRINCIPAL SIGNATURE & STAMP',
                                  style: TextStyle(fontSize: 7, fontWeight: FontWeight.bold, color: theme.signatureText),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      );
  }

  Widget _buildStudentRow(ReportCardThemeConfig theme, String l1, String v1, String l2, String v2, {bool isLast = false}) {
    return Container(
      decoration: BoxDecoration(
        border: isLast ? null : Border(bottom: BorderSide(color: theme.studentCellBorder, width: 0.8)),
      ),
      child: Row(
        children: [
          Expanded(
            flex: 20,
            child: Container(
              color: theme.studentLabelBg,
              padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 4),
              child: Text(l1, style: TextStyle(fontSize: 7, fontWeight: FontWeight.bold, color: theme.studentLabelText)),
            ),
          ),
          Expanded(
            flex: 30,
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 4),
              decoration: BoxDecoration(
                border: Border(
                  left: BorderSide(color: theme.studentCellBorder, width: 0.6),
                  right: BorderSide(color: theme.studentCellBorder, width: 0.6),
                ),
              ),
              child: Text(v1, style: TextStyle(fontSize: 7, fontWeight: FontWeight.bold, color: theme.studentValueText)),
            ),
          ),
          Expanded(
            flex: 20,
            child: Container(
              color: theme.studentLabelBg,
              padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 4),
              child: Text(l2, style: TextStyle(fontSize: 7, fontWeight: FontWeight.bold, color: theme.studentLabelText)),
            ),
          ),
          Expanded(
            flex: 30,
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 4),
              decoration: BoxDecoration(
                border: Border(left: BorderSide(color: theme.studentCellBorder, width: 0.6)),
              ),
              child: Text(v2, style: TextStyle(fontSize: 7, fontWeight: FontWeight.bold, color: theme.studentValueText)),
            ),
          ),
        ],
      ),
    );
  }

  Widget _cellText(
    String text,
    Color color, {
    TextAlign align = TextAlign.center,
    double fontSize = 7.5,
    bool isBold = false,
    double padV = 4.0,
  }) {
    return Padding(
      padding: EdgeInsets.symmetric(horizontal: 3, vertical: padV),
      child: Text(
        text,
        textAlign: align,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
        style: TextStyle(
          fontSize: fontSize,
          fontWeight: isBold ? FontWeight.bold : FontWeight.w500,
          color: color,
        ),
      ),
    );
  }

  Widget _buildStatBox(ReportCardThemeConfig theme, String label, String value, Color bg, Color border, Color valueColor) {
    return Expanded(
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 5, horizontal: 2),
        decoration: BoxDecoration(
          color: bg,
          borderRadius: BorderRadius.circular(4),
          border: Border.all(color: border),
        ),
        child: Column(
          children: [
            Text(
              label,
              textAlign: TextAlign.center,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(fontSize: 5.5, fontWeight: FontWeight.bold, color: theme.statLabelText),
            ),
            const SizedBox(height: 2),
            Text(
              value,
              textAlign: TextAlign.center,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(fontSize: 7.0, fontWeight: FontWeight.bold, color: valueColor),
            ),
          ],
        ),
      ),
    );
  }
}
