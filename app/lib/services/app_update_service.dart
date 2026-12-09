import 'dart:convert';
import 'dart:io' show Platform;

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:http/http.dart' as http;
import 'package:package_info_plus/package_info_plus.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../config.dart';

/// An update the server says this install should take.
class AppUpdateInfo {
  final String latestVersion;
  final int latestBuild;
  final String currentVersion;
  final String updateUrl;
  final String? releaseNotes;
  final bool force;

  const AppUpdateInfo({
    required this.latestVersion,
    required this.latestBuild,
    required this.currentVersion,
    required this.updateUrl,
    required this.releaseNotes,
    required this.force,
  });
}

/// Checks the version Super Admin published (App Version page) against this
/// build, and exposes the result in [pending] for [AppUpdateGate] to show.
///
/// Failures (offline, old server without the endpoint) are silent: an update
/// check must never stop someone using the app.
class AppUpdateService {
  AppUpdateService._();

  static const _channel = MethodChannel('com.shikshapilot.schoolhub/battery');
  static const _dismissedKey = 'app_update_dismissed';
  static const _recheckEvery = Duration(minutes: 15);

  /// An optional update the user tapped "Later" on is not shown again for this long.
  static const remindAfter = Duration(hours: 24);

  static final ValueNotifier<AppUpdateInfo?> pending = ValueNotifier<AppUpdateInfo?>(null);

  static DateTime? _lastCheck;
  static bool _checking = false;
  static bool _guardInstalled = false;

  /// Call once in main() BEFORE runApp. While a forced update is showing it
  /// swallows the back button / back gesture. It must be registered before
  /// the app's own Navigator observer, because Flutter asks observers in
  /// registration order and stops at the first one that handles it.
  static void installBackGuard() {
    if (_guardInstalled) return;
    _guardInstalled = true;
    WidgetsBinding.instance.addObserver(_ForcedUpdateBackGuard());
  }

  static Future<void> check({bool ignoreThrottle = false}) async {
    if (kIsWeb || !Platform.isAndroid || _checking) return;

    // A forced update is re-checked on every resume, so lifting it in the
    // admin panel takes effect straight away.
    final forcedNow = pending.value?.force == true;
    if (!ignoreThrottle &&
        !forcedNow &&
        _lastCheck != null &&
        DateTime.now().difference(_lastCheck!) < _recheckEvery) {
      return;
    }

    _checking = true;
    try {
      final info = await PackageInfo.fromPlatform();
      final prefs = await SharedPreferences.getInstance();
      final baseUrl = resolveBaseUrlFrom(prefs);

      final uri = Uri.parse('$baseUrl/api/app/version').replace(queryParameters: {
        'platform': 'android',
        'version': info.version,
        'build': info.buildNumber,
      });
      final res = await http.get(uri, headers: {'Accept': 'application/json'}).timeout(const Duration(seconds: 10));
      if (res.statusCode != 200) return;

      final body = jsonDecode(res.body);
      final data = body is Map ? body['data'] : null;
      if (data is! Map) return;
      _lastCheck = DateTime.now();

      if (data['update_available'] != true) {
        pending.value = null;
        return;
      }

      final update = AppUpdateInfo(
        latestVersion: '${data['latest_version'] ?? ''}',
        latestBuild: int.tryParse('${data['latest_build']}') ?? 0,
        currentVersion: info.version,
        updateUrl: '${data['update_url'] ?? ''}',
        releaseNotes: (data['release_notes'] is String && (data['release_notes'] as String).trim().isNotEmpty)
            ? (data['release_notes'] as String).trim()
            : null,
        force: data['force_update'] == true,
      );

      if (!update.force && _recentlyDismissed(prefs, update.latestBuild)) {
        pending.value = null;
        return;
      }
      pending.value = update;
    } catch (e) {
      debugPrint('AppUpdateService.check: $e');
    } finally {
      _checking = false;
    }
  }

  /// "Later" on an optional update.
  static Future<void> dismiss() async {
    final update = pending.value;
    pending.value = null;
    if (update == null || update.force) return;
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(_dismissedKey, '${update.latestBuild}|${DateTime.now().millisecondsSinceEpoch}');
    } catch (_) {}
  }

  /// Opens the store listing. Returns false if nothing could open it.
  static Future<bool> openStore(String url) async {
    try {
      return await _channel.invokeMethod<bool>('openUrl', {'url': url}) ?? false;
    } catch (e) {
      debugPrint('AppUpdateService.openStore: $e');
      return false;
    }
  }

  static bool _recentlyDismissed(SharedPreferences prefs, int latestBuild) {
    final saved = prefs.getString(_dismissedKey);
    if (saved == null) return false;
    final parts = saved.split('|');
    if (parts.length != 2 || int.tryParse(parts[0]) != latestBuild) return false;
    final at = int.tryParse(parts[1]);
    if (at == null) return false;
    return DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(at)) < remindAfter;
  }
}

class _ForcedUpdateBackGuard extends WidgetsBindingObserver {
  bool get _blocking => AppUpdateService.pending.value?.force == true;

  @override
  Future<bool> didPopRoute() async => _blocking;

  @override
  bool handleStartBackGesture(PredictiveBackEvent backEvent) => _blocking;

  @override
  void handleCommitBackGesture() {}
}
