import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/core/ui.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// Article payé à la livraison : total à remettre au livreur affiché, somme remise par le livreur confirmée par le vendeur.
void main() {
  testWidgets('détail : article à encaisser puis réception confirmée', (t) async {
    t.view.physicalSize = const Size(1080, 6000);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    var status = 'expected';
    final posts = <String, Object?>{};
    Map detail() => {
      'id': 'R1',
      'reference': 'DEM-1',
      'status': 'matched',
      'mode': 'now',
      'proposed_price_xof': 2000,
      'agreed_price_xof': 2000,
      'payment_mode': 'cash_delivery',
      'pickup': {'label': 'Riviera', 'commune': 'Cocody', 'lat': 5.36, 'lng': -3.99},
      'dropoff': {'label': 'Zone 4', 'commune': 'Marcory', 'recipient': 'Moussa', 'phone': '+2250708090807', 'lat': 5.30, 'lng': -3.98},
      'parcel': {'description': 'Robe', 'size': 'small'},
      'content': {},
      'counters': [],
      'article': {
        'article_xof': 15000,
        'delivery_fee_xof': 2000,
        'total_xof': 17000,
        'status': status,
        'collected_xof': status == 'expected' ? null : 15000,
        'collected_at': status == 'expected' ? null : '2026-12-20T10:00:00Z',
        'method': 'cash',
        'handed_at': status == 'handed' ? '2026-12-20T12:00:00Z' : null,
        'handed_method': status == 'handed' ? 'mobile_money' : null,
        'received_at': status == 'remitted' ? '2026-12-20T13:00:00Z' : null,
        'disputed_at': null,
      },
      'shipment': {'id': 'S1', 'reference': 'LIV-1', 'status': 'DELIVERED', 'payment_status': 'cash_due', 'events': []},
      'after_sale': {
        'proofs': [],
        'can_review': false,
        'receipt_available': false,
        'chat': {'available': false, 'unread': 0},
        'can_claim': false,
        'can_cancel': false,
      },
      'created_at': '2026-12-20T09:00:00Z',
    };
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        if (r.method == 'POST') {
          posts[r.url.path] = jsonDecode(r.body);
          if (r.url.path.endsWith('/article-received')) status = 'remitted';
        }
        if (r.url.path.endsWith('/geo/config')) return http.Response('{"data":{"available":false}}', 200, headers: {'content-type': 'application/json'});
        return http.Response(jsonEncode({'data': detail()}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final s = Session(api, storage: SessionStore('r'));
    Future<void> open() async {
      await t.pumpWidget(
        SessionScope(
          session: s,
          child: MaterialApp(
            home: RequestScreen(key: UniqueKey(), id: 'R1'),
          ),
        ),
      );
      for (var i = 0; i < 8; i++) {
        await t.pump(const Duration(milliseconds: 50));
      }
    }

    await open();
    expect(find.text('Article payé à la livraison'), findsOneWidget);
    expect(find.textContaining('Le destinataire remet au livreur ${Fmt.xof(17000)} (article ${Fmt.xof(15000)} + livraison ${Fmt.xof(2000)})'), findsOneWidget);
    expect(find.byKey(const Key('article_received')), findsNothing);

    status = 'handed';
    await open();
    expect(find.textContaining('par mobile money'), findsOneWidget);
    await t.ensureVisible(find.byKey(const Key('article_received')));
    await t.tap(find.byKey(const Key('article_received')));
    for (var i = 0; i < 8; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    expect(posts.entries.firstWhere((e) => e.key.endsWith('/sender/requests/R1/article-received')).value, {'received': true});
    expect(find.text('Reçue'), findsOneWidget);
    expect(find.byKey(const Key('article_received')), findsNothing);
  });
}
