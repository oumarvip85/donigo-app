import 'dart:convert';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/mission_tracking.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/guidance.dart';
import 'package:donigo_livreur/screens/navigate.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Navigation intégrée : enchaînement des étapes, aucun lien externe, bascule collecte → remise.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  const ch = MethodChannel('donigo/presence');
  final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;

  group('étapes', () {
    test('trajet vers collecte puis remise, preuves exigées', () {
      expect(legOf('ASSIGNED'), NavLeg.pickup);
      expect(legOf('ARRIVED_PICKUP'), NavLeg.pickup);
      expect(legOf('COLLECTED'), NavLeg.dropoff);
      expect(legOf('EN_ROUTE_DROPOFF'), NavLeg.dropoff);
      expect(legOf('RETURNING'), NavLeg.back);
      expect(legOf('DELIVERED'), isNull);
      expect(legOf('CANCELLED'), isNull);
      // après acceptation : « Je suis en route » seul, jamais compté en route sans action du livreur
      expect(stepFor('ASSIGNED')!.label, 'Je suis en route');
      expect(stepFor('ASSIGNED')!.actions, ['start_pickup']);
      expect(stepFor('ASSIGNED')!.arrival, isFalse);
      expect(movingStatus('ASSIGNED'), isFalse);
      expect(movingStatus('EN_ROUTE_PICKUP'), isTrue);
      expect(stepFor('ARRIVED_PICKUP')!.proof, isTrue);
      expect(stepFor('COLLECTED')!.actions, ['start_dropoff', 'arrive_dropoff']);
      expect(stepFor('ARRIVED_DROPOFF')!.actions, ['deliver']);
      expect(stepFor('DELIVERED'), isNull);
      expect(movingStatus('EN_ROUTE_PICKUP'), isTrue);
      expect(movingStatus('ARRIVED_PICKUP'), isFalse);
    });

    test('formats distance et durée estimée', () {
      expect(fmtDistance(420), '420 m');
      expect(fmtDistance(3450), '3,5 km');
      expect(fmtDistance(12400), '12 km');
      expect(fmtDuration(30), '~1 min');
      expect(fmtDuration(401), '~7 min');
      expect(fmtDuration(3900), '~1 h 05');
    });
  });

  group('service de suivi', () {
    setUp(() => SharedPreferences.setMockInitialValues({}));
    tearDown(() {
      messenger.setMockMethodCallHandler(ch, null);
      MissionTracking.running = null;
    });

    test('démarrage unique par mission et session, arrêt', () async {
      final calls = <MethodCall>[];
      messenger.setMockMethodCallHandler(ch, (c) async {
        calls.add(c);
        return true;
      });
      await MissionTracking.start('https://api.test', 'tok', '42');
      await MissionTracking.start('https://api.test', 'tok', '42');
      expect(calls.where((c) => c.method == 'missionStart'), hasLength(1));
      expect(calls.first.arguments, {'base': 'https://api.test', 'token': 'tok', 'mission': '42'});
      await MissionTracking.start('https://api.test', 'tok2', '42'); // jeton renouvelé : relance
      expect(calls.where((c) => c.method == 'missionStart'), hasLength(2));
      await MissionTracking.stop();
      expect(calls.last.method, 'missionStop');
      expect(MissionTracking.running, isNull);
      expect(await MissionTracking.navAvailable(), isTrue);
    });

    test('arrêt brutal pendant la navigation Google : rapport envoyé, carte DoniGo ensuite', () async {
      SharedPreferences.setMockInitialValues({});
      messenger.setMockMethodCallHandler(
        ch,
        (c) async => switch (c.method) {
          'navAvailable' => true,
          'lastCrash' => {'message': 'java.lang.IllegalStateException: test', 'device': 'Tecno / Android 14'},
          _ => null,
        },
      );
      expect(await MissionTracking.navAvailable(), isTrue);
      await MissionTracking.navGuard(true);
      final sent = <Map>[];
      final api = Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          sent.add(jsonDecode(r.body) as Map);
          return http.Response('{"ok":true}', 200, headers: {'content-type': 'application/json'});
        }),
      );
      await MissionTracking.report(api); // lancement suivant
      expect(sent.single['kind'], 'nav_crash');
      expect(sent.single['message'], contains('IllegalStateException'));
      expect(await MissionTracking.navAvailable(), isFalse);
      sent.clear();
      await MissionTracking.navGuard(true);
      await MissionTracking.navGuard(false); // sortie normale : rien à signaler
      messenger.setMockMethodCallHandler(ch, (c) async => null);
      await MissionTracking.report(api);
      expect(sent, isEmpty);
    });

    test('sans clé Google : navigation indisponible', () async {
      messenger.setMockMethodCallHandler(ch, (c) async => c.method == 'navAvailable' ? false : null);
      expect(await MissionTracking.navAvailable(), isFalse);
    });
  });

  group('écran de guidage (carte DoniGo, APK sans clé)', () {
    late Map<String, dynamic> mission;
    const json = {'content-type': 'application/json; charset=utf-8'};
    late List<String> actions;

    setUp(() {
      FlutterSecureStorage.setMockInitialValues({});
      actions = [];
      messenger.setMockMethodCallHandler(ch, (c) async => c.method == 'navAvailable' ? false : null);
      mission = {
        'id': 7,
        'status': 'EN_ROUTE_PICKUP',
        'active': true,
        'pickup': {'label': 'Marché de Cocody', 'commune': 'Cocody', 'lat': 5.35, 'lng': -3.99, 'phone': '0700000001', 'contact': 'Awa'},
        'dropoff': {'label': 'Rue des Jardins', 'commune': 'Plateau', 'lat': 5.32, 'lng': -4.02, 'phone': '0700000002', 'contact': 'Koffi'},
      };
    });
    tearDown(() => messenger.setMockMethodCallHandler(ch, null));

    Future<Session> pump(WidgetTester t, {List<Object?>? popped}) async {
      t.view.physicalSize = const Size(1080, 2400);
      t.view.devicePixelRatio = 2.75;
      addTearDown(t.view.reset);
      final client = MockClient((r) async {
        if (r.method == 'GET' && r.url.path.endsWith('/courier/missions/7')) return http.Response(jsonEncode({'data': mission}), 200, headers: json);
        if (r.method == 'POST' && r.url.path.endsWith('/courier/missions/7/actions')) {
          final a = (jsonDecode(r.body) as Map)['action'] as String;
          actions.add(a);
          mission = {...mission, 'status': a == 'arrive_pickup' ? 'ARRIVED_PICKUP' : mission['status']};
          return http.Response(jsonEncode({'data': mission}), 200, headers: json);
        }
        return http.Response('{}', 404);
      });
      final s = Session(
        Api(base: 'http://api.test', client: client),
        storage: SessionStore('l'),
      );
      await t.pumpWidget(
        SessionScope(
          session: s,
          child: MaterialApp(
            home: Builder(
              builder: (c) => Scaffold(
                body: Center(
                  child: TextButton(
                    onPressed: () async {
                      final r = await Navigator.of(c).push(MaterialPageRoute(builder: (_) => const GuidanceScreen(id: '7')));
                      popped?.add(r);
                    },
                    child: const Text('ouvrir'),
                  ),
                ),
              ),
            ),
          ),
        ),
      );
      await t.tap(find.text('ouvrir'));
      for (var i = 0; i < 5; i++) {
        await t.pump(const Duration(milliseconds: 100));
      }
      return s;
    }

    testWidgets('trajet collecte : carte interne, arrivée confirmée, puis preuve renvoyée à la mission', (t) async {
      final popped = <Object?>[];
      await pump(t, popped: popped);
      expect(find.byType(NavigateScreen), findsOneWidget);
      expect(find.text('Vers la collecte'), findsWidgets);
      expect(find.text('Marché de Cocody, Cocody'), findsWidgets);
      expect(find.byKey(const Key('nav-primary')), findsOneWidget);
      expect(find.byTooltip('Ouvrir dans Google Maps'), findsNothing);

      await t.tap(find.byKey(const Key('nav-primary')));
      await t.pump(const Duration(seconds: 9)); // position actuelle (sans GPS en test : délai dépassé)
      for (var i = 0; i < 5; i++) {
        await t.pump(const Duration(milliseconds: 100));
      }
      expect(actions, ['arrive_pickup']);
      expect(find.text('Confirmer la récupération'), findsOneWidget);

      await t.tap(find.byKey(const Key('nav-primary')));
      await t.pumpAndSettle(const Duration(milliseconds: 100));
      expect(popped, ['collect']);
      expect(find.byType(GuidanceScreen), findsNothing);
    });

    testWidgets('colis récupéré : bascule automatique vers la remise', (t) async {
      await pump(t);
      expect(find.text('Marché de Cocody, Cocody'), findsWidgets);
      mission = {...mission, 'status': 'COLLECTED'};
      await t.pump(const Duration(seconds: 10)); // rafraîchissement périodique
      for (var i = 0; i < 5; i++) {
        await t.pump(const Duration(milliseconds: 100));
      }
      expect(find.text('Vers la livraison'), findsWidgets);
      expect(find.text('Rue des Jardins, Plateau'), findsWidgets);
      expect(find.text('Je suis arrivé chez le destinataire'), findsOneWidget);
    });

    testWidgets('mission annulée : écran de navigation fermé', (t) async {
      await pump(t);
      mission = {...mission, 'status': 'CANCELLED', 'active': false};
      await t.pump(const Duration(seconds: 10));
      await t.pumpAndSettle(const Duration(milliseconds: 100));
      expect(find.byType(GuidanceScreen), findsNothing);
    });
  });
}
