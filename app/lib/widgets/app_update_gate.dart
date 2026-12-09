import 'package:flutter/material.dart';

import '../services/app_update_service.dart';

/// Wraps the whole app (MaterialApp.builder) and shows the update popup on
/// top of every screen when [AppUpdateService] finds a newer version.
///
/// It is drawn as an overlay above the Navigator rather than with
/// showDialog: screens that call pushReplacement / pushAndRemoveUntil (splash,
/// login, logout) would otherwise remove a forced-update dialog.
class AppUpdateGate extends StatefulWidget {
  final Widget child;

  const AppUpdateGate({super.key, required this.child});

  @override
  State<AppUpdateGate> createState() => _AppUpdateGateState();
}

class _AppUpdateGateState extends State<AppUpdateGate> with WidgetsBindingObserver {
  bool _opening = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) => AppUpdateService.check(ignoreThrottle: true));
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      AppUpdateService.check();
    }
  }

  Future<void> _update(AppUpdateInfo update) async {
    setState(() => _opening = true);
    final ok = await AppUpdateService.openStore(update.updateUrl);
    if (!mounted) return;
    setState(() => _opening = false);
    if (!ok) {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        const SnackBar(content: Text('Could not open the store. Please update Shiksha Pilot from the Play Store.')),
      );
    }
    // An optional update closes once the store opens; a forced one stays
    // until the new version is installed.
    if (!update.force) {
      AppUpdateService.pending.value = null;
    }
  }

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<AppUpdateInfo?>(
      valueListenable: AppUpdateService.pending,
      child: widget.child,
      builder: (context, update, child) {
        if (update == null) return child!;
        return Stack(
          children: [
            child!,
            const Positioned.fill(
              child: ModalBarrier(dismissible: false, color: Colors.black54),
            ),
            Positioned.fill(
              child: SafeArea(child: Center(child: _dialog(context, update))),
            ),
          ],
        );
      },
    );
  }

  Widget _dialog(BuildContext context, AppUpdateInfo update) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final isDark = theme.brightness == Brightness.dark;

    return Material(
      type: MaterialType.transparency,
      child: Container(
        margin: const EdgeInsets.symmetric(horizontal: 28),
        constraints: const BoxConstraints(maxWidth: 400),
        padding: const EdgeInsets.fromLTRB(24, 24, 24, 16),
        decoration: BoxDecoration(
          color: isDark ? const Color(0xFF1E293B) : Colors.white,
          borderRadius: BorderRadius.circular(20),
          boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 24, offset: Offset(0, 8))],
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: scheme.primary.withValues(alpha: 0.12),
                borderRadius: BorderRadius.circular(14),
              ),
              child: Icon(Icons.system_update_rounded, color: scheme.primary, size: 28),
            ),
            const SizedBox(height: 16),
            Text(
              update.force ? 'Update required' : 'Update available',
              style: TextStyle(
                fontSize: 20,
                fontWeight: FontWeight.bold,
                color: isDark ? Colors.white : const Color(0xFF0F172A),
              ),
            ),
            const SizedBox(height: 8),
            Text(
              update.force
                  ? 'Version ${update.latestVersion} of Shiksha Pilot is required to continue. '
                      'You have ${update.currentVersion}. Please update to keep using the app.'
                  : 'Version ${update.latestVersion} of Shiksha Pilot is available. You have ${update.currentVersion}.',
              style: TextStyle(fontSize: 14, height: 1.4, color: isDark ? const Color(0xFFCBD5E1) : const Color(0xFF475569)),
            ),
            if (update.releaseNotes != null) ...[
              const SizedBox(height: 14),
              Container(
                width: double.infinity,
                constraints: const BoxConstraints(maxHeight: 180),
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: isDark ? const Color(0xFF0F172A) : const Color(0xFFF1F5F9),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: SingleChildScrollView(
                  child: Text(
                    update.releaseNotes!,
                    style: TextStyle(fontSize: 13, height: 1.4, color: isDark ? const Color(0xFFE2E8F0) : const Color(0xFF334155)),
                  ),
                ),
              ),
            ],
            const SizedBox(height: 20),
            Row(
              mainAxisAlignment: MainAxisAlignment.end,
              children: [
                if (!update.force)
                  TextButton(
                    onPressed: _opening ? null : AppUpdateService.dismiss,
                    child: const Text('Later'),
                  ),
                const SizedBox(width: 8),
                FilledButton.icon(
                  onPressed: _opening ? null : () => _update(update),
                  icon: _opening
                      ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                      : const Icon(Icons.download_rounded, size: 18),
                  label: const Text('Update now'),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
