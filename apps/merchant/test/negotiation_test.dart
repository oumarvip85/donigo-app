import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// D49 : contre-propositions affichées 20 s, prix verrouillé pendant l'affichage, − / + par pas de 100 F CFA.
void main() {
  test('pas de 100 F CFA, jamais sous le minimum', () {
    expect(stepPrice(1500, 100, 500), 1600);
    expect(stepPrice(1500, -100, 500), 1400);
    expect(stepPrice(500, -100, 500), 500);
    expect(stepPrice(100, -100, 0), 100);
  });

  testWidgets('négociation : carte 20 s, refus/acceptation, prix verrouillé puis modifiable', (t) async {
    t.view.physicalSize = const Size(1080, 2400);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    var price = 1500;
    var counters = <Map>[];
    final posts = <String, Object?>{};
    Map detail() => {
      'id': 'R1',
      'reference': 'DEM-1',
      'status': 'searching',
      'mode': 'now',
      'proposed_price_xof': price,
      'price_locked': counters.isNotEmpty,
      'price_step_xof': 100,
      'min_price_xof': 500,
      'pickup': {'label': 'Angré', 'commune': 'Cocody', 'lat': 5.39, 'lng': -3.98},
      'dropoff': {'label': 'Zone 4', 'commune': 'Marcory', 'lat': 5.30, 'lng': -3.98},
      'search': {
        'couriers_contacted': 3,
        'declined': 0,
        'started_at': DateTime.now().toUtc().toIso8601String(),
        'expires_at': DateTime.now().toUtc().add(const Duration(minutes: 20)).toIso8601String(),
      },
      'counters': counters,
    };
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        if (r.method == 'POST') {
          posts[r.url.path] = r.body.isEmpty ? null : jsonDecode(r.body);
          if (r.url.path.endsWith('/raise')) price = (jsonDecode(r.body) as Map)['price_xof'] as int;
          if (r.url.path.contains('/reject')) counters = [];
        }
        if (r.url.path.endsWith('/geo/config')) return http.Response('{"data":{"available":false}}', 200, headers: {'content-type': 'application/json'});
        return http.Response(jsonEncode({'data': detail()}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final s = Session(api, storage: SessionStore('b'));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: RequestScreen(id: 'R1')),
      ),
    );
    await t.pump(const Duration(milliseconds: 50));
    await t.pump(const Duration(milliseconds: 50));

    // sans proposition : − / + actifs, pas de 100
    expect(find.text('Contre-propositions des livreurs (1)'), findsNothing);
    await t.tap(find.bySemanticsLabel('Augmenter de 100 F CFA'));
    await t.pump();
    expect(find.textContaining(RegExp(r'1.600')), findsWidgets);
    await t.tap(find.bySemanticsLabel('Diminuer de 100 F CFA'));
    await t.pump();
    await t.tap(find.bySemanticsLabel('Diminuer de 100 F CFA'));
    await t.pump();
    expect(find.textContaining('Mettre à jour l’offre'), findsOneWidget);
    await t.ensureVisible(find.textContaining('Mettre à jour l’offre'));
    await t.tap(find.textContaining('Mettre à jour l’offre'));
    await t.pump(const Duration(milliseconds: 100));
    expect((posts['/api/v1/sender/requests/R1/raise'] as Map)['price_xof'], 1400);

    // deux propositions simultanées : affichées, prix verrouillé
    counters = [
      {
        'id': 'O1',
        'price_xof': 1800,
        'seconds_left': 20,
        'ttl_seconds': 20,
        'distance_m': 1200,
        'courier': {'name': 'Kouamé', 'vehicle': 'moto', 'rating': 4.9},
      },
      {
        'id': 'O2',
        'price_xof': 1600,
        'seconds_left': 12,
        'ttl_seconds': 20,
        'distance_m': 2100,
        'courier': {'name': 'Moussa', 'vehicle': 'moto', 'rating': 4.8},
      },
    ];
    await t.pump(const Duration(seconds: 2));
    await t.pump(const Duration(milliseconds: 100));
    expect(find.text('Contre-propositions des livreurs (2)'), findsOneWidget);
    expect(find.text('Kouamé'), findsOneWidget);
    // en haut de l'écran, sur la carte, l'une sous l'autre (maquette)
    final h = t.view.physicalSize.height / t.view.devicePixelRatio;
    final k = t.getRect(find.text('Kouamé')), m = t.getRect(find.text('Moussa'));
    expect(k.top, lessThan(h * .3));
    expect(m.top, greaterThan(k.bottom));
    expect(m.top, lessThan(h * .45));
    expect(find.text('Prix verrouillé'), findsOneWidget);
    final plus = t.widget<PriceStepButton>(find.byWidgetPredicate((w) => w is PriceStepButton && w.add));
    expect(plus.onPressed, isNull);

    // 13 s plus tard : la proposition de Moussa (12 s restantes) a disparu, celle de Kouamé reste
    await t.pump(const Duration(seconds: 13));
    expect(find.text('Moussa'), findsNothing);
    expect(find.text('Kouamé'), findsOneWidget);
    // refus explicite de la dernière : prix de nouveau modifiable
    await t.ensureVisible(find.text('Refuser'));
    await t.tap(find.text('Refuser'));
    await t.pump(const Duration(milliseconds: 200));
    expect(posts.containsKey('/api/v1/sender/requests/R1/counters/O1/reject'), isTrue);
    expect(find.text('Kouamé'), findsNothing);
    expect(find.text('Prix verrouillé'), findsNothing);
    expect(t.widget<PriceStepButton>(find.byWidgetPredicate((w) => w is PriceStepButton && w.add)).onPressed, isNotNull);

    await t.pumpWidget(const SizedBox());
  });
}
