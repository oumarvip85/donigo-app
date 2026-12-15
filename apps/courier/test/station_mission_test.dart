import 'dart:convert';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/home.dart';
import 'package:donigo_livreur/screens/missions.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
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
    expect(find.text('Colis déposé en gare (reçu)'), findsOneWidget);
    expect(find.text('Appeler l’expéditeur'), findsOneWidget);
    await t.tap(find.byKey(const Key('fare-refused')));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField).last, '3500');
    await t.tap(find.text('Valider'));
    await t.pumpAndSettle();
    expect(posts['/api/v1/courier/missions/M1/station-fare'], {'amount_xof': 3500});
  });
}
