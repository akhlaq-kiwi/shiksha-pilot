import 'dart:typed_data';
import 'package:flutter/material.dart';
import 'package:school_hub/services/http_service.dart' as http;
import 'package:printing/printing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config.dart';

class AttachmentGalleryScreen extends StatefulWidget {
  final List<dynamic> attachments;
  final int initialIndex;
  final String baseUrl;

  const AttachmentGalleryScreen({
    Key? key,
    required this.attachments,
    this.initialIndex = 0,
    required this.baseUrl,
  }) : super(key: key);

  @override
  State<AttachmentGalleryScreen> createState() => _AttachmentGalleryScreenState();
}

class _AttachmentGalleryScreenState extends State<AttachmentGalleryScreen> {
  late PageController _pageController;
  late int _currentIndex;
  final Map<int, Uint8List> _loadedImageBytes = {};
  final Map<int, bool> _loadingStates = {};
  final Map<int, String?> _errorStates = {};

  @override
  void initState() {
    super.initState();
    _currentIndex = widget.initialIndex;
    _pageController = PageController(initialPage: widget.initialIndex);
    _loadImageForIndex(widget.initialIndex);
  }

  @override
  void dispose() {
    _pageController.dispose();
    super.dispose();
  }

  Future<List<Uri>> _buildCandidateUris(String rawPath, String cleanBaseUrl) async {
    final trimmed = rawPath.trim();
    if (trimmed.isEmpty) return [];

    final List<Uri> candidates = [];
    void addCandidate(String urlStr) {
      final parsed = Uri.tryParse(urlStr);
      if (parsed != null && !candidates.any((u) => u.toString() == parsed.toString())) {
        candidates.add(parsed);
      }
    }

    if (trimmed.startsWith('http://') || trimmed.startsWith('https://')) {
      addCandidate(trimmed);
    } else {
      final cleanRawPath = trimmed.startsWith('/') ? trimmed : '/$trimmed';
      if (cleanBaseUrl.isNotEmpty) {
        addCandidate('$cleanBaseUrl$cleanRawPath');
        if (cleanRawPath.contains('/uploads/homework/')) {
          addCandidate('$cleanBaseUrl${cleanRawPath.replaceFirst('/uploads/homework/', '/uploads/')}');
        } else if (cleanRawPath.contains('/uploads/')) {
          addCandidate('$cleanBaseUrl${cleanRawPath.replaceFirst('/uploads/', '/uploads/homework/')}');
        }
      }
    }

    if (cleanBaseUrl.isNotEmpty) {
      final proxyUri = Uri.parse('$cleanBaseUrl/api/common/media').replace(
        queryParameters: {'url': trimmed},
      );
      addCandidate(proxyUri.toString());
    }

    if (!trimmed.startsWith('http') && cleanBaseUrl.startsWith('https://')) {
      final cleanRawPath = trimmed.startsWith('/') ? trimmed : '/$trimmed';
      final httpBaseUrl = cleanBaseUrl.replaceFirst('https://', 'http://');
      addCandidate('$httpBaseUrl$cleanRawPath');
    }

    return candidates;
  }

  Future<Uint8List> _fetchAttachmentBytes(String rawPath, String acceptHeader, {String failureLabel = 'Failed to load file'}) async {
    final prefs = await SharedPreferences.getInstance();
    String activeBaseUrl = widget.baseUrl.trim();
    if (activeBaseUrl.isEmpty || !activeBaseUrl.startsWith('http')) {
      activeBaseUrl = resolveBaseUrlFrom(prefs);
    }
    final cleanBaseUrl = activeBaseUrl.replaceAll(RegExp(r'/$'), '');
    final backendUri = Uri.tryParse(cleanBaseUrl);
    final candidateUris = await _buildCandidateUris(rawPath, cleanBaseUrl);

    if (candidateUris.isEmpty) {
      throw Exception('$failureLabel (empty URL)');
    }

    final token = prefs.getString('token') ?? prefs.getString('auth_token') ?? '';
    Object? lastError;

    for (final uri in candidateUris) {
      final isBackendHost = backendUri != null && uri.host.isNotEmpty && uri.host == backendUri.host;
      final headers = <String, String>{
        'User-Agent': 'Mozilla/5.0 (Linux; Android 10; Mobile)',
        'Accept': acceptHeader,
        // Never send app Bearer token to external hosts like S3; S3 rejects non-AWS Authorization headers with HTTP 403.
        if (token.isNotEmpty && isBackendHost) 'Authorization': 'Bearer $token',
      };

      try {
        final response = await http.getRaw(uri, headers: headers);
        final contentType = (response.headers['content-type'] ?? '').toLowerCase();
        if (response.statusCode == 200 && response.bodyBytes.isNotEmpty && !contentType.startsWith('text/html')) {
          return response.bodyBytes;
        }
        lastError = Exception('$failureLabel (HTTP ${response.statusCode})');
      } catch (e) {
        lastError = e;
      }
    }

    if (lastError is Exception) {
      throw lastError;
    }
    throw Exception(failureLabel);
  }

  Future<void> _loadImageForIndex(int index) async {
    if (index < 0 || index >= widget.attachments.length) return;
    if (_loadedImageBytes.containsKey(index) || _loadingStates[index] == true) return;

    final att = Map<String, dynamic>.from(widget.attachments[index]);
    final rawPath = (att['file_path'] ?? att['path'] ?? '').toString();
    final name = (att['file_name'] ?? att['category'] ?? 'File').toString();
    final type = (att['file_type'] ?? '').toString();
    final isPdf = type == 'pdf' || name.toLowerCase().endsWith('.pdf') || rawPath.toLowerCase().endsWith('.pdf');
    if (isPdf) return;

    setState(() {
      _loadingStates[index] = true;
      _errorStates[index] = null;
    });

    try {
      final bytes = await _fetchAttachmentBytes(
        rawPath,
        'image/*,*/*',
        failureLabel: 'Unable to load image',
      );
      if (mounted) {
        setState(() {
          _loadedImageBytes[index] = bytes;
          _loadingStates[index] = false;
        });
      }
    } catch (e) {
      final errMsg = http.isNetworkError(e)
          ? http.kNetworkErrorMessage
          : http.formatErrorMessage(e, fallback: 'Unable to load image');
      if (mounted) {
        setState(() {
          _loadingStates[index] = false;
          _errorStates[index] = errMsg;
        });
      }
    }
  }

  Future<void> _openPdf(String rawPath, String filename) async {
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(
        content: Text('Opening PDF...'),
        behavior: SnackBarBehavior.floating,
        duration: Duration(seconds: 1),
      ),
    );

    try {
      final pdfData = await _fetchAttachmentBytes(
        rawPath,
        'application/pdf,*/*',
        failureLabel: 'Failed to load PDF document from server',
      );
      if (mounted) {
        Navigator.push(
          context,
          MaterialPageRoute(
            builder: (context) => PdfViewerScreen(
              pdfBytes: pdfData,
              title: filename,
            ),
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
                  : 'Unable to open PDF: ${http.formatErrorMessage(e)}',
            ),
            behavior: SnackBarBehavior.floating,
            backgroundColor: Colors.red.shade700,
          ),
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    if (widget.attachments.isEmpty) {
      return Scaffold(
        backgroundColor: Colors.black,
        appBar: AppBar(backgroundColor: Colors.black, foregroundColor: Colors.white),
        body: const Center(
          child: Text('No attachments found', style: TextStyle(color: Colors.white)),
        ),
      );
    }

    final currentAtt = Map<String, dynamic>.from(widget.attachments[_currentIndex]);
    final currentCat = currentAtt['category']?.toString();
    final currentNameRaw = (currentAtt['file_name'] ?? currentCat ?? 'Attachment').toString();
    final String currentName = (currentCat != null && currentCat.isNotEmpty && !currentNameRaw.toLowerCase().contains(currentCat.toLowerCase()))
        ? '$currentCat - $currentNameRaw'
        : currentNameRaw;

    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        backgroundColor: Colors.black,
        foregroundColor: Colors.white,
        elevation: 0,
        title: Text(
          currentName,
          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.bold),
          overflow: TextOverflow.ellipsis,
        ),
        actions: [
          Padding(
            padding: const EdgeInsets.only(right: 16),
            child: Center(
              child: Text(
                '${_currentIndex + 1} / ${widget.attachments.length}',
                style: const TextStyle(color: Colors.white70, fontSize: 14),
              ),
            ),
          ),
        ],
      ),
      body: PageView.builder(
        controller: _pageController,
        itemCount: widget.attachments.length,
        onPageChanged: (index) {
          setState(() {
            _currentIndex = index;
          });
          _loadImageForIndex(index);
        },
        itemBuilder: (context, index) {
          final att = Map<String, dynamic>.from(widget.attachments[index]);
          final rawPath = (att['file_path'] ?? att['path'] ?? '').toString();
          final name = (att['file_name'] ?? att['category'] ?? 'File').toString();
          final type = (att['file_type'] ?? '').toString();

          final cleanBaseUrl = widget.baseUrl.replaceAll(RegExp(r'/$'), '');
          final cleanRawPath = rawPath.startsWith('/') ? rawPath : '/$rawPath';
          final fullUrl = rawPath.startsWith('http') ? rawPath : '$cleanBaseUrl$cleanRawPath';
          final isPdf = type == 'pdf' || name.toLowerCase().endsWith('.pdf') || rawPath.toLowerCase().endsWith('.pdf');

          if (isPdf) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Icon(Icons.picture_as_pdf_rounded, size: 80, color: Colors.red.shade400),
                    const SizedBox(height: 16),
                    Text(
                      name,
                      style: const TextStyle(color: Colors.white, fontSize: 16, fontWeight: FontWeight.bold),
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: 24),
                    ElevatedButton.icon(
                      onPressed: () => _openPdf(rawPath, name),
                      icon: const Icon(Icons.file_open_rounded),
                      label: const Text('Open PDF Document'),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: Colors.indigo,
                        foregroundColor: Colors.white,
                        padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 12),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ],
                ),
              ),
            );
          }

          final isLoading = _loadingStates[index] ?? false;
          final error = _errorStates[index];
          final bytes = _loadedImageBytes[index];

          if (isLoading) {
            return const Center(
              child: CircularProgressIndicator(color: Colors.white),
            );
          }

          if (error != null || bytes == null) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 24),
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    const Icon(Icons.broken_image_rounded, size: 64, color: Colors.white54),
                    const SizedBox(height: 12),
                    Text(
                      'Unable to load image: $name',
                      style: const TextStyle(color: Colors.white, fontSize: 14, fontWeight: FontWeight.bold),
                      textAlign: TextAlign.center,
                    ),
                    if (error != null) ...[
                      const SizedBox(height: 6),
                      Text(
                        error,
                        style: const TextStyle(color: Colors.redAccent, fontSize: 12),
                        textAlign: TextAlign.center,
                      ),
                    ],
                    const SizedBox(height: 8),
                    Text(
                      'URL: $fullUrl',
                      style: const TextStyle(color: Colors.white38, fontSize: 11),
                      textAlign: TextAlign.center,
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                    ),
                    const SizedBox(height: 20),
                    OutlinedButton.icon(
                      onPressed: () {
                        _loadImageForIndex(index);
                      },
                      icon: const Icon(Icons.refresh_rounded, color: Colors.white70, size: 18),
                      label: const Text('Retry', style: TextStyle(color: Colors.white70)),
                      style: OutlinedButton.styleFrom(
                        side: const BorderSide(color: Colors.white38),
                      ),
                    ),
                  ],
                ),
              ),
            );
          }

          return Center(
            child: InteractiveViewer(
              maxScale: 4.0,
              child: Image.memory(
                bytes,
                fit: BoxFit.contain,
              ),
            ),
          );
        },
      ),
    );
  }
}

class PdfViewerScreen extends StatelessWidget {
  final Uint8List pdfBytes;
  final String title;

  const PdfViewerScreen({
    Key? key,
    required this.pdfBytes,
    required this.title,
  }) : super(key: key);

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        title: Text(
          title,
          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.bold),
          overflow: TextOverflow.ellipsis,
        ),
        backgroundColor: Colors.black,
        foregroundColor: Colors.white,
        elevation: 0,
      ),
      body: PdfPreview(
        build: (format) => pdfBytes,
        allowPrinting: true,
        allowSharing: true,
        canChangeOrientation: false,
        canChangePageFormat: false,
        maxPageWidth: 700,
        pdfFileName: title,
      ),
    );
  }
}
