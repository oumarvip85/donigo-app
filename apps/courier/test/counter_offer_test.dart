import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/price.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/call.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Contre-offre du livreur : bouton blanc dégradé sous le trajet, feuille prix pré-rempli (dégradé, centré, blanc, − / +), plus de boîte de dialogue.
void main() {
  // capture : flutter test --dart-define=SHOT=true --update-goldens (écrit test/shots/, non versionné)
  const shot = bool.fromEnvironment('SHOT');
  Future<void> snap(WidgetTester t, String name) async {
    if (shot) await expectLater(find.byType(MaterialApp), matchesGoldenFile('shots/$name.png'));
  }

  http.Response json(Object b) => http.Response(jsonEncode(b), 200, headers: {'content-type': 'application/json'});
  final offer = {
    'id': 'O1',
    'status': 'sent',
    'mode': 'now',
    'price_xof': 1100,
    'net_xof': 990,
    'commission_pct': 10,
    'expires_at': DateTime.now().toUtc().add(const Duration(seconds: 50)).toIso8601String(),
    'pickup_commune': 'Abobo',
    'dropoff_commune': 'Cocody',
    'distance_to_pickup_m': 300,
    'trip_distance_m': 9700,
    'payment_mode': 'cash_on_delivery',
    'parcel': {'size': 'small'},
  };

  test('prix de départ et net livreur (même calcul que le serveur)', () {
    expect(counterStart(1100), 1600);
    expect(counterStart(1150), 1700);
    expect(netOf(1600, 10), 1440);
    expect(netOf(1650, 12.5), 1444);
  });

  testWidgets('écran d’appel : bouton remonté, feuille prix, envoi de la contre-offre', (t) async {
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('donigo/ring'), (c) async => null); // sonnerie native
    if (shot) {
      await t.runAsync(() async {
        for (final w in ['Regular', 'Medium', 'Bold', 'Black']) {
          final f = File('/opt/sdk/flutter/bin/cache/artifacts/material_fonts/Roboto-$w.ttf').readAsBytesSync();
          await (FontLoader('Roboto')..addFont(Future.value(ByteData.view(f.buffer)))).load();
        }
        final f = File('/opt/sdk/flutter/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf').readAsBytesSync();
        await (FontLoader('MaterialIcons')..addFont(Future.value(ByteData.view(f.buffer)))).load();
      });
    }
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    Map? sent;
    final s = Session(
      Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          if (r.method == 'POST' && r.url.path.endsWith('/courier/offers/O1')) {
            sent = jsonDecode(r.body) as Map;
            return json({'ok': true});
          }
          return json({
            'data': [offer],
            'server_time': DateTime.now().toUtc().toIso8601String(),
          });
        }),
      ),
      storage: SessionStore('t'),
    );
    final router = GoRouter(
      initialLocation: '/accueil',
      routes: [
        GoRoute(
          path: '/accueil',
          builder: (c, st) => const Scaffold(body: Text('ACCUEIL')),
        ),
        GoRoute(path: '/appel', builder: (c, st) => const IncomingOfferScreen()),
      ],
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: MaterialApp.router(routerConfig: router),
      ),
    );
    router.push('/appel');
    await t.pump();
    await t.pump(const Duration(milliseconds: 300));

    // bouton au-dessus du compte à rebours, juste sous la carte du trajet ; fond dégradé blanc, texte noir gras
    final btn = find.text('Proposer un autre prix');
    expect(btn, findsOneWidget);
    expect(t.getRect(btn).bottom, lessThan(t.getRect(find.textContaining('Répondez dans')).top));
    expect(t.getRect(btn).top, greaterThan(t.getRect(find.text('Cocody')).bottom));
    final style = t.widget<Text>(btn).style!;
    expect(style.color, Colors.black);
    expect(style.fontWeight, FontWeight.w900);
    final pill = t.widgetList<Container>(find.ancestor(of: btn, matching: find.byType(Container))).firstWhere((c) => c.decoration is BoxDecoration && (c.decoration as BoxDecoration).gradient != null);
    expect(((pill.decoration as BoxDecoration).gradient as LinearGradient).colors.first, Colors.white);

    await snap(t, 'appel');
    await t.tap(btn);
    await t.pump();
    await t.pump(const Duration(milliseconds: 500));

    // feuille : prix pré-rempli, dégradé, centré, blanc, gros, gras ; − et +
    expect(find.byType(AlertDialog), findsNothing);
    final field = t.widget<TextField>(find.byType(TextField));
    expect(field.controller!.text, '1600');
    expect(field.textAlign, TextAlign.center);
    expect(field.style!.color, Colors.white);
    expect(field.style!.fontWeight, FontWeight.w900);
    expect(field.style!.fontSize, greaterThanOrEqualTo(30));
    final box = t.widget<Container>(find.ancestor(of: find.byType(TextField), matching: find.byType(Container)).first);
    expect((box.decoration as BoxDecoration).gradient, isA<LinearGradient>());
    expect(find.textContaining(RegExp(r'Vous recevrez 1.440 F.CFA après commission')), findsOneWidget);

    await snap(t, 'contre-offre');
    await t.tap(find.byIcon(Icons.add));
    await t.pump();
    expect(field.controller!.text, '1700');
    for (var i = 0; i < 6; i++) {
      await t.tap(find.byIcon(Icons.remove));
      await t.pump();
    }
    expect(field.controller!.text, '1200', reason: 'jamais au prix de l’expéditeur ou en dessous');

    await t.tap(find.text('Envoyer ma proposition'));
    await t.pump();
    await t.pump(const Duration(milliseconds: 500));
    expect(sent, {'action': 'counter', 'price_xof': 1200});
    await t.pumpAndSettle(const Duration(milliseconds: 100), EnginePhase.sendSemanticsUpdate, const Duration(seconds: 5));
    expect(find.text('ACCUEIL'), findsOneWidget);
  });
}
