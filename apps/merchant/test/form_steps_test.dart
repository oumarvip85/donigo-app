import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';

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

/// Étapes 2 et 3 : « Suivant » grisé tant que les champs obligatoires manquent, défilement automatique, prix sur fond dégradé.
void main() {
  // capture : flutter test --dart-define=SHOT=true --update-goldens (écrit test/shots/, non versionné)
  const shot = bool.fromEnvironment('SHOT');
  Future<void> snap(WidgetTester t, String name) async {
    if (shot) await expectLater(find.byType(MaterialApp), matchesGoldenFile('shots/$name.png'));
  }

  testWidgets('étape 2 puis 3 : bouton grisé, défilement vers les champs suivants, prix centré blanc sur dégradé', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    if (shot) {
      await t.runAsync(() async {
        for (final w in ['Regular', 'Medium', 'Bold', 'Black']) {
          final f = File('/opt/sdk/flutter/bin/cache/artifacts/material_fonts/Roboto-$w.ttf').readAsBytesSync();
          await (FontLoader('Roboto')..addFont(Future.value(ByteData.view(f.buffer)))).load();
        }
        final f = File('/opt/sdk/flutter/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf').readAsBytesSync();
        await (FontLoader('MaterialIcons')..addFont(Future.value(ByteData.view(f.buffer)))).load();
      });
    }
    final prev = {
      'id': 'R1',
      'vehicle_type': 'moto',
      'pickup': {'label': '927 Avenue Hamed Bakayoko', 'commune': 'Cocody', 'contact': 'Fatou', 'phone': '+2250778148008', 'lat': 5.36, 'lng': -3.99},
      'dropoff': {'label': '2 Plateaux', 'commune': 'Cocody', 'recipient': 'Abdou', 'phone': '+2250546294698', 'lat': 5.37, 'lng': -3.98},
      'parcel': {'description': 'table', 'size': 'small'},
    };
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        final p = r.url.path;
        Object data = {};
        if (p.endsWith('/sender/config')) {
          data = {
            'open': true,
            'min_price_xof': 500,
            'vehicles': [
              {'value': 'moto', 'label': 'Moto', 'image_url': null},
            ],
            'categories': [],
            'payment_modes': [
              {'value': 'cash_pickup', 'available': true},
              {'value': 'cash_delivery', 'available': true},
            ],
          };
        }
        if (p.endsWith('/sender/requests/R1')) data = prev;
        if (p.endsWith('/sender/quote')) data = {'distance_m': 9900, 'distance_source': 'road', 'min_price_xof': 800, 'step_xof': 100};
        if (p.endsWith('/geo/config')) data = {'available': false};
        return http.Response(jsonEncode({'data': data}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final s = Session(api, storage: SessionStore('b'));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: MaterialApp(
          theme: shot ? ThemeData(fontFamily: 'Roboto') : null,
          home: const NewRequestScreen(from: 'R1'),
        ),
      ),
    );
    for (var i = 0; i < 6; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    Btn btn() => t.widget<Btn>(find.byType(Btn).last);
    await t.tap(find.text('Suivant'));
    await t.pumpAndSettle();
    expect(find.text('Réexpédier • 2/3'), findsOneWidget);
    expect(btn().onPressed, isNotNull); // repris de l'envoi précédent : complet

    // on vide le téléphone et la nature du colis : « Suivant » grisé
    final phone = find.widgetWithText(TextFormField, '0546294698');
    await t.enterText(phone, '');
    await t.pump();
    expect(btn().onPressed, isNull);
    await t.ensureVisible(find.widgetWithText(TextFormField, 'table'));
    await t.enterText(find.widgetWithText(TextFormField, 'table'), '');
    await t.pump();
    final list = find.byType(Scrollable).first;
    t.state<ScrollableState>(list).position.jumpTo(0);
    await t.pump();

    // numéro saisi en entier : la page descend seule vers la nature du colis
    await t.enterText(find.byType(TextFormField).at(1), '0546294698');
    await t.pump();
    expect(btn().onPressed, isNull);
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    final pos = t.state<ScrollableState>(list).position;
    expect(pos.pixels, pos.maxScrollExtent);
    expect(pos.pixels, greaterThan(0));
    await snap(t, 'step2-grise');
    await t.enterText(find.byType(TextFormField).at(2), 'table');
    await t.pump();
    expect(btn().onPressed, isNotNull);
    await snap(t, 'step2-ok');

    // étape 3 : prix prérempli au minimum, fond dégradé, montant centré en grand gras blanc
    await t.tap(find.text('Suivant'));
    await t.pump(const Duration(milliseconds: 100));
    await t.pump(const Duration(milliseconds: 600));
    await t.pumpAndSettle();
    expect(find.text('Réexpédier • 3/3'), findsOneWidget);
    final price = t.widget<TextField>(find.descendant(of: find.byType(PriceBox), matching: find.byType(TextField)));
    expect(price.controller!.text, '800');
    expect(price.textAlign, TextAlign.center);
    expect(price.style!.color, Colors.white);
    expect(price.style!.fontWeight, FontWeight.w900);
    expect(price.style!.fontSize, greaterThanOrEqualTo(32));
    final box = t.widget<Container>(find.ancestor(of: find.byType(TextField), matching: find.byType(Container)).first);
    expect((box.decoration as BoxDecoration).gradient, isA<LinearGradient>());
    final p3 = t.state<ScrollableState>(find.byType(Scrollable).first).position;
    expect(p3.pixels, p3.maxScrollExtent); // paiement et « Quand ? » montrés automatiquement
    await snap(t, 'step3');
    expect(btn().onPressed, isNotNull);

    // sous le minimum : bouton grisé et message
    await t.enterText(find.descendant(of: find.byType(PriceBox), matching: find.byType(TextField)), '700');
    await t.pump();
    expect(btn().onPressed, isNull);
    expect(find.textContaining('Minimum pour ce trajet'), findsOneWidget);
    await t.tap(find.byIcon(Icons.add).last);
    await t.pump();
    expect(btn().onPressed, isNotNull);

    // programmée sans date : grisé
    await t.tap(find.text('Programmer'));
    await t.pumpAndSettle();
    expect(btn().onPressed, isNull);
  });
}
