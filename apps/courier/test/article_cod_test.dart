import 'dart:convert';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/core/ui.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/articles.dart';
import 'package:donigo_livreur/screens/home.dart';
import 'package:donigo_livreur/screens/missions.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Article payé à la livraison côté livreur : total annoncé dans l'offre et la mission, encaissement à la remise, somme remise au vendeur.
void main() {
  http.Response json(Object b) => http.Response(jsonEncode(b), 200, headers: {'content-type': 'application/json'});

  test('offre : article et total remis par le destinataire', () {
    final n = articleNote({'article_xof': 15000, 'collect_at_dropoff_xof': 17000})!;
    expect(n, contains('le destinataire vous remet ${Fmt.xof(17000)}'));
    expect(n, contains('vous remettez ${Fmt.xof(15000)} au vendeur'));
    expect(articleNote({'article_xof': null}), isNull);
  });

  Session session(MockClient c) {
    final s = Session(
      Api(base: 'http://api.test', client: c),
      storage: SessionStore('a'),
    );
    s.api.setToken({'value': 'T', 'expires_at': null});
    s.setMe({'name': 'Awa', 'status': 'approved', 'email_verified': true}, persist: false);
    return s;
  }

  testWidgets('mission : total à encaisser, un seul encaissement article + course', (t) async {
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
      'actions': ['deliver'],
      'pickup': {'label': 'Riviera', 'commune': 'Cocody', 'phone': '+2250102030405'},
      'dropoff': {'label': 'Zone 4', 'commune': 'Marcory'},
      'parcel': {'description': 'Robe'},
      'price_xof': 2000,
      'commission_xof': 200,
      'payment_mode': 'cash_delivery',
      'payment_status': 'cash_due',
      'proof_policy': <String>[],
      'cod_amount_xof': 15000,
      'article': {'article_xof': 15000, 'delivery_fee_xof': 2000, 'total_xof': 17000, 'status': 'expected'},
      'events': [],
    };
    final s = session(
      MockClient((r) async {
        if (r.method == 'POST') posts[r.url.path] = jsonDecode(r.body) as Map;
        if (r.url.path.endsWith('/courier/missions/M1') || r.url.path.endsWith('/actions')) return json({'data': mission});
        return json({'ok': true});
      }),
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: MissionScreen(id: 'M1')),
      ),
    );
    await t.pumpAndSettle();
    expect(find.byKey(const Key('mission-article')), findsOneWidget);
    expect(find.textContaining('encaissez ${Fmt.xof(17000)} auprès du destinataire (article ${Fmt.xof(15000)} + course ${Fmt.xof(2000)})'), findsOneWidget);
    // l'ancienne alerte « Encaissez … à la livraison » n'est plus affichée séparément
    expect(find.textContaining('en espèces à la livraison'), findsNothing);
    await t.tap(find.text('Colis livré (photo)'));
    await t.pumpAndSettle();
    expect(find.textContaining('Le destinataire doit vous remettre ${Fmt.xof(17000)}'), findsOneWidget);
    await t.tap(find.byKey(const Key('method-momo')));
    await t.pumpAndSettle();
    // pas de deuxième confirmation pour la course : déjà comprise dans le total
    expect(find.text('Paiement de la course'), findsNothing);
    expect(posts['/api/v1/courier/missions/M1/actions'], {'action': 'deliver', 'cod_collected_xof': '15000', 'cod_method': 'mobile_money'});
  });

  testWidgets('sommes à remettre : liste, remise au vendeur', (t) async {
    t.view.physicalSize = const Size(1080, 3000);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    var status = 'collected';
    final posts = <String, Map>{};
    Map data() => {
      'total_xof': status == 'remitted' ? 0 : 15000,
      'remit_hours': 24,
      'blocked': false,
      'items': [
        if (status != 'remitted')
          {
            'id': 'M1',
            'reference': 'LIV-1',
            'route': 'Cocody → Marcory',
            'delivered_at': '2026-12-20T10:00:00Z',
            'seller': {'name': 'Aya Traoré', 'phone': '+2250102030405', 'commune': 'Cocody'},
            'article_xof': 15000,
            'collected_xof': 15000,
            'status': status,
            'disputed_at': null,
          },
      ],
    };
    final s = session(
      MockClient((r) async {
        if (r.method == 'POST') {
          posts[r.url.path] = jsonDecode(r.body) as Map;
          status = 'handed';
        }
        return json({'data': data()});
      }),
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: ArticlesScreen()),
      ),
    );
    await t.pumpAndSettle();
    expect(find.text(Fmt.xof(15000)), findsWidgets);
    expect(find.textContaining('Aya Traoré'), findsOneWidget);
    expect(find.textContaining('24 h'), findsOneWidget);
    await t.tap(find.byKey(const Key('hand-M1')));
    await t.pumpAndSettle();
    await t.tap(find.byKey(const Key('method-cash')));
    await t.pumpAndSettle();
    expect(posts['/api/v1/courier/missions/M1/article-handed'], {'method': 'cash'});
    expect(find.text('Remise déclarée, en attente du vendeur'), findsOneWidget);
    expect(find.byKey(const Key('hand-M1')), findsNothing);
  });
}
