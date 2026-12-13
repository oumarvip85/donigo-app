import 'dart:convert';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/call.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/call.dart';
import 'package:donigo_livreur/screens/home.dart';
import 'package:donigo_livreur/screens/reception.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// D52 — réception des demandes application fermée : page « Réception des commandes », offre ouverte depuis sa notification,
/// proximité non vérifiée sans position récente.
void main() {
  final android = TargetPlatformVariant.only(TargetPlatform.android);
  http.Response json(Object b, [int code = 200]) => http.Response(jsonEncode(b), code, headers: {'content-type': 'application/json'});
  final channelCalls = <MethodCall>[];
  late Map<String, dynamic> me;
  final posts = <String, Map>{};

  setUp(() {
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    channelCalls.clear();
    posts.clear();
    // état sonnerie lu sur le téléphone (natif)
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('donigo/ring'),
      (c) async => c.method == 'state' ? 'ringer=normal vol=0/15 perm=0 ch=4 dnd=2 bat=opt sdk=34 TECNO' : null,
    );
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('donigo/presence'), (c) async {
      channelCalls.add(c);
      return switch (c.method) {
        'batteryFree' => false,
        'notificationState' => {'enabled': false, 'channel_importance': 4},
        _ => true,
      };
    });
    me = {
      'name': 'Awa Koné',
      'email_verified': true,
      'status': 'approved',
      'receives_requests': true,
      'available': false,
      'receives_offers': true,
      'work_zones': ['Cocody'],
      'zone_catalog': ['Abobo', 'Cocody', 'Yopougon'],
      'push_enabled': true,
      'push_devices': [
        {
          'synced_at': '2026-12-13T10:00:00Z',
          'app_version': '116',
          'notifications_allowed': true,
          'last_push': {'status': 'fcm_accepted', 'kind': 'offer', 'at': '2026-12-13T10:05:00Z'},
        },
      ],
    };
  });

  Session session(List<Map> offers) {
    final s = Session(
      Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          final p = r.url.path;
          if (r.method == 'POST') posts[p] = r.body.isEmpty ? {} : jsonDecode(r.body) as Map;
          if (p.endsWith('/courier/dispatch-preferences')) {
            final b = jsonDecode(r.body) as Map;
            me = {...me, ...b};
            return json({'me': me});
          }
          if (p.endsWith('/courier/push-test')) {
            return json({
              'data': [
                {'status': 'fcm_accepted', 'error_code': null},
              ],
              'me': me,
            });
          }
          if (p.endsWith('/courier/me')) return json({'me': me});
          if (p.endsWith('/courier/offers')) return json({'data': offers, 'server_time': DateTime.now().toUtc().toIso8601String()});
          return json({'ok': true});
        }),
      ),
      storage: SessionStore('t'),
    );
    s.api.setToken({'value': 'T', 'expires_at': null});
    s.setMe(me, persist: false);
    return s;
  }

  Future<GoRouter> pump(WidgetTester t, Session s, String at) async {
    t.view.physicalSize = const Size(1080, 4200);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    final router = GoRouter(
      initialLocation: '/compte',
      routes: [
        GoRoute(
          path: '/compte',
          builder: (c, st) => const Scaffold(body: Text('COMPTE')),
        ),
        GoRoute(
          path: '/accueil',
          builder: (c, st) => const Scaffold(body: Text('ACCUEIL')),
        ),
        GoRoute(path: '/reception', builder: (c, st) => const ReceptionScreen()),
        GoRoute(path: '/appel', builder: (c, st) => const IncomingOfferScreen()),
      ],
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: MaterialApp.router(routerConfig: router),
      ),
    );
    router.push(at);
    await t.pump();
    await t.pump(const Duration(milliseconds: 300));
    return router;
  }

  testWidgets('réception des commandes : état réel, alertes, zones, test, réglages (sans exemption forcée)', (t) async {
    final s = session(const []);
    await pump(t, s, '/reception');

    expect(find.text('Connecté : Awa Koné'), findsOneWidget);
    expect(find.text('Notifications refusées : aucune demande ne s’affichera'), findsOneWidget);
    expect(find.text('Canal « Nouvelles demandes » actif avec le son DoniGo'), findsOneWidget);
    expect(find.text('Volume de la sonnerie à zéro : aucune sonnerie'), findsOneWidget);
    expect(find.textContaining('« Ne pas déranger » actif'), findsOneWidget);
    expect(find.textContaining('Dernier envoi : accepté par Firebase'), findsOneWidget);
    await t.scrollUntilVisible(find.textContaining('Économie de batterie active'), 200, scrollable: find.byType(Scrollable).first);
    expect(find.textContaining('Économie de batterie active'), findsOneWidget);

    // alertes en pause puis réactivées : réglage distinct de « en ligne »
    await t.tap(find.byKey(const Key('alerts')));
    await t.pump(const Duration(milliseconds: 100));
    expect(posts['/api/v1/courier/dispatch-preferences'], {'receives_offers': false});
    expect(find.textContaining('En pause'), findsOneWidget);

    // zones : ajout de Yopougon puis enregistrement
    expect(find.text('Enregistrer mes zones'), findsNothing);
    await t.ensureVisible(find.widgetWithText(FilterChip, 'Yopougon'));
    await t.tap(find.widgetWithText(FilterChip, 'Yopougon'));
    await t.pump();
    await t.ensureVisible(find.text('Enregistrer mes zones'));
    await t.tap(find.text('Enregistrer mes zones'));
    await t.pump(const Duration(milliseconds: 100));
    expect((posts['/api/v1/courier/dispatch-preferences']!['work_zones'] as List).toSet(), {'Cocody', 'Yopougon'});
    expect(find.text('Enregistrer mes zones'), findsNothing);

    // push de test
    await t.ensureVisible(find.text('Envoyer une notification de test'));
    await t.tap(find.text('Envoyer une notification de test'));
    await t.pump(const Duration(milliseconds: 100));
    expect(posts.containsKey('/api/v1/courier/push-test'), isTrue);
    expect(find.byKey(const Key('test-result')), findsOneWidget);
    expect(find.textContaining('accepté par Firebase. Le téléphone doit sonner'), findsOneWidget);
    await t.pump(const Duration(seconds: 7)); // relecture de l'accusé du téléphone

    // réglages : seulement l'ouverture des pages système
    t.state<ScaffoldMessengerState>(find.byType(ScaffoldMessenger)).removeCurrentSnackBar();
    await t.pump();
    await t.ensureVisible(find.text('Réglages des notifications'));
    await t.tap(find.text('Réglages des notifications'));
    await t.pump();
    await t.ensureVisible(find.text('Ouvrir les réglages de batterie'));
    await t.pump();
    await t.tap(find.text('Ouvrir les réglages de batterie'));
    await t.pump();
    final methods = channelCalls.map((c) => c.method).toList();
    expect(methods, containsAll(['notificationState', 'batteryFree', 'notificationSettings', 'batterySettings']));
    expect(methods.where((m) => m.toLowerCase().contains('ask') || m.toLowerCase().contains('ignore')), isEmpty);
  }, variant: android);

  final base = {
    'status': 'sent',
    'mode': 'now',
    'price_xof': 1500,
    'net_xof': 1350,
    'commission_pct': 10,
    'pickup_commune': 'Cocody',
    'dropoff_commune': 'Marcory',
    'distance_to_pickup_m': null,
    'match_basis': 'zone',
    'trip_distance_m': 6700,
    'payment_mode': 'cash_delivery',
    'parcel': {'size': 'small'},
  };

  testWidgets('offre ouverte depuis sa notification : cette offre, proximité non vérifiée', (t) async {
    final exp = DateTime.now().toUtc().add(const Duration(seconds: 50)).toIso8601String();
    final s = session([
      {...base, 'id': 'A', 'expires_at': exp, 'dropoff_commune': 'Plateau'},
      {...base, 'id': 'B', 'expires_at': exp},
    ]);
    OfferCall.focus = 'B';
    await pump(t, s, '/appel');
    expect(find.text('Marcory'), findsOneWidget);
    expect(find.text('Plateau'), findsNothing);
    expect(find.textContaining('proximité non vérifiée'), findsOneWidget);
    expect(OfferCall.focus, isNull);
  }, variant: android);

  testWidgets('offre touchée mais prise ou expirée : message clair, aucune autre offre substituée', (t) async {
    final exp = DateTime.now().toUtc().add(const Duration(seconds: 50)).toIso8601String();
    final s = session([
      {...base, 'id': 'A', 'expires_at': exp},
    ]);
    OfferCall.focus = 'GONE';
    await pump(t, s, '/appel');
    expect(find.text('Demande expirée ou déjà prise par un autre livreur.'), findsOneWidget);
  }, variant: android);

  test('distance affichée seulement si la position est récente', () {
    expect(pickupCaption({'distance_to_pickup_m': null}), 'Collecte · proximité non vérifiée');
    expect(pickupCaption({'distance_to_pickup_m': 1500}), 'Collecte · à 1,5 km de vous');
  });
}
