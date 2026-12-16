import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/app_config.dart';
import 'package:donigo_pro/core/city.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:donigo_pro/screens/tracking.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:share_plus/share_plus.dart';

/// Lien de suivi du destinataire (code de remise sur la page) et ville de l'utilisateur.
void main() {
  test('message partagé : lien, code mentionné seulement s’il est exigé', () {
    final a = trackShareText('https://x/suivi/abc', 'LIV-9', true);
    expect(a, contains('https://x/suivi/abc'));
    expect(a, contains('LIV-9'));
    expect(a, contains('code de remise'));
    expect(trackShareText('https://x/suivi/abc', 'LIV-9', false), isNot(contains('code')));
  });

  Map detail(String? url, {String ship = 'EN_ROUTE_DROPOFF'}) => {
    'id': 'R1',
    'reference': 'DEM-1',
    'status': 'matched',
    'mode': 'now',
    'proposed_price_xof': 2000,
    'agreed_price_xof': 2000,
    'payment_mode': 'cash_pickup',
    'pickup': {'label': 'Riviera', 'commune': 'Cocody', 'lat': 5.36, 'lng': -3.99},
    'dropoff': {'label': 'Marcory', 'commune': 'Marcory', 'recipient': 'Abdou', 'phone': '+2250546294698', 'lat': 5.30, 'lng': -3.98},
    'parcel': {'description': 'Carton', 'size': 'small'},
    'content': {},
    'counters': [],
    'delivery_code': '482913',
    'delivery_code_required': true,
    'track_url': url,
    'shipment': {'id': 'S1', 'reference': 'LIV-1', 'status': ship, 'payment_status': 'unpaid', 'events': []},
    'created_at': '2026-12-15T09:00:00Z',
  };

  // suivi plein écran non ouvert automatiquement (carte hors test)
  setUp(() => LiveTrackingScreen.autoOpened.addAll(['R1:dropoff', 'R2:dropoff']));

  Future<void> settle(WidgetTester t) async {
    for (var i = 0; i < 8; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
  }

  testWidgets('partager le suivi : lien créé une fois, puis désactivé', (t) async {
    t.view.physicalSize = const Size(1080, 6000);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    AppConfig.instance.reset();
    String? url;
    final calls = <String>[];
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        if (r.url.path.endsWith('/share')) {
          calls.add(r.method);
          url = r.method == 'POST' ? 'https://donigo.test/suivi/${'a' * 32}' : null;
          return http.Response(
            jsonEncode({
              'data': {'url': url},
            }),
            200,
            headers: {'content-type': 'application/json'},
          );
        }
        if (r.url.path.endsWith('/geo/config')) return http.Response('{"data":{"available":false}}', 200, headers: {'content-type': 'application/json'});
        return http.Response(jsonEncode({'data': detail(url)}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    ShareParams? shared;
    shareSheet = (p) async => shared = p;
    final s = Session(api, storage: SessionStore('t'));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: RequestScreen(id: 'R1')),
      ),
    );
    await settle(t);
    expect(find.byKey(const Key('track-link')), findsOneWidget);
    expect(find.byKey(const Key('track-revoke')), findsNothing);
    await t.ensureVisible(find.byKey(const Key('track-share')));
    await t.tap(find.byKey(const Key('track-share')));
    await t.runAsync(() => Future.delayed(const Duration(milliseconds: 100)));
    await settle(t);
    expect(calls, ['POST']);
    expect(shared!.text, contains('/suivi/${'a' * 32}'));
    expect(shared!.text, contains('code de remise'));
    expect(find.byKey(const Key('track-revoke')), findsOneWidget);

    // second partage : même lien, aucune nouvelle création
    shared = null;
    await t.tap(find.byKey(const Key('track-share')));
    await t.runAsync(() => Future.delayed(const Duration(milliseconds: 100)));
    await settle(t);
    expect(calls, ['POST']);
    expect(shared, isNotNull);

    await t.tap(find.byKey(const Key('track-revoke')));
    await t.pumpAndSettle();
    await t.tap(find.text('Désactiver').last);
    await t.runAsync(() => Future.delayed(const Duration(milliseconds: 100)));
    await settle(t);
    expect(calls, ['POST', 'DELETE']);
    expect(find.byKey(const Key('track-revoke')), findsNothing);
    await t.pump(const Duration(seconds: 5));
  });

  testWidgets('pas de partage après la livraison ni si la fonction est coupée', (t) async {
    t.view.physicalSize = const Size(1080, 6000);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    AppConfig.instance.reset();
    var ship = 'DELIVERED';
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        if (r.url.path.endsWith('/geo/config')) return http.Response('{"data":{"available":false}}', 200, headers: {'content-type': 'application/json'});
        return http.Response(jsonEncode({'data': detail(null, ship: ship)}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final s = Session(api, storage: SessionStore('u'));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: RequestScreen(id: 'R1')),
      ),
    );
    await settle(t);
    expect(find.byKey(const Key('track-link')), findsNothing);
    ship = 'EN_ROUTE_DROPOFF';
    AppConfig.instance.apply({
      'features': {'track_link': false},
    });
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: RequestScreen(id: 'R2')),
      ),
    );
    await settle(t);
    expect(find.byKey(const Key('track-link')), findsNothing);
    AppConfig.instance.reset();
  });

  testWidgets('choix de la ville dans la liste', (t) async {
    String? picked;
    await t.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (c) => Scaffold(
            body: CityPromptCard(onDismiss: () {}, onChoose: () async => picked = await pickCity(c, ['Abidjan', 'Bouaké'], null)),
          ),
        ),
      ),
    );
    await t.tap(find.byKey(const Key('city-choose')));
    await t.pumpAndSettle();
    await t.tap(find.byKey(const Key('city-Bouaké')));
    await t.pumpAndSettle();
    expect(picked, 'Bouaké');
  });
}
