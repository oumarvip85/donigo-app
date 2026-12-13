import 'package:donigo_livreur/core/presence.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

/// Présence en ligne (Android) : service natif lancé une fois par session, relancé si le jeton change, arrêté hors ligne.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final calls = <MethodCall>[];
  setUp(() {
    calls.clear();
    debugDefaultTargetPlatformOverride = TargetPlatform.android;
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('donigo/presence'), (c) async {
      calls.add(c);
      return switch (c.method) {
        'start' => true,
        'batteryFree' => false,
        'batterySettings' || 'notificationSettings' || 'channelSettings' => true,
        'notificationState' => {'enabled': false, 'channel_importance': 2},
        _ => null,
      };
    });
  });
  tearDown(() => debugDefaultTargetPlatformOverride = null);

  test('démarrage unique par jeton, relance sur nouveau jeton, arrêt', () async {
    await Presence.start('https://donigo.test', 'T1');
    await Presence.start('https://donigo.test', 'T1');
    expect(calls.map((c) => c.method), ['start']);
    expect(calls.first.arguments, {'base': 'https://donigo.test', 'token': 'T1'});
    await Presence.start('https://donigo.test', 'T2');
    expect(calls.map((c) => c.method), ['start', 'start']);
    await Presence.stop();
    await Presence.start('https://donigo.test', 'T2');
    expect(calls.map((c) => c.method), ['start', 'start', 'stop', 'start']);
    await Presence.stop();
  });

  test('batterie et notifications : état lu, seulement ouverture des réglages (aucune exemption forcée)', () async {
    expect(await Presence.batteryFree(), isFalse);
    expect(await Presence.openBatterySettings(), isTrue);
    expect(await Presence.openNotificationSettings(), isTrue);
    expect(await Presence.openChannelSettings(), isTrue);
    final n = await Presence.notificationState();
    expect((n.enabled, n.channelImportance), (false, 2));
    expect(calls.map((c) => c.method), ['batteryFree', 'batterySettings', 'notificationSettings', 'channelSettings', 'notificationState']);
    expect(calls[3].arguments, {'id': 'donigo_demande'});
  });

  test('hors Android : aucun appel natif', () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    await Presence.start('b', 'T9');
    expect(await Presence.batteryFree(), isTrue);
    expect(calls, isEmpty);
  });
}
