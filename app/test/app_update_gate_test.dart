import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:school_hub/services/app_update_service.dart';
import 'package:school_hub/widgets/app_update_gate.dart';

AppUpdateInfo info(bool force) => AppUpdateInfo(latestVersion: '1.0.1', latestBuild: 9, currentVersion: '1.0.0',
    updateUrl: 'https://play.google.com/store/apps/details?id=com.shikshapilot.app', releaseNotes: 'Bug fixes', force: force);

Widget app() => MaterialApp(
      builder: (c, child) => AppUpdateGate(child: child!),
      home: Scaffold(body: Column(children: [const Text('HOME'), Builder(builder: (c) => TextButton(onPressed: () => Navigator.of(c).pushReplacement(MaterialPageRoute(builder: (_) => const Text('NEXT'))), child: const Text('GO')))])),
    );

void main() {
  setUpAll(() { TestWidgetsFlutterBinding.ensureInitialized(); AppUpdateService.installBackGuard(); });
  testWidgets('no update -> no popup', (t) async {
    AppUpdateService.pending.value = null;
    await t.pumpWidget(app());
    expect(find.text('HOME'), findsOneWidget);
    expect(find.text('Update now'), findsNothing);
  });
  testWidgets('optional -> Later closes it', (t) async {
    await t.pumpWidget(app());
    AppUpdateService.pending.value = info(false);
    await t.pump();
    expect(find.text('Update available'), findsOneWidget);
    expect(find.text('Bug fixes'), findsOneWidget);
    await t.tap(find.text('Later'));
    await t.pump();
    expect(find.text('Update available'), findsNothing);
  });
  testWidgets('forced -> no Later, survives pushReplacement, blocks taps, back swallowed', (t) async {
    await t.pumpWidget(app());
    AppUpdateService.pending.value = info(true);
    await t.pump();
    expect(find.text('Update required'), findsOneWidget);
    expect(find.text('Later'), findsNothing);
    await t.tap(find.text('GO'), warnIfMissed: false); // blocked by barrier
    await t.pumpAndSettle();
    expect(find.text('NEXT'), findsNothing);
    // navigation underneath (e.g. splash -> login) must not remove it
    final nav = t.state<NavigatorState>(find.byType(Navigator));
    nav.pushReplacement(MaterialPageRoute(builder: (_) => const Text('NEXT')));
    await t.pumpAndSettle();
    expect(find.text('NEXT'), findsOneWidget);
    expect(find.text('Update required'), findsOneWidget);
    nav.push(MaterialPageRoute(builder: (_) => const Text('DEEPER')));
    await t.pumpAndSettle();
    final handled = await t.binding.handlePopRoute();
    await t.pumpAndSettle();
    expect(find.text('DEEPER'), findsOneWidget, reason: 'back should be swallowed (handled=$handled)');
    AppUpdateService.pending.value = null;
  });
}
