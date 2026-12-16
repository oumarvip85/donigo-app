import 'dart:convert';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/app_config.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/call.dart';
import 'package:donigo_livreur/screens/guidance.dart';
import 'package:donigo_livreur/screens/home.dart';
import 'package:donigo_livreur/screens/missions.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Envoi en gare côté livreur : carte gare, bouton de dépôt, nouveau montant demandé quand la compagnie refuse.
void main() {
  http.Response json(Object b) => http.Response(jsonEncode(b), 200, headers: {'content-type': 'application/json'});

  test('offre : destination gare et frais de car à recevoir', () {
    final o = {
      'trip_distance_m': 4200,
      'station': {'company': 'UTB', 'city': 'Bouaké', 'fare_xof': 3000},
    };
    expect(dropoffCaption(o), startsWith('Gare UTB → Bouaké'));
    expect(stationNote(o), contains('frais de car'));
    expect(stationNote({}), isNull);
    expect(dropoffCaption({'trip_distance_m': 900}), startsWith('Livraison'));
    // tous les écrans : titre « Expédition du colis en gare », étapes vers la gare
    expect(isStation(o), isTrue);
    expect(stationDest(o), 'Dépôt à la gare UTB · vers Bouaké');
    expect(ringTitle({'pickup_commune': 'Cocody', ...o}), 'Expédition du colis en gare : Cocody → gare UTB (Bouaké)');
    expect(ringTitle({'pickup_commune': 'Cocody', 'dropoff_commune': 'Marcory'}), 'Nouvelle demande : Cocody → Marcory');
    expect(statusFr('EN_ROUTE_DROPOFF', station: true), 'En route vers la gare');
    expect(statusFr('DELIVERED', station: true), 'Déposé en gare');
    expect(statusFr('DELIVERED'), 'Livrée');
    expect(stepFor('EN_ROUTE_DROPOFF', station: true)!.label, 'Je suis arrivé à la gare');
    expect(stepFor('ARRIVED_DROPOFF', station: true)!.label, 'Confirmer le dépôt en gare');
    expect(stepFor('ARRIVED_DROPOFF')!.label, 'Confirmer la livraison');
  });

  testWidgets('mission en gare : carte, dépôt, montant refusé envoyé à l’expéditeur', (t) async {
    t.view.physicalSize = const Size(1080, 4200);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    final posts = <String, Map>{};
    final mission = {
      'id': 'M1',
      'reference': 'LIV-1',
      'status': 'ARRIVED_DROPOFF',
      'active': true,
      'actions': ['deliver', 'fail_attempt'],
      'pickup': {'label': 'Riviera', 'commune': 'Cocody', 'phone': '+2250102030405'},
      'dropoff': {'label': 'Gare', 'commune': 'Adjamé'},
      'parcel': {'description': 'Carton'},
      'price_xof': 2000,
      'commission_xof': 200,
      'payment_mode': 'cash_pickup',
      'payment_status': 'paid',
      'proof_policy': ['station_receipt'],
      'station': {'company': 'UTB', 'city': 'Bouaké', 'fare_xof': 3000, 'fare_initial_xof': 3000, 'fare_received_at': '2026-12-15T10:00:00Z', 'pending': null, 'extra_due_xof': 0, 'change_due_xof': 0},
      'events': [],
    };
    final s = Session(
      Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          if (r.method == 'POST') posts[r.url.path] = jsonDecode(r.body) as Map;
          if (r.url.path.endsWith('/courier/missions/M1')) return json({'data': mission});
          if (r.url.path.endsWith('/station-fare')) return json({'data': mission});
          return json({'ok': true});
        }),
      ),
      storage: SessionStore('st'),
    );
    s.api.setToken({'value': 'T', 'expires_at': null});
    s.setMe({'name': 'Awa', 'status': 'approved', 'email_verified': true}, persist: false);
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: MissionScreen(id: 'M1')),
      ),
    );
    await t.pumpAndSettle();
    expect(find.text('Envoi en gare'), findsOneWidget);
    expect(find.text('Expédition du colis en gare'), findsWidgets); // titre de l'écran et bandeau
    expect(find.text('Cocody → gare UTB (vers Bouaké)'), findsOneWidget);
    expect(find.text('Arrivé à la gare'), findsOneWidget);
    expect(find.text('Dépôt en gare'), findsOneWidget);
    expect(find.text('Dépôt en gare impossible'), findsOneWidget);
    expect(find.text('Colis déposé en gare (reçu)'), findsOneWidget);
    expect(find.text('Appeler l’expéditeur'), findsOneWidget);
    await t.tap(find.byKey(const Key('fare-refused')));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField).last, '3500');
    await t.tap(find.text('Valider'));
    await t.pumpAndSettle();
    expect(posts['/api/v1/courier/missions/M1/station-fare'], {'amount_xof': 3500});
  });

  testWidgets('retour : libellé français, demande la photo au lieu d’une erreur', (t) async {
    t.view.physicalSize = const Size(1080, 4200);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    var posted = 0;
    final mission = {
      'id': 'M1',
      'reference': 'LIV-1',
      'status': 'RETURNING',
      'active': true,
      'actions': ['complete_return'],
      'pickup': {'label': 'Riviera', 'commune': 'Cocody', 'phone': '+2250102030405'},
      'dropoff': {'label': 'Gare', 'commune': 'Adjamé'},
      'parcel': {'description': 'Carton'},
      'price_xof': 2000,
      'commission_xof': 200,
      'payment_mode': 'cash_pickup',
      'payment_status': 'paid',
      'proof_policy': ['photo'],
      'return': {'mode': 'later'},
      'events': [
        {'type': 'fare_requested', 'to_status': null, 'occurred_at': '2026-12-16T09:24:00Z', 'note': 'Compagnie : 500 F CFA'},
      ],
    };
    final s = Session(
      Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          if (r.method == 'POST') posted++;
          if (r.url.path.endsWith('/courier/missions/M1')) return json({'data': mission});
          return json({'ok': true});
        }),
      ),
      storage: SessionStore('st'),
    );
    s.api.setToken({'value': 'T', 'expires_at': null});
    s.setMe({'name': 'Awa', 'status': 'approved', 'email_verified': true}, persist: false);
    GuidanceScreen.autoOpened.add('M1:${legOf('RETURNING')!.name}'); // pas d'ouverture auto de la navigation
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: MissionScreen(id: 'M1')),
      ),
    );
    await t.pump(const Duration(milliseconds: 500));
    await t.pump(const Duration(milliseconds: 500));
    expect(find.text('complete_return'), findsNothing);
    expect(find.text('fare_requested'), findsNothing);
    expect(find.text('Nouveau montant demandé par la compagnie'), findsOneWidget);
    await t.ensureVisible(find.text('Colis rendu à l’expéditeur (photo)'));
    await t.pump();
    await t.tap(find.text('Colis rendu à l’expéditeur (photo)'));
    await t.pump(const Duration(milliseconds: 500));
    await t.pump(const Duration(milliseconds: 500));
    expect(find.text('Photo de retour obligatoire'), findsOneWidget);
    expect(find.text('Prendre la photo'), findsOneWidget);
    await t.tap(find.text('Annuler'));
    await t.pump(const Duration(milliseconds: 500));
    await t.pump(const Duration(milliseconds: 500));
    expect(posted, 0); // rien n'est envoyé sans photo
  });

  testWidgets('écran d’appel : expédition en gare annoncée avant d’accepter', (t) async {
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('donigo/ring'), (c) async => null);
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    final offer = {
      'id': 'O1',
      'status': 'sent',
      'mode': 'now',
      'price_xof': 1500,
      'net_xof': 1350,
      'commission_pct': 10,
      'expires_at': DateTime.now().toUtc().add(const Duration(seconds: 50)).toIso8601String(),
      'pickup_commune': 'Cocody',
      'dropoff_commune': 'Adjamé',
      'distance_to_pickup_m': 300,
      'trip_distance_m': 6000,
      'payment_mode': 'cash_pickup',
      'parcel': {'size': 'small'},
      'station': {'company': 'UTB', 'city': 'Bouaké', 'fare_xof': 3000},
    };
    final s = Session(
      Api(
        base: 'http://api.test',
        client: MockClient(
          (r) async => json({
            'data': [offer],
            'server_time': DateTime.now().toUtc().toIso8601String(),
          }),
        ),
      ),
      storage: SessionStore('st2'),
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
        child: AppConfigScope(child: MaterialApp.router(routerConfig: router)),
      ),
    );
    router.push('/appel');
    await t.pump();
    await t.pump(const Duration(milliseconds: 300));
    expect(find.text('Expédition du colis en gare'), findsOneWidget);
    expect(find.text('Dépôt à la gare UTB · vers Bouaké'), findsOneWidget);
    expect(find.textContaining('frais de car'), findsOneWidget);
    // carte de détails entière, au-dessus du bouton, même sur un petit écran (l'animation se réduit)
    for (final size in const [Size(1080, 2340), Size(720, 1280)]) {
      t.view.physicalSize = size;
      t.view.devicePixelRatio = size.width / 360;
      await t.pump(const Duration(milliseconds: 100));
      final note = t.getRect(find.textContaining('frais de car'));
      expect(t.getRect(find.textContaining('Collecte')).top, greaterThan(t.getRect(find.textContaining('Vous recevez')).bottom));
      expect(note.bottom, lessThan(t.getRect(find.text('Proposer un autre prix')).top));
      expect(t.takeException(), isNull);
      // écran courant (360 × 780) : tout tient sans défiler, boutons compris
      if (size.height == 2340) expect(t.getRect(find.text('Accepter')).bottom, lessThanOrEqualTo(780));
    }
    // contre-offre désactivée depuis le tableau de bord : le bouton disparaît, accepter reste possible
    AppConfig.instance.set({'counter_offer': false});
    await t.pump();
    expect(find.text('Proposer un autre prix'), findsNothing);
    expect(find.text('Accepter'), findsOneWidget);
    // libellé et couleur réglés depuis le tableau de bord
    AppConfig.instance.apply({
      'features': {},
      'buttons': {
        'offer_accept': {'visible': true, 'label': 'Je prends', 'color': '#00695C', 'on_color': '#FFFFFF'},
      },
    });
    await t.pump();
    expect(find.text('Je prends'), findsOneWidget);
    expect(find.text('Accepter'), findsNothing);
    expect(find.text('Proposer un autre prix'), findsOneWidget);
    AppConfig.instance.reset();
    await t.pumpWidget(const SizedBox());
  });
}
