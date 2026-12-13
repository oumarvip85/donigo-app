import 'dart:convert';

import 'package:flutter/services.dart';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/call.dart';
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

/// Écran d'appel resté ouvert après une offre prise par un autre livreur : il ne doit plus bloquer la sonnerie des demandes suivantes.
void main() {
  http.Response json(Object b) => http.Response(jsonEncode(b), 200, headers: {'content-type': 'application/json'});
  Map offer(String id, String from) => {
    'id': id,
    'status': 'sent',
    'mode': 'now',
    'price_xof': 1100,
    'net_xof': 990,
    'commission_pct': 10,
    'expires_at': DateTime.now().toUtc().add(const Duration(seconds: 50)).toIso8601String(),
    'pickup_commune': from,
    'dropoff_commune': 'Cocody',
    'payment_mode': 'cash_on_delivery',
    'parcel': {'size': 'small'},
  };

  testWidgets('sonnerie jouée par le code natif : identifiant et expiration transmis, arrêt et retrait de la notification', (t) async {
    final calls = <MethodCall>[];
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('donigo/ring'), (c) async {
      calls.add(c);
      return c.method == 'ring' ? true : null;
    });
    await OfferCall.ring(id: 'O9', title: 'Nouvelle demande : Abobo → Cocody', body: '1 100 F CFA', expiresAt: '2026-12-13T18:00:00Z');
    await OfferCall.stop();
    await OfferCall.clearOffer('O9');
    final ring = calls.firstWhere((c) => c.method == 'ring');
    expect(ring.arguments, {'type': 'delivery_offer', 'offer_id': 'O9', 'title': 'Nouvelle demande : Abobo → Cocody', 'body': '1 100 F CFA', 'expires_at': '2026-12-13T18:00:00Z'});
    expect(calls.map((c) => c.method), containsAllInOrder(['ring', 'stop', 'cancel']));
    expect(calls.lastWhere((c) => c.method == 'cancel').arguments, {'id': 'O9'});
  });

  testWidgets('offre prise ailleurs : écran au repos (sonnerie possible), la demande suivante s’y affiche', (t) async {
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('donigo/ring'), (c) async => null); // sonnerie native
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    var list = [offer('O1', 'Abobo')];
    final s = Session(
      Api(base: 'http://api.test', client: MockClient((r) async => json({'data': list, 'server_time': DateTime.now().toUtc().toIso8601String()}))),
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
    expect(OfferCall.canRing, isTrue);
    router.push('/appel');
    await t.pump();
    await t.pump(const Duration(milliseconds: 300));
    expect(find.text('Abobo'), findsOneWidget);
    expect(OfferCall.showing, isTrue);
    expect(OfferCall.canRing, isFalse, reason: 'une offre active sonne déjà');

    // prise par un autre livreur : vérification toutes les 3 s
    list = [];
    await t.pump(const Duration(seconds: 3));
    await t.pump(const Duration(milliseconds: 300));
    expect(find.textContaining('déjà prise'), findsOneWidget);
    expect(OfferCall.showing, isTrue);
    expect(OfferCall.canRing, isTrue, reason: 'écran resté ouvert sans offre : la demande suivante doit sonner');

    // nouvelle demande : l'écran ouvert l'affiche
    list = [offer('O2', 'Yopougon')];
    OfferCall.focus = 'O2';
    OfferCall.reload!();
    await t.pump();
    await t.pump(const Duration(milliseconds: 300));
    expect(find.text('Yopougon'), findsOneWidget);
    expect(OfferCall.canRing, isFalse);

    router.go('/accueil');
    await t.pumpAndSettle();
    expect(OfferCall.showing, isFalse);
    expect(OfferCall.canRing, isTrue);
  });
}
