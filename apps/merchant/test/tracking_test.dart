import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/geo.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:donigo_pro/screens/tracking.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:latlong2/latlong.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

const _json = {'content-type': 'application/json; charset=utf-8'};

/// Suivi client C1–C3 : moto, itinéraire serveur, ETA estimée, fraîcheur GPS, bascule d'étape, fin de suivi.
void main() {
  test('tracé restant : part de la moto, la partie parcourue disparaît', () {
    const r = [LatLng(5.300, -4.0), LatLng(5.301, -4.0), LatLng(5.302, -4.0), LatLng(5.303, -4.0)];
    final a = routeAhead(const LatLng(5.3015, -4.0002), r);
    expect(a.first, const LatLng(5.3015, -4.0002));
    expect(a.sublist(1), const [LatLng(5.302, -4.0), LatLng(5.303, -4.0)]);
    expect(routeAhead(null, r), r);
  });

  group('outils', () {
    test('polyligne encodée du serveur', () {
      final p = decodePolyline('_p~iF~ps|U_ulLnnqC_mqNvxq`@');
      expect(p, hasLength(3));
      expect(p[0].latitude, closeTo(38.5, 1e-5));
      expect(p[0].longitude, closeTo(-120.2, 1e-5));
      expect(p[2].latitude, closeTo(43.252, 1e-5));
      expect(p[2].longitude, closeTo(-126.453, 1e-5));
    });
    test('rotation par le plus court chemin', () {
      expect(shortestTurn(350, 10), 20);
      expect(shortestTurn(10, 350), -20);
      expect(shortestTurn(0, 180).abs(), 180);
    });
    test('seuils de fraîcheur 15 / 30 / 60 s', () {
      expect(freshnessOf(3), Freshness.live);
      expect(freshnessOf(15), Freshness.live);
      expect(freshnessOf(16), Freshness.delayed);
      expect(freshnessOf(31), Freshness.lastKnown);
      expect(freshnessOf(61), Freshness.lost);
    });
  });

  group('écran de suivi', () {
    late Map<String, dynamic> snap;
    late int ageS;
    late String status;
    late DateTime cap; // heure de capture du dernier point envoyé par le livreur
    var calls = 0;

    Map<String, dynamic> build() {
      final now = cap.add(Duration(seconds: ageS)); // heure serveur
      final leg = const {'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'}.contains(status) ? 'dropoff' : 'pickup';
      final live = const {'ASSIGNED', 'EN_ROUTE_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF'}.contains(status);
      return {
        'shipment_id': 'S1',
        'status': status,
        'phase': status == 'DELIVERED' ? null : (leg == 'dropoff' ? 'TO_DROPOFF' : 'TO_PICKUP'),
        'live': status != 'DELIVERED',
        'epoch': 1,
        'leg': status == 'DELIVERED' ? null : leg,
        'leg_version': leg == 'dropoff' ? 2 : 1,
        'pickup': {'label': 'Angré', 'commune': 'Cocody', 'lat': 5.39, 'lng': -3.98},
        'dropoff': {'label': 'Zone 4', 'commune': 'Marcory', 'lat': 5.30, 'lng': -3.98},
        'target': leg == 'dropoff' ? {'label': 'Zone 4', 'commune': 'Marcory', 'lat': 5.30, 'lng': -3.98} : {'label': 'Angré', 'commune': 'Cocody', 'lat': 5.39, 'lng': -3.98},
        'driver_position': {
          'lat': 5.37,
          'lng': -3.99,
          'bearing_deg': 15,
          'speed_mps': 8,
          'accuracy_m': 8,
          'quality': 'good',
          'captured_at': cap.toIso8601String(),
          'received_at': now.toIso8601String(),
          'age_s': ageS,
        },
        'navigation': live ? {'remaining_m': 2300, 'remaining_s': 401, 'quality': 'estimated', 'travel_mode': 'DRIVE', 'off_route': false, 'error': null} : null,
        'route': live ? {'version': leg == 'dropoff' ? 2 : 1, 'polyline': '_p~iF~ps|U_ulLnnqC', 'distance_m': 2300, 'duration_s': 401} : null,
        'server_time': now.toIso8601String(),
        'courier': {'name': 'Koffi', 'vehicle': 'moto', 'rating': 4.8, 'phone': live ? '0700000000' : null},
      };
    }

    Future<void> pump(WidgetTester t, Widget home) async {
      t.view.physicalSize = const Size(1080, 2400);
      t.view.devicePixelRatio = 2.75;
      addTearDown(t.view.reset);
      FlutterSecureStorage.setMockInitialValues({});
      calls = 0;
      final api = Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          if (r.url.path.endsWith('/geo/config')) return http.Response('{"data":{"available":false}}', 200, headers: _json);
          if (r.url.path.endsWith('/tracking')) {
            calls++;
            snap = build();
            return http.Response(jsonEncode({'data': snap, 'realtime': null}), 200, headers: _json);
          }
          if (r.url.path.endsWith('/sender/requests/R1')) {
            return http.Response(
              jsonEncode({
                'data': {
                  'id': 'R1',
                  'reference': 'DEM-1',
                  'status': 'matched',
                  'mode': 'now',
                  'proposed_price_xof': 1500,
                  'pickup': {'label': 'Angré', 'commune': 'Cocody', 'lat': 5.39, 'lng': -3.98},
                  'dropoff': {'label': 'Zone 4', 'commune': 'Marcory', 'lat': 5.30, 'lng': -3.98},
                  'shipment': {'status': status, 'reference': 'LIV-1'},
                  'courier': {'name': 'Koffi', 'vehicle': 'moto'},
                  'parcel': {'description': 'Documents', 'fragile': false},
                  'counters': [],
                },
              }),
              200,
              headers: _json,
            );
          }
          return http.Response('{}', 404, headers: _json);
        }),
      );
      await t.pumpWidget(
        SessionScope(
          session: Session(api, storage: SessionStore('trk')),
          child: MaterialApp(home: home),
        ),
      );
      for (var i = 0; i < 4; i++) {
        await t.pump(const Duration(milliseconds: 50));
      }
    }

    setUp(() {
      ageS = 2;
      cap = DateTime.now().toUtc();
      status = 'EN_ROUTE_PICKUP';
      LiveTrackingScreen.autoOpened.clear();
    });

    testWidgets('moto, ETA estimée, fraîcheur, bascule vers la remise, fin', (t) async {
      await pump(t, LiveTrackingScreen(id: 'R1', geo: GeoConfig(false, null, null)));
      expect(find.byKey(const Key('moto')), findsOneWidget);
      // fiche façon VTC : temps d'arrivée en titre, distance et heure d'arrivée, livreur, Appeler
      expect(find.text('Arrive dans ≈ 7 min'), findsOneWidget);
      expect(find.textContaining('2,3 km · arrivée vers '), findsOneWidget);
      expect(find.text('Position en direct'), findsOneWidget);
      expect(find.text('Collecte : Angré, Cocody'), findsOneWidget);
      expect(find.byKey(const Key('track-call')), findsOneWidget);
      expect(find.byKey(const Key('track-chat')), findsNothing, reason: 'discussion seulement si l’écran de la demande la fournit');
      expect(calls, 1);
      // plein écran : carte sur toute la hauteur, panneau en bas, boutons en haut
      final screen = t.getRect(find.byType(LiveTrackingScreen));
      expect(t.getRect(find.byType(FlutterMap)).height, closeTo(screen.height, 1));
      expect(t.getRect(find.byKey(const Key('track-panel'))).bottom, greaterThan(screen.bottom - 60));
      expect(t.getRect(find.byTooltip('Retour')).top, lessThan(120));

      // repli sans temps réel : instantané toutes les 3 s
      ageS = 20;
      await t.pump(const Duration(seconds: 3));
      await t.pump(const Duration(milliseconds: 50));
      expect(calls, 2);
      expect(find.textContaining('Position retardée'), findsOneWidget);
      expect(find.text('Arrive dans ≈ 7 min'), findsOneWidget);

      ageS = 45; // > 30 s : marqueur figé, ETA suspendue (jamais inventée)
      await t.pump(const Duration(seconds: 3));
      await t.pump(const Duration(milliseconds: 50));
      expect(find.textContaining('Dernière position connue'), findsOneWidget);
      expect(find.byKey(const Key('track-eta')), findsNothing);
      expect(find.text('Le livreur se rend au point de collecte'), findsOneWidget, reason: 'pas de temps d’arrivée affiché sur une position ancienne');
      expect(find.text('Estimation suspendue : position du livreur trop ancienne'), findsOneWidget);

      ageS = 90;
      await t.pump(const Duration(seconds: 3));
      await t.pump(const Duration(milliseconds: 50));
      expect(find.textContaining('Suivi GPS interrompu'), findsOneWidget);

      // colis récupéré : bascule automatique vers l'étape de livraison
      ageS = 1;
      cap = cap.add(const Duration(seconds: 120)); // nouveau point
      status = 'EN_ROUTE_DROPOFF';
      await t.pump(const Duration(seconds: 3));
      await t.pump(const Duration(seconds: 2));
      expect(find.text('Livraison dans ≈ 7 min'), findsOneWidget);
      expect(find.text('Livraison : Zone 4, Marcory'), findsOneWidget);
      expect(find.text('Position en direct'), findsOneWidget);

      status = 'DELIVERED';
      await t.pump(const Duration(seconds: 3));
      await t.pump(const Duration(milliseconds: 50));
      expect(find.text('Suivi terminé'), findsOneWidget);
      final n = calls;
      await t.pump(const Duration(seconds: 9));
      expect(calls, n, reason: 'plus d’interrogation après la fin du suivi');
      await t.pumpWidget(const SizedBox());
    });

    testWidgets('point plus ancien que celui affiché : ignoré', (t) async {
      await pump(t, LiveTrackingScreen(id: 'R1', geo: GeoConfig(false, null, null)));
      final before = t.getCenter(find.byKey(const Key('moto')));
      cap = cap.subtract(const Duration(seconds: 300)); // capture antérieure à la précédente
      await t.pump(const Duration(seconds: 3));
      await t.pump(const Duration(milliseconds: 50));
      expect(find.text('Position en direct'), findsOneWidget);
      expect(t.getCenter(find.byKey(const Key('moto'))), before);
      await t.pumpWidget(const SizedBox());
    });

    testWidgets('acceptation par un livreur : le suivi s’ouvre seul', (t) async {
      status = 'ASSIGNED';
      await pump(t, const RequestScreen(id: 'R1'));
      for (var i = 0; i < 6; i++) {
        await t.pump(const Duration(milliseconds: 100));
      }
      expect(find.byType(LiveTrackingScreen), findsOneWidget);
      expect(find.text('Arrive dans ≈ 7 min'), findsOneWidget);
      await t.pumpWidget(const SizedBox());
    });
  });
}
