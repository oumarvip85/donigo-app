import 'dart:convert';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/group.dart';
import 'package:donigo_livreur/screens/home.dart';
import 'package:donigo_livreur/screens/missions.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Envoi groupé côté livreur : offre, ordre des arrêts, collecte commune, prix du retour immédiat.
void main() {
  http.Response json(Object b) => http.Response(jsonEncode(b), 200, headers: {'content-type': 'application/json'});

  Future<Session> boot(WidgetTester t, Widget home, Future<http.Response> Function(http.Request r) reply, String key) async {
    t.view.physicalSize = const Size(1080, 4200);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    final s = Session(
      Api(base: 'http://api.test', client: MockClient(reply)),
      storage: SessionStore(key),
    );
    s.api.setToken({'value': 'T', 'expires_at': null});
    s.setMe({'name': 'Awa', 'status': 'approved', 'email_verified': true}, persist: false);
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: MaterialApp(home: home),
      ),
    );
    await t.pumpAndSettle();
    return s;
  }

  test('offre groupée : arrêts, prix et espèces', () {
    final o = {
      'group': {
        'count': 2,
        'cash_pickup_xof': 1000,
        'cash_delivery_xof': 1500,
        'stops': [
          {'commune': 'Plateau', 'price_xof': 1000},
          {'commune': 'Yopougon', 'price_xof': 1500},
        ],
      },
    };
    expect(dropoffCaption(o), 'Envoi groupé · 2 adresses de livraison');
    final n = groupNote(o)!;
    expect(n, contains('Envoi groupé 2 livraisons'));
    expect(n, contains('Plateau'));
    expect(n, contains('à encaisser à la collecte'));
    expect(groupNote({}), isNull);
  });

  testWidgets('envoi groupé : ordre des arrêts enregistré, étape de collecte pour tous les colis', (t) async {
    final posts = <String, Map>{};
    Map stop(String id, String commune, String status) => {
      'id': id,
      'status': status,
      'active': true,
      'dropoff': {'label': 'Rue $commune', 'commune': commune},
      'parcel': {'description': 'sac'},
      'price_xof': 1000,
      'payment_mode': 'cash_delivery',
      'payment_status': 'pending',
      'otp_required': id == 'S2',
    };
    var stops = [stop('S1', 'Plateau', 'ASSIGNED'), stop('S2', 'Yopougon', 'ASSIGNED')];
    var acts = ['start_pickup'];
    Map g() => {
      'id': 'G1',
      'reference': 'GRP-1',
      'count': 2,
      'collect_actions': acts,
      'pickup': {'label': 'Riviera', 'commune': 'Cocody', 'contact': 'Fatou', 'phone': '+2250102030405'},
      'to_collect_xof': 0,
      'to_collect_at_delivery_xof': 2000,
      'total_xof': 2000,
      'stops': stops,
    };
    await boot(t, const CourierGroupScreen(id: 'G1'), (r) async {
      if (r.method == 'POST') {
        posts[r.url.path] = jsonDecode(r.body) as Map;
        if (r.url.path.endsWith('/order')) stops = [stops[1], stops[0]];
        if (r.url.path.endsWith('/actions')) {
          acts = ['arrive_pickup'];
          stops = [
            for (final s in stops) {...s, 'status': 'EN_ROUTE_PICKUP'},
          ];
        }
      }
      return json({'data': g()});
    }, 'g1');
    expect(find.textContaining('encaissez au total'), findsOneWidget);
    expect(find.text('Rue Plateau'), findsOneWidget);
    expect(t.widget<IconButton>(find.byKey(const Key('up-0'))).onPressed, isNull);
    await t.tap(find.byKey(const Key('down-0')));
    await t.pump();
    expect(t.getTopLeft(find.text('Rue Yopougon')).dy, lessThan(t.getTopLeft(find.text('Rue Plateau')).dy));
    await t.tap(find.byKey(const Key('save-order')));
    await t.pumpAndSettle();
    expect(posts['/api/v1/courier/groups/G1/order'], {
      'order': ['S2', 'S1'],
    });
    expect(find.byKey(const Key('save-order')), findsNothing);
    await t.pump(const Duration(seconds: 6)); // fin du message
    await t.pumpAndSettle();
    await t.tap(find.byKey(const Key('group-start_pickup')));
    await t.pumpAndSettle();
    expect(posts['/api/v1/courier/groups/G1/actions'], {'action': 'start_pickup'});
    expect(find.byKey(const Key('group-arrive_pickup')), findsOneWidget);
  });

  testWidgets('retour immédiat : le livreur fixe le prix, puis attente de l’expéditeur', (t) async {
    final posts = <String, Map>{};
    Map ret = {'mode': 'now', 'price_xof': null, 'accepted_at': null};
    Map mission() => {
      'id': 'M1',
      'reference': 'LIV-1',
      'status': 'RETURN_PENDING',
      'active': true,
      'actions': ['start_return'],
      'pickup': {'label': 'Riviera', 'commune': 'Cocody'},
      'dropoff': {'label': 'Rue', 'commune': 'Plateau'},
      'parcel': {'description': 'Carton'},
      'price_xof': 2000,
      'commission_xof': 200,
      'payment_mode': 'cash_pickup',
      'payment_status': 'paid',
      'group': {'id': 'G1', 'reference': 'GRP-1', 'count': 3, 'position': 2},
      'return': ret,
      'events': [],
    };
    await boot(t, const MissionScreen(id: 'M1'), (r) async {
      if (r.method == 'POST') {
        posts[r.url.path] = jsonDecode(r.body) as Map;
        ret = {...ret, 'price_xof': 1500};
      }
      return json({'data': mission()});
    }, 'g2');
    expect(find.textContaining('Envoi groupé GRP-1 : colis 2/3'), findsOneWidget);
    await t.tap(find.byKey(const Key('return-price')));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField).last, '1500');
    await t.tap(find.text('Valider'));
    await t.pumpAndSettle();
    expect(posts['/api/v1/courier/missions/M1/return-price'], {'price_xof': 1500});
    expect(find.textContaining('en attente de la réponse de l’expéditeur'), findsOneWidget);
  });
}
