import 'dart:io';
import 'dart:typed_data';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import '../constants/app_colors.dart';
import '../services/http_service.dart' as http_svc;
import '../services/signature_service.dart';

class UploadSignatureScreen extends StatefulWidget {
  final String baseUrl;
  final String token;
  final bool isPrincipal;

  const UploadSignatureScreen({
    super.key,
    required this.baseUrl,
    required this.token,
    this.isPrincipal = false,
  });

  @override
  State<UploadSignatureScreen> createState() => _UploadSignatureScreenState();
}

class _UploadSignatureScreenState extends State<UploadSignatureScreen> {
  late final SignatureService _signatureService;

  bool _loading = true;
  bool _extracting = false;
  bool _saving = false;
  bool _removing = false;
  bool _isPrincipal = false;

  Uint8List? _savedBytes;
  Uint8List? _pendingPreviewBytes;
  String? _pendingPreviewDataUrl;
  String? _errorMessage;
  bool _allowDiscardPop = false;

  @override
  void initState() {
    super.initState();
    _isPrincipal = widget.isPrincipal;
    _signatureService = SignatureService(
      baseUrl: widget.baseUrl,
      token: widget.token,
    );
    _loadCurrentSignature();
  }

  Future<void> _loadCurrentSignature() async {
    setState(() {
      _loading = true;
      _errorMessage = null;
    });

    try {
      final res = await _signatureService.fetchCurrentSignature();
      Uint8List? loadedBytes = SignatureService.decodeDataUrl(res['data_url']?.toString());
      if (loadedBytes == null && (res['signature_path'] != null || res['signature_url'] != null)) {
        final targetUrl = (res['signature_path'] ?? res['signature_url']).toString();
        loadedBytes = await SignatureService.fetchImageBytes(
          baseUrl: widget.baseUrl,
          token: widget.token,
          rawUrl: targetUrl,
        );
      }

      if (!mounted) return;
      setState(() {
        _isPrincipal = res['is_principal'] == true || _isPrincipal;
        _savedBytes = loadedBytes;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _errorMessage = http_svc.isNetworkError(e)
            ? http_svc.kNetworkErrorMessage
            : e.toString().replaceFirst('Exception: ', '');
      });
    }
  }

  Future<void> _pickAndExtractSignature() async {
    setState(() => _errorMessage = null);

    try {
      final result = await FilePicker.platform.pickFiles(
        type: FileType.custom,
        allowedExtensions: ['png', 'jpg', 'jpeg', 'webp'],
      );
      if (result == null || result.files.isEmpty || result.files.single.path == null) {
        return;
      }

      final file = File(result.files.single.path!);
      final sizeBytes = await file.length();
      if (sizeBytes > 10 * 1024 * 1024) {
        if (mounted) {
          setState(() => _errorMessage = 'Image file size must be under 10 MB.');
        }
        return;
      }

      final ext = file.path.split('.').last.toLowerCase();
      if (!['png', 'jpg', 'jpeg', 'webp'].contains(ext)) {
        if (mounted) {
          setState(() => _errorMessage = 'Please select a PNG, JPG, JPEG, or WEBP image.');
        }
        return;
      }

      setState(() => _extracting = true);
      final res = await _signatureService.extractSignature(file);
      final dataUrl = res['preview_data_url']?.toString() ?? '';
      final previewBytes = SignatureService.decodeDataUrl(dataUrl);

      if (previewBytes == null) {
        throw Exception('Could not generate transparent signature preview. Please try another photo.');
      }

      if (!mounted) return;
      setState(() {
        _pendingPreviewDataUrl = dataUrl;
        _pendingPreviewBytes = previewBytes;
        _isPrincipal = res['is_principal'] == true || _isPrincipal;
        _extracting = false;
        _errorMessage = null;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _extracting = false;
        _errorMessage = http_svc.isNetworkError(e)
            ? http_svc.kNetworkErrorMessage
            : e.toString().replaceFirst('Exception: ', '');
      });
    }
  }

  Future<void> _savePendingSignature() async {
    if (_pendingPreviewDataUrl == null || _pendingPreviewDataUrl!.isEmpty) return;

    setState(() {
      _saving = true;
      _errorMessage = null;
    });

    try {
      final res = await _signatureService.saveSignature(
        approvedDataUrl: _pendingPreviewDataUrl!,
      );
      final saved = SignatureService.decodeDataUrl(res['data_url']?.toString()) ?? _pendingPreviewBytes;

      if (!mounted) return;
      setState(() {
        _savedBytes = saved;
        _pendingPreviewBytes = null;
        _pendingPreviewDataUrl = null;
        _isPrincipal = res['is_principal'] == true || _isPrincipal;
        _saving = false;
      });

      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Signature saved and enabled for report cards.'),
          backgroundColor: Color(0xFF15803D),
        ),
      );
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _saving = false;
        _errorMessage = http_svc.isNetworkError(e)
            ? http_svc.kNetworkErrorMessage
            : e.toString().replaceFirst('Exception: ', '');
      });
    }
  }

  Future<void> _confirmAndRemoveSignature() async {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        backgroundColor: isDark ? const Color(0xFF1E293B) : Colors.white,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        title: Text(
          'Remove Signature?',
          style: TextStyle(
            fontWeight: FontWeight.w800,
            color: isDark ? Colors.white : const Color(0xFF0F172A),
          ),
        ),
        content: Text(
          _isPrincipal
              ? 'Removing your signature will leave the Principal Signature & Stamp field blank on future report cards.'
              : 'Removing your signature will leave the Class Teacher Signature field blank on your assigned class report cards.',
          style: TextStyle(
            fontSize: 13.5,
            color: isDark ? const Color(0xFF94A3B8) : const Color(0xFF475569),
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: const Text('Cancel'),
          ),
          ElevatedButton(
            style: ElevatedButton.styleFrom(
              backgroundColor: const Color(0xFFDC2626),
              foregroundColor: Colors.white,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
            ),
            onPressed: () => Navigator.pop(ctx, true),
            child: const Text('Remove'),
          ),
        ],
      ),
    );

    if (confirmed != true) return;

    setState(() {
      _removing = true;
      _errorMessage = null;
    });

    try {
      await _signatureService.removeSignature();
      if (!mounted) return;
      setState(() {
        _savedBytes = null;
        _pendingPreviewBytes = null;
        _pendingPreviewDataUrl = null;
        _removing = false;
      });
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Signature removed successfully.')),
      );
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _removing = false;
        _errorMessage = http_svc.isNetworkError(e)
            ? http_svc.kNetworkErrorMessage
            : e.toString().replaceFirst('Exception: ', '');
      });
    }
  }

  void _discardPendingPreview() {
    setState(() {
      _pendingPreviewBytes = null;
      _pendingPreviewDataUrl = null;
      _errorMessage = null;
    });
  }

  Future<void> _confirmUnsavedSignatureOnExit() async {
    if (_saving) return;

    final theme = Theme.of(context);
    final isDark = theme.brightness == Brightness.dark;
    final colorScheme = theme.colorScheme;
    final surfaceBg = isDark ? AppColors.darkSurfaceRaised : AppColors.surfaceRaised;
    final sunkenBg = isDark ? AppColors.darkSurfaceCanvas : AppColors.surfaceSunken;
    final borderCol = isDark ? const Color(0xFF334155) : AppColors.borderSubtle;
    final titleCol = isDark ? AppColors.darkTextPrimary : AppColors.textPrimary;
    final subCol = isDark ? AppColors.darkTextMuted : AppColors.textMuted;
    final bodyCol = isDark ? AppColors.darkTextSecondary : AppColors.textSecondary;
    final badgeBg = isDark ? AppColors.brand900.withValues(alpha: 0.45) : AppColors.brand50;
    final badgeIconCol = isDark ? AppColors.brand400 : AppColors.brand600;
    final bool isReplacing = _savedBytes != null;

    final shouldLeave = await showDialog<bool>(
      context: context,
      barrierDismissible: true,
      builder: (ctx) => Dialog(
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(24),
          side: BorderSide(color: borderCol),
        ),
        backgroundColor: surfaceBg,
        surfaceTintColor: Colors.transparent,
        insetPadding: const EdgeInsets.symmetric(horizontal: 20, vertical: 24),
        child: Padding(
          padding: const EdgeInsets.all(22),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.all(10),
                    decoration: BoxDecoration(
                      color: badgeBg,
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(
                        color: isDark ? AppColors.brand700 : AppColors.brand100,
                      ),
                    ),
                    child: Icon(
                      Icons.warning_amber_rounded,
                      color: badgeIconCol,
                      size: 24,
                    ),
                  ),
                  const SizedBox(width: 14),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'Unsaved Signature',
                          style: TextStyle(
                            fontSize: 17,
                            fontWeight: FontWeight.w800,
                            color: titleCol,
                            letterSpacing: 0.15,
                          ),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          'Changes have not been saved yet',
                          style: TextStyle(
                            fontSize: 12,
                            fontWeight: FontWeight.w500,
                            color: subCol,
                          ),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(
                  color: sunkenBg,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: borderCol),
                ),
                child: Text(
                  isReplacing
                      ? 'You have uploaded a replacement signature, but you have not saved it yet. Leaving now will discard this preview and keep your previous signature.'
                      : 'You have uploaded a signature preview, but you have not saved it yet. Leaving now will discard it and it will not appear on report cards.',
                  style: TextStyle(
                    fontSize: 13,
                    color: bodyCol,
                    height: 1.45,
                    fontWeight: FontWeight.w500,
                  ),
                ),
              ),
              const SizedBox(height: 20),
              Row(
                children: [
                  Expanded(
                    child: SizedBox(
                      height: 44,
                      child: OutlinedButton(
                        onPressed: () => Navigator.pop(ctx, true),
                        style: OutlinedButton.styleFrom(
                          foregroundColor: isDark ? AppColors.darkTextSecondary : AppColors.textSecondary,
                          side: BorderSide(
                            color: isDark ? const Color(0xFF475569) : AppColors.borderStrong,
                          ),
                          shape: RoundedRectangleBorder(
                            borderRadius: BorderRadius.circular(12),
                          ),
                        ),
                        child: const Text(
                          'Discard & Leave',
                          textAlign: TextAlign.center,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
                        ),
                      ),
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: SizedBox(
                      height: 44,
                      child: ElevatedButton(
                        onPressed: () => Navigator.pop(ctx, false),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: colorScheme.primary,
                          foregroundColor: colorScheme.onPrimary,
                          elevation: 0,
                          shape: RoundedRectangleBorder(
                            borderRadius: BorderRadius.circular(12),
                          ),
                        ),
                        child: const Text(
                          'Stay & Save',
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
                        ),
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );

    if (shouldLeave == true && mounted) {
      setState(() => _allowDiscardPop = true);
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) {
          Navigator.of(context).pop();
        }
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final bool hasPending = _pendingPreviewBytes != null;
    final bool hasSaved = _savedBytes != null;
    final Uint8List? activePreviewBytes = hasPending ? _pendingPreviewBytes : _savedBytes;
    final bool isBusy = _extracting || _saving || _removing;

    return PopScope(
      canPop: _allowDiscardPop || (!hasPending && !_saving),
      onPopInvokedWithResult: (didPop, result) {
        if (didPop) return;
        _confirmUnsavedSignatureOnExit();
      },
      child: Scaffold(
      backgroundColor: isDark ? const Color(0xFF0F172A) : const Color(0xFFFAF9F6),
      appBar: AppBar(
        title: Text(
          'Upload Signature',
          style: TextStyle(
            fontWeight: FontWeight.w900,
            fontSize: 18,
            color: isDark ? Colors.white : const Color(0xFF0F172A),
          ),
        ),
        leading: IconButton(
          icon: Icon(
            Icons.arrow_back_ios_new_rounded,
            size: 18,
            color: isDark ? Colors.white : const Color(0xFF1E293B),
          ),
          onPressed: () => Navigator.maybePop(context),
        ),
        backgroundColor: isDark ? const Color(0xFF1E293B) : Colors.white,
        elevation: 0.5,
        scrolledUnderElevation: 0,
      ),
      body: SafeArea(
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : SingleChildScrollView(
                physics: const BouncingScrollPhysics(),
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    // Role & mapping banner
                    Container(
                      padding: const EdgeInsets.all(14),
                      decoration: BoxDecoration(
                        color: isDark ? const Color(0xFF1E293B) : Colors.white,
                        borderRadius: BorderRadius.circular(16),
                        border: Border.all(
                          color: isDark ? const Color(0xFF334155) : const Color(0xFFE2E8F0),
                        ),
                      ),
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Container(
                            padding: const EdgeInsets.all(9),
                            decoration: BoxDecoration(
                              color: const Color(0xFFE0F2FE),
                              borderRadius: BorderRadius.circular(12),
                            ),
                            child: const Icon(
                              Icons.draw_rounded,
                              color: Color(0xFF0284C7),
                              size: 20,
                            ),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  _isPrincipal
                                      ? 'Principal Signature & Stamp'
                                      : 'Class Teacher Signature',
                                  style: TextStyle(
                                    fontSize: 14,
                                    fontWeight: FontWeight.w800,
                                    color: isDark ? Colors.white : const Color(0xFF0F172A),
                                  ),
                                ),
                                const SizedBox(height: 4),
                                Text(
                                  _isPrincipal
                                      ? 'Your approved transparent signature will automatically appear in the Principal Signature & Stamp section on all class report cards across your school.'
                                      : 'Your approved transparent signature will automatically appear in the Class Teacher Signature section on report cards of classes assigned to you.',
                                  style: TextStyle(
                                    fontSize: 12,
                                    height: 1.4,
                                    color: isDark ? const Color(0xFF94A3B8) : const Color(0xFF64748B),
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ),

                    const SizedBox(height: 16),

                    // Error banner if extraction/save failed
                    if (_errorMessage != null && _errorMessage!.isNotEmpty) ...[
                      Container(
                        padding: const EdgeInsets.all(12),
                        decoration: BoxDecoration(
                          color: const Color(0xFFFEF2F2),
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(color: const Color(0xFFFECACA)),
                        ),
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const Icon(Icons.error_outline_rounded, color: Color(0xFFDC2626), size: 18),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Text(
                                _errorMessage!,
                                style: const TextStyle(
                                  fontSize: 12.5,
                                  fontWeight: FontWeight.w600,
                                  color: Color(0xFF991B1B),
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 14),
                    ],

                    // Extracted / Saved Signature Preview Card
                    Container(
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: isDark ? const Color(0xFF1E293B) : Colors.white,
                        borderRadius: BorderRadius.circular(20),
                        border: Border.all(
                          color: hasPending
                              ? const Color(0xFFF59E0B)
                              : (isDark ? const Color(0xFF334155) : const Color(0xFFE2E8F0)),
                          width: hasPending ? 1.5 : 1,
                        ),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            mainAxisAlignment: MainAxisAlignment.spaceBetween,
                            children: [
                              Text(
                                hasPending
                                    ? 'Extracted Signature Preview'
                                    : (hasSaved ? 'Saved Signature' : 'Signature Preview'),
                                style: TextStyle(
                                  fontSize: 14,
                                  fontWeight: FontWeight.w800,
                                  color: isDark ? Colors.white : const Color(0xFF0F172A),
                                ),
                              ),
                              if (hasPending || hasSaved)
                                Container(
                                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                                  decoration: BoxDecoration(
                                    color: hasPending ? const Color(0xFFFEF3C7) : const Color(0xFFDCFCE7),
                                    borderRadius: BorderRadius.circular(8),
                                    border: Border.all(
                                      color: hasPending ? const Color(0xFFFCD34D) : const Color(0xFF86EFAC),
                                    ),
                                  ),
                                  child: Text(
                                    hasPending ? 'Review Before Saving' : 'Active PNG',
                                    style: TextStyle(
                                      fontSize: 11,
                                      fontWeight: FontWeight.w800,
                                      color: hasPending ? const Color(0xFFB45309) : const Color(0xFF15803D),
                                    ),
                                  ),
                                ),
                            ],
                          ),
                          const SizedBox(height: 12),
                          ClipRRect(
                            borderRadius: BorderRadius.circular(14),
                            child: Container(
                              height: 180,
                              width: double.infinity,
                              decoration: BoxDecoration(
                                border: Border.all(
                                  color: isDark ? const Color(0xFF334155) : const Color(0xFFE2E8F0),
                                ),
                                borderRadius: BorderRadius.circular(14),
                              ),
                              child: Stack(
                                children: [
                                  Positioned.fill(
                                    child: CustomPaint(
                                      painter: _CheckerboardPainter(isDark: isDark),
                                    ),
                                  ),
                                  if (_extracting)
                                    const Center(
                                      child: Column(
                                        mainAxisSize: MainAxisSize.min,
                                        children: [
                                          CircularProgressIndicator(),
                                          SizedBox(height: 10),
                                          Text(
                                            'Removing paper background...',
                                            style: TextStyle(
                                              fontSize: 12.5,
                                              fontWeight: FontWeight.w700,
                                            ),
                                          ),
                                        ],
                                      ),
                                    )
                                  else if (activePreviewBytes != null)
                                    Center(
                                      child: Padding(
                                        padding: const EdgeInsets.all(16),
                                        child: Image.memory(
                                          activePreviewBytes,
                                          fit: BoxFit.contain,
                                        ),
                                      ),
                                    )
                                  else
                                    Center(
                                      child: Padding(
                                        padding: const EdgeInsets.symmetric(horizontal: 20),
                                        child: Column(
                                          mainAxisSize: MainAxisSize.min,
                                          children: [
                                            Icon(
                                              Icons.gesture_rounded,
                                              size: 38,
                                              color: isDark ? const Color(0xFF64748B) : const Color(0xFF94A3B8),
                                            ),
                                            const SizedBox(height: 8),
                                            Text(
                                              'No signature uploaded yet',
                                              style: TextStyle(
                                                fontSize: 13.5,
                                                fontWeight: FontWeight.w700,
                                                color: isDark ? const Color(0xFFCBD5E1) : const Color(0xFF475569),
                                              ),
                                            ),
                                            const SizedBox(height: 4),
                                            Text(
                                              'Only your extracted transparent signature is stored — never the paper photo.',
                                              textAlign: TextAlign.center,
                                              style: TextStyle(
                                                fontSize: 11.5,
                                                color: isDark ? const Color(0xFF94A3B8) : const Color(0xFF64748B),
                                              ),
                                            ),
                                          ],
                                        ),
                                      ),
                                    ),
                                ],
                              ),
                            ),
                          ),
                          const SizedBox(height: 12),
                          Text(
                            'Tip: Sign with a dark blue or black pen on plain white paper under good lighting, then review the transparent cutout above before saving.',
                            style: TextStyle(
                              fontSize: 11.5,
                              height: 1.35,
                              color: isDark ? const Color(0xFF94A3B8) : const Color(0xFF64748B),
                            ),
                          ),
                        ],
                      ),
                    ),

                    const SizedBox(height: 18),

                    // Action buttons
                    if (hasPending) ...[
                      ElevatedButton.icon(
                        onPressed: isBusy ? null : _savePendingSignature,
                        icon: _saving
                            ? const SizedBox(
                                width: 18,
                                height: 18,
                                child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                              )
                            : const Icon(Icons.check_circle_outline_rounded, size: 19),
                        label: Text(
                          _saving ? 'Saving Signature...' : 'Save Signature',
                          style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14.5),
                        ),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: const Color(0xFF0F766E),
                          foregroundColor: Colors.white,
                          padding: const EdgeInsets.symmetric(vertical: 14),
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                          elevation: 0,
                        ),
                      ),
                      const SizedBox(height: 10),
                      OutlinedButton.icon(
                        onPressed: isBusy ? null : _pickAndExtractSignature,
                        icon: const Icon(Icons.refresh_rounded, size: 18),
                        label: const Text(
                          'Replace Photo',
                          style: TextStyle(fontWeight: FontWeight.w700),
                        ),
                        style: OutlinedButton.styleFrom(
                          padding: const EdgeInsets.symmetric(vertical: 13),
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        ),
                      ),
                      const SizedBox(height: 8),
                      TextButton(
                        onPressed: isBusy ? null : _discardPendingPreview,
                        child: const Text(
                          'Cancel Preview',
                          style: TextStyle(fontWeight: FontWeight.w700),
                        ),
                      ),
                    ] else ...[
                      ElevatedButton.icon(
                        onPressed: isBusy ? null : _pickAndExtractSignature,
                        icon: const Icon(Icons.upload_file_rounded, size: 19),
                        label: Text(
                          hasSaved ? 'Replace Signature' : 'Upload Signature Photo',
                          style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14.5),
                        ),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: const Color(0xFF0284C7),
                          foregroundColor: Colors.white,
                          padding: const EdgeInsets.symmetric(vertical: 14),
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                          elevation: 0,
                        ),
                      ),
                      if (hasSaved) ...[
                        const SizedBox(height: 10),
                        OutlinedButton.icon(
                          onPressed: isBusy ? null : _confirmAndRemoveSignature,
                          icon: _removing
                              ? const SizedBox(
                                  width: 16,
                                  height: 16,
                                  child: CircularProgressIndicator(strokeWidth: 2),
                                )
                              : const Icon(Icons.delete_outline_rounded, size: 18, color: Color(0xFFDC2626)),
                          label: Text(
                            _removing ? 'Removing...' : 'Remove Signature',
                            style: const TextStyle(
                              fontWeight: FontWeight.w700,
                              color: Color(0xFFDC2626),
                            ),
                          ),
                          style: OutlinedButton.styleFrom(
                            padding: const EdgeInsets.symmetric(vertical: 13),
                            side: const BorderSide(color: Color(0xFFFECACA)),
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                          ),
                        ),
                      ],
                    ],
                  ],
                ),
              ),
      ),
    ),
    );
  }
}

class _CheckerboardPainter extends CustomPainter {
  final bool isDark;

  const _CheckerboardPainter({required this.isDark});

  @override
  void paint(Canvas canvas, Size size) {
    const double cell = 12;
    final Paint lightPaint = Paint()
      ..color = isDark ? const Color(0xFF1E293B) : const Color(0xFFFFFFFF);
    final Paint darkPaint = Paint()
      ..color = isDark ? const Color(0xFF283548) : const Color(0xFFF1F5F9);

    final int cols = (size.width / cell).ceil();
    final int rows = (size.height / cell).ceil();
    for (int r = 0; r < rows; r++) {
      for (int c = 0; c < cols; c++) {
        final Paint p = ((r + c) % 2 == 0) ? lightPaint : darkPaint;
        canvas.drawRect(
          Rect.fromLTWH(c * cell, r * cell, cell, cell),
          p,
        );
      }
    }
  }

  @override
  bool shouldRepaint(covariant _CheckerboardPainter oldDelegate) =>
      oldDelegate.isDark != isDark;
}
