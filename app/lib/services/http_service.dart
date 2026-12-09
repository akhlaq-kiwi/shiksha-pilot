import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:flutter/material.dart';
import 'package:school_hub/main.dart';

export 'package:http/http.dart' hide get, post, put, delete;

const String kNetworkErrorMessage = 'Please check your internet connection and try again.';
const String kServerUnavailableMessage = 'Server is temporarily unavailable. Please try again in a moment.';

class AppServerException implements Exception {
  final String message;
  final int? statusCode;
  final Object? cause;

  const AppServerException(
    this.message, {
    this.statusCode,
    this.cause,
  });

  @override
  String toString() => message;
}

class AppNetworkException implements SocketException {
  @override
  final String message;
  @override
  final OSError? osError;
  @override
  final InternetAddress? address;
  @override
  final int? port;
  final bool isTimeout;
  final Object? cause;

  const AppNetworkException(
    this.message, {
    this.osError,
    this.address,
    this.port,
    this.isTimeout = false,
    this.cause,
  });

  @override
  String toString() => message;
}

bool isNetworkError(Object? error) {
  if (error == null || error is AppServerException) return false;
  if (error is AppNetworkException ||
      error is SocketException ||
      error is http.ClientException ||
      error is HandshakeException ||
      error is HttpException ||
      error is TlsException ||
      error is TimeoutException) {
    return true;
  }

  final lower = error.toString().toLowerCase();
  return lower.contains('socketexception') ||
      lower.contains('clientexception') ||
      lower.contains('handshakeexception') ||
      lower.contains('httpexception') ||
      lower.contains('connection reset') ||
      lower.contains('connection closed') ||
      lower.contains('connection refused') ||
      lower.contains('connection aborted') ||
      lower.contains('broken pipe') ||
      lower.contains('failed host lookup') ||
      lower.contains('network is unreachable') ||
      lower.contains('software caused connection abort') ||
      lower.contains('timed out') ||
      lower.contains('connection timeout') ||
      lower.contains('future not completed') ||
      lower.contains('please check your internet connection and try again') ||
      lower.contains('connection failed on all available network interfaces');
}

bool _expectsHtmlResponse(Uri url, Map<String, String>? headers) {
  final accept = (headers?['Accept'] ?? headers?['accept'] ?? '').toLowerCase();
  return accept.contains('text/html') || url.path.contains('print-html');
}

bool _isHtmlPayload(String body) {
  final trimmed = body.trimLeft().toLowerCase();
  return trimmed.startsWith('<!doctype html') || trimmed.startsWith('<html');
}

bool _isTransientBadResponse(
  http.Response response,
  Uri url,
  Map<String, String>? headers,
) {
  if (response.statusCode == 429 ||
      response.statusCode == 502 ||
      response.statusCode == 503 ||
      response.statusCode == 504) {
    return true;
  }
  final expectsHtml = _expectsHtmlResponse(url, headers);
  if (!expectsHtml && _isHtmlPayload(response.body)) {
    return true;
  }
  if (response.statusCode >= 500 && response.body.trim().isEmpty) {
    return true;
  }
  return false;
}

void _ensureValidApiResponse(
  http.Response response,
  Uri url,
  Map<String, String>? headers,
) {
  final expectsHtml = _expectsHtmlResponse(url, headers);
  final trimmed = response.body.trimLeft();
  if (!expectsHtml && _isHtmlPayload(trimmed)) {
    throw AppServerException(
      kServerUnavailableMessage,
      statusCode: response.statusCode,
    );
  }
  if (response.statusCode == 429) {
    throw const AppServerException(
      'Too many requests. Please wait a moment and try again.',
      statusCode: 429,
    );
  }
  if (response.statusCode == 502 ||
      response.statusCode == 503 ||
      response.statusCode == 504 ||
      (response.statusCode >= 500 && trimmed.isEmpty)) {
    throw AppServerException(
      kServerUnavailableMessage,
      statusCode: response.statusCode,
    );
  }
  if (!expectsHtml &&
      response.statusCode >= 500 &&
      !trimmed.startsWith('{') &&
      !trimmed.startsWith('[')) {
    throw AppServerException(
      kServerUnavailableMessage,
      statusCode: response.statusCode,
    );
  }
}

dynamic decodeJson(
  http.Response response, {
  String fallbackError = kServerUnavailableMessage,
}) {
  final trimmed = response.body.trimLeft();
  if (trimmed.isEmpty || _isHtmlPayload(trimmed)) {
    throw AppServerException(fallbackError, statusCode: response.statusCode);
  }
  try {
    return json.decode(response.body);
  } on FormatException catch (e) {
    throw AppServerException(
      fallbackError,
      statusCode: response.statusCode,
      cause: e,
    );
  }
}

String extractErrorMessage(
  http.Response response, {
  String fallback = 'Something went wrong. Please try again.',
}) {
  final trimmed = response.body.trimLeft();
  if (trimmed.isEmpty || _isHtmlPayload(trimmed)) {
    return kServerUnavailableMessage;
  }
  try {
    final decoded = json.decode(response.body);
    if (decoded is Map) {
      final msg = (decoded['message'] ?? decoded['error'] ?? '').toString().trim();
      if (msg.isNotEmpty) return msg;
    }
  } catch (_) {}
  if (response.statusCode >= 500) {
    return kServerUnavailableMessage;
  }
  return fallback;
}

String formatErrorMessage(
  Object error, {
  String fallback = 'Something went wrong. Please try again.',
}) {
  if (error is AppServerException) {
    return error.message;
  }
  if (isNetworkError(error)) {
    return kNetworkErrorMessage;
  }
  if (error is FormatException) {
    return kServerUnavailableMessage;
  }
  final cleaned = error
      .toString()
      .replaceFirst(RegExp(r'^[A-Za-z0-9_]*Exception:\s*'), '')
      .trim();
  final lower = cleaned.toLowerCase();
  if (lower.contains('unexpected end of input') ||
      lower.contains('unexpected character') ||
      lower.contains('<!doctype html') ||
      lower.contains('<html')) {
    return kServerUnavailableMessage;
  }
  return cleaned.isNotEmpty ? cleaned : fallback;
}

http.Client _sharedClient = http.Client();

bool _isTransientSocketError(Object error) {
  return error is http.ClientException ||
      error is SocketException ||
      error is HandshakeException ||
      error is HttpException ||
      error is TlsException;
}

const String _kUsbBaseUrl = 'http://127.0.0.1:8000';
const String _kWifiBaseUrl = 'http://10.83.63.71:8000';

String? _inMemoryWorkingBase;
String? get activeLocalBaseUrl => _inMemoryWorkingBase;

bool _isProductionOrQaUri(Uri uri) => uri.origin.contains('shikshapilot.com');

bool _isLocalLanHost(String hostOrUrl) =>
    hostOrUrl.contains('10.') || hostOrUrl.contains('192.168.') || hostOrUrl.contains('172.');

bool _isLocalDevUri(Uri uri) {
  if (_isProductionOrQaUri(uri)) return false;
  final host = uri.host.toLowerCase();
  return host == '127.0.0.1' ||
      host == 'localhost' ||
      _isLocalLanHost(host) ||
      uri.origin == _kWifiBaseUrl;
}

Uri _rewriteUriBase(Uri originalUrl, String base) {
  final pathAndQuery = originalUrl.hasQuery
      ? '${originalUrl.path}?${originalUrl.query}'
      : originalUrl.path;
  return Uri.parse('$base$pathAndQuery');
}

Future<List<String>> _resolveCandidateBaseUrls(Uri originalUrl) async {
  final origin = originalUrl.origin;
  if (_isProductionOrQaUri(originalUrl)) {
    return [origin];
  }

  String? savedBase;
  try {
    final prefs = await SharedPreferences.getInstance();
    savedBase = prefs.getString('base_url');
  } catch (_) {}

  final List<String> candidateBaseUrls = [
    if (_inMemoryWorkingBase != null && _inMemoryWorkingBase!.isNotEmpty)
      _inMemoryWorkingBase!,
    _kUsbBaseUrl,
    _kWifiBaseUrl,
    origin,
    if (savedBase != null &&
        savedBase.isNotEmpty &&
        !_isLocalLanHost(savedBase))
      savedBase,
  ];

  final List<String> uniqueBases = [];
  for (final b in candidateBaseUrls) {
    if (!uniqueBases.contains(b) && b.startsWith('http')) {
      uniqueBases.add(b);
    }
  }
  return uniqueBases;
}

class _BufferedMultipartFile {
  final String field;
  final Uint8List bytes;
  final String? filename;
  final dynamic contentType;

  _BufferedMultipartFile({
    required this.field,
    required this.bytes,
    this.filename,
    this.contentType,
  });

  static Future<_BufferedMultipartFile> fromMultipartFile(http.MultipartFile f) async {
    final collected = await f.finalize().toBytes();
    return _BufferedMultipartFile(
      field: f.field,
      bytes: Uint8List.fromList(collected),
      filename: f.filename,
      contentType: f.contentType,
    );
  }

  http.MultipartFile toMultipartFile() {
    return http.MultipartFile.fromBytes(
      field,
      bytes,
      filename: filename,
      contentType: contentType,
    );
  }
}

Future<void> _saveWorkingBaseUrl(String base) async {
  _inMemoryWorkingBase = base;
  try {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('base_url', base);
  } catch (e) {
    debugPrint('Failed to save base_url to prefs: $e');
  }
}

Future<http.Response> _executeWithFallback(
  Uri originalUrl,
  Future<http.Response> Function(Uri targetUri) requestFn, {
  Map<String, String>? requestHeaders,
  bool retryOnTransientFailure = false,
}) async {
  final bool isProductionOrQa = _isProductionOrQaUri(originalUrl);
  final List<String> uniqueBases = await _resolveCandidateBaseUrls(originalUrl);

  Object? lastError;

  for (int baseIndex = 0; baseIndex < uniqueBases.length; baseIndex++) {
    final base = uniqueBases[baseIndex];
    final hasMoreCandidates = baseIndex < uniqueBases.length - 1;
    final targetUri = _rewriteUriBase(originalUrl, base);

    final isLoopback = (base.contains('127.0.0.1') || base.contains('localhost'));
    final isLocalLan = _isLocalLanHost(base);
    final isKnownWorking = (base == _inMemoryWorkingBase);

    final timeoutDuration = isLoopback
        ? (isKnownWorking ? const Duration(seconds: 12) : const Duration(seconds: 3))
        : (isLocalLan && hasMoreCandidates)
            ? const Duration(seconds: 4)
            : isKnownWorking
                ? const Duration(seconds: 15)
                : isLocalLan
                    ? const Duration(seconds: 4)
                    : const Duration(seconds: 20);

    final bool allowRetryForBase = retryOnTransientFailure &&
        !isLoopback &&
        (isProductionOrQa || isKnownWorking || uniqueBases.length == 1);

    final int maxAttempts = allowRetryForBase ? 3 : 1;
    bool didRetryTimeout = false;

    for (int attempt = 1; attempt <= maxAttempts; attempt++) {
      try {
        final response = await requestFn(targetUri).timeout(timeoutDuration);
        if (allowRetryForBase &&
            attempt < maxAttempts &&
            _isTransientBadResponse(response, targetUri, requestHeaders)) {
          debugPrint('HTTP ${response.statusCode} transient/HTML on $targetUri (attempt $attempt/$maxAttempts). Refreshing client and retrying...');
          // Replace shared client without closing it so concurrent Future.wait calls aren't aborted
          _sharedClient = http.Client();
          await Future.delayed(Duration(milliseconds: attempt == 1 ? 450 : 1100));
          continue;
        }

        _checkUnauthorized(response);
        _ensureValidApiResponse(response, targetUri, requestHeaders);

        // Save working base URL for subsequent calls
        _saveWorkingBaseUrl(base);
        return response;
      } catch (e) {
        if (e is AppServerException) {
          rethrow;
        }
        lastError = e;
        debugPrint('HTTP request to $base failed (attempt $attempt/$maxAttempts): $e');

        if (!allowRetryForBase || attempt >= maxAttempts) {
          if (base == _inMemoryWorkingBase && isNetworkError(e)) {
            _inMemoryWorkingBase = null;
          }
          break;
        }

        final lower = e.toString().toLowerCase();
        if (lower.contains('connection refused') && hasMoreCandidates) {
          if (base == _inMemoryWorkingBase) {
            _inMemoryWorkingBase = null;
          }
          break;
        }

        if (e is TimeoutException) {
          if (didRetryTimeout || isLocalLan) {
            if (base == _inMemoryWorkingBase) {
              _inMemoryWorkingBase = null;
            }
            break;
          }
          didRetryTimeout = true;
          await Future.delayed(const Duration(milliseconds: 350));
          continue;
        }

        if (_isTransientSocketError(e) || isNetworkError(e)) {
          _sharedClient = http.Client();
          final delayMs = attempt == 1 ? 300 : 750;
          await Future.delayed(Duration(milliseconds: delayMs));
          continue;
        }

        break;
      }
    }
  }

  // If USB cable was just reconnected and adb reverse took a moment to settle,
  // give loopback one quick second-chance attempt before surfacing a network error.
  if (!isProductionOrQa && retryOnTransientFailure && (_inMemoryWorkingBase == null || _inMemoryWorkingBase == _kUsbBaseUrl)) {
    try {
      await Future.delayed(const Duration(milliseconds: 250));
      final retryUri = _rewriteUriBase(originalUrl, _kUsbBaseUrl);
      final response = await requestFn(retryUri).timeout(const Duration(seconds: 3));
      _checkUnauthorized(response);
      _ensureValidApiResponse(response, retryUri, requestHeaders);
      _saveWorkingBaseUrl(_kUsbBaseUrl);
      return response;
    } catch (e) {
      if (e is AppServerException) {
        rethrow;
      }
      lastError = e;
      _inMemoryWorkingBase = null;
    }
  }

  if (lastError != null && isNetworkError(lastError)) {
    throw AppNetworkException(
      kNetworkErrorMessage,
      isTimeout: lastError is TimeoutException,
      cause: lastError,
    );
  }

  if (lastError != null) {
    throw lastError;
  }

  throw const AppNetworkException(kNetworkErrorMessage);
}

Future<Map<String, String>> _prepareHeaders(Map<String, String>? headers) async {
  final merged = Map<String, String>.from(headers ?? {});
  try {
    final prefs = await SharedPreferences.getInstance();
    final dynamic ayId = prefs.get('selected_academic_year_id');
    if (ayId != null) {
      final strId = ayId.toString().trim();
      if (strId.isNotEmpty && !merged.containsKey('X-Academic-Year-Id')) {
        merged['X-Academic-Year-Id'] = strId;
      }
    }
  } catch (_) {}
  return merged;
}

Future<http.Response> get(Uri url, {Map<String, String>? headers}) async {
  final effectiveHeaders = await _prepareHeaders(headers);
  return _executeWithFallback(
    url,
    (targetUri) => _sharedClient.get(targetUri, headers: effectiveHeaders),
    requestHeaders: effectiveHeaders,
    retryOnTransientFailure: true,
  );
}

/// Direct GET without rewriting external CDN/S3 hosts, while seamlessly
/// falling back between local dev USB and Wi-Fi bases when targeting local dev.
Future<http.Response> getRaw(
  Uri url, {
  Map<String, String>? headers,
  Duration timeout = const Duration(seconds: 25),
}) async {
  final isLocalTarget = _isLocalDevUri(url);
  final List<String> candidateBases = isLocalTarget
      ? await _resolveCandidateBaseUrls(url)
      : [url.origin];

  Object? lastError;

  for (int baseIndex = 0; baseIndex < candidateBases.length; baseIndex++) {
    final base = candidateBases[baseIndex];
    final hasMoreCandidates = baseIndex < candidateBases.length - 1;
    final targetUri = isLocalTarget ? _rewriteUriBase(url, base) : url;
    final isLocalLan = _isLocalLanHost(base);
    final attemptTimeout = (isLocalTarget && hasMoreCandidates && isLocalLan && timeout.inSeconds > 4)
        ? const Duration(seconds: 4)
        : timeout;

    final int maxAttempts = (isLocalTarget && hasMoreCandidates) ? 1 : 3;
    bool didRetryTimeout = false;

    for (int attempt = 1; attempt <= maxAttempts; attempt++) {
      try {
        final response = await _sharedClient.get(targetUri, headers: headers).timeout(attemptTimeout);
        if (attempt < maxAttempts && (response.statusCode == 502 || response.statusCode == 503 || response.statusCode == 504)) {
          await Future.delayed(const Duration(milliseconds: 350));
          continue;
        }
        if (isLocalTarget) {
          _saveWorkingBaseUrl(base);
        }
        return response;
      } catch (e) {
        lastError = e;
        if (attempt >= maxAttempts) {
          if (isLocalTarget && base == _inMemoryWorkingBase && isNetworkError(e)) {
            _inMemoryWorkingBase = null;
          }
          break;
        }
        if (e is TimeoutException) {
          if (didRetryTimeout) break;
          didRetryTimeout = true;
          await Future.delayed(const Duration(milliseconds: 300));
          continue;
        }
        if (_isTransientSocketError(e) || isNetworkError(e)) {
          await Future.delayed(Duration(milliseconds: attempt == 1 ? 250 : 600));
          continue;
        }
        break;
      }
    }
  }

  if (lastError != null && isNetworkError(lastError)) {
    throw AppNetworkException(
      kNetworkErrorMessage,
      isTimeout: lastError is TimeoutException,
      cause: lastError,
    );
  }

  throw lastError ?? const AppNetworkException(kNetworkErrorMessage);
}

Future<http.Response> post(
  Uri url, {
  Map<String, String>? headers,
  Object? body,
  Object? encoding,
  bool retryOnTransientFailure = false,
}) async {
  final effectiveHeaders = await _prepareHeaders(headers);
  return _executeWithFallback(
    url,
    (targetUri) => _sharedClient.post(targetUri, headers: effectiveHeaders, body: body, encoding: encoding as Encoding?),
    requestHeaders: effectiveHeaders,
    retryOnTransientFailure: retryOnTransientFailure,
  );
}

Future<http.Response> put(Uri url, {Map<String, String>? headers, Object? body, Object? encoding}) async {
  final effectiveHeaders = await _prepareHeaders(headers);
  return _executeWithFallback(
    url,
    (targetUri) => _sharedClient.put(targetUri, headers: effectiveHeaders, body: body, encoding: encoding as Encoding?),
    requestHeaders: effectiveHeaders,
  );
}

Future<http.Response> delete(Uri url, {Map<String, String>? headers, Object? body, Object? encoding}) async {
  final effectiveHeaders = await _prepareHeaders(headers);
  return _executeWithFallback(
    url,
    (targetUri) => _sharedClient.delete(targetUri, headers: effectiveHeaders, body: body, encoding: encoding as Encoding?),
    requestHeaders: effectiveHeaders,
  );
}

Future<http.Response> sendMultipart(
  http.MultipartRequest request, {
  Duration timeout = const Duration(seconds: 60),
}) async {
  final effectiveHeaders = await _prepareHeaders(request.headers);
  final List<String> uniqueBases = await _resolveCandidateBaseUrls(request.url);

  if (uniqueBases.length <= 1) {
    request.headers.addAll(effectiveHeaders);
    try {
      final streamedResponse = await _sharedClient.send(request).timeout(timeout);
      final response = await http.Response.fromStream(streamedResponse).timeout(timeout);
      _checkUnauthorized(response);
      _ensureValidApiResponse(response, request.url, effectiveHeaders);
      return response;
    } catch (e) {
      if (e is AppServerException) rethrow;
      if (isNetworkError(e)) {
        throw AppNetworkException(
          kNetworkErrorMessage,
          isTimeout: e is TimeoutException,
          cause: e,
        );
      }
      rethrow;
    }
  }

  final method = request.method;
  final fields = Map<String, String>.from(request.fields);
  final bufferedFiles = <_BufferedMultipartFile>[];
  for (final f in request.files) {
    bufferedFiles.add(await _BufferedMultipartFile.fromMultipartFile(f));
  }

  Object? lastError;

  for (int baseIndex = 0; baseIndex < uniqueBases.length; baseIndex++) {
    final base = uniqueBases[baseIndex];
    final hasMoreCandidates = baseIndex < uniqueBases.length - 1;
    final targetUri = _rewriteUriBase(request.url, base);
    final isLocalLan = _isLocalLanHost(base);
    final isKnownWorking = (base == _inMemoryWorkingBase);
    final attemptTimeout = (!isKnownWorking && hasMoreCandidates && isLocalLan && timeout.inSeconds > 6)
        ? const Duration(seconds: 6)
        : timeout;

    final clonedRequest = http.MultipartRequest(method, targetUri)
      ..headers.addAll(effectiveHeaders)
      ..fields.addAll(fields);
    for (final bf in bufferedFiles) {
      clonedRequest.files.add(bf.toMultipartFile());
    }

    try {
      final streamedResponse = await _sharedClient.send(clonedRequest).timeout(attemptTimeout);
      final response = await http.Response.fromStream(streamedResponse).timeout(timeout);
      _checkUnauthorized(response);
      _ensureValidApiResponse(response, targetUri, effectiveHeaders);
      _saveWorkingBaseUrl(base);
      return response;
    } catch (e) {
      if (e is AppServerException) rethrow;
      lastError = e;
      debugPrint('Multipart request to $base failed: $e');
      if (base == _inMemoryWorkingBase && isNetworkError(e)) {
        _inMemoryWorkingBase = null;
      }
      if (!hasMoreCandidates || !isNetworkError(e)) {
        break;
      }
    }
  }

  if (lastError != null && isNetworkError(lastError)) {
    throw AppNetworkException(
      kNetworkErrorMessage,
      isTimeout: lastError is TimeoutException,
      cause: lastError,
    );
  }
  if (lastError != null) {
    throw lastError;
  }
  throw const AppNetworkException(kNetworkErrorMessage);
}

bool _isRedirectingToLogin = false;
DateTime? _suppressUnauthorizedRedirectUntil;

/// Suppresses global 401 -> LoginScreen redirects briefly during intentional
/// transitions (such as password change or explicit logout) so concurrent or
/// late in-flight responses cannot cause flicker or overwrite Sign In state.
void suppressUnauthorizedRedirects({
  Duration duration = const Duration(seconds: 30),
}) {
  _suppressUnauthorizedRedirectUntil = DateTime.now().add(duration);
}

/// Re-enables global 401 -> LoginScreen redirects once a fresh sign-in succeeds.
void resetUnauthorizedRedirectState() {
  _isRedirectingToLogin = false;
  _suppressUnauthorizedRedirectUntil = null;
}

bool _isUnauthorizedRedirectSuppressed() {
  final until = _suppressUnauthorizedRedirectUntil;
  return until != null && DateTime.now().isBefore(until);
}

void checkUnauthorized(http.Response response) {
  _checkUnauthorized(response);
}

void _checkUnauthorized(http.Response response) async {
  if (response.statusCode != 401) return;
  if (_isRedirectingToLogin || _isUnauthorizedRedirectSuppressed()) return;

  _isRedirectingToLogin = true;
  try {
    final prefs = await SharedPreferences.getInstance();
    if (_isUnauthorizedRedirectSuppressed()) return;

    // Skip if session token is already gone (logged out, password changed, or
    // another concurrent 401 already handled the redirect).
    final existingToken = prefs.getString('auth_token') ?? '';
    if (existingToken.isEmpty) return;

    await prefs.remove('auth_token');
    await prefs.remove('user_role');
    await prefs.remove('user_name');
    await prefs.remove('user_photo');
    await prefs.remove('selected_student_id');
    await prefs.remove('selected_student_name');
    await prefs.remove('selected_student_admission_no');

    String errorMsg = 'This account is Inactive';
    try {
      final bodyData = json.decode(response.body);
      if (bodyData is Map &&
          bodyData['message'] != null &&
          bodyData['message'].toString().isNotEmpty) {
        errorMsg = bodyData['message'].toString();
      }
    } catch (_) {}

    // Guard against back-to-back 401s from concurrent requests while pushing LoginScreen.
    suppressUnauthorizedRedirects(duration: const Duration(seconds: 5));

    // Globally redirect to LoginScreen using MaterialApp navigatorKey
    MyApp.navigatorKey.currentState?.pushAndRemoveUntil(
      MaterialPageRoute(
        builder: (context) => LoginScreen(initialErrorMessage: errorMsg),
      ),
      (route) => false,
    );
  } finally {
    _isRedirectingToLogin = false;
  }
}
