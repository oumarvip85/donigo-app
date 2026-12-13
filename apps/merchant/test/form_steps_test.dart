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
    // page 1 : « Destinataire enregistré » sous le type de véhicule
    expect(find.text('Destinataire enregistré'), findsOneWidget);
    expect(t.getRect(find.text('Destinataire enregistré')).top, greaterThan(t.getRect(find.text('Type de véhicule')).bottom));
    await t.tap(find.text('Suivant'));
    await t.pumpAndSettle();
    expect(find.text('Réexpédier • 2/3'), findsOneWidget);
    expect(btn().onPressed, isNotNull); // repris de l'envoi précédent : complet

    // page 2 : plus de bandeau dégradé ni de « destinataire enregistré » ; deux cartes #f7f7f7
    expect(find.text('Choisir un destinataire enregistré'), findsNothing);
    expect(find.text('EXPÉDITEUR'), findsOneWidget);
    expect(find.text('DESTINATAIRE'), findsOneWidget);
    final card = t.widget<Container>(find.ancestor(of: find.text('927 Avenue Hamed Bakayoko'), matching: find.byType(Container)).first);
    expect((card.decoration as BoxDecoration).color, const Color(0xFFF7F7F7));
    expect((card.decoration as BoxDecoration).gradient, isNull);
    expect(find.text('Modifier'), findsNWidgets(2));

    // « Modifier » : fenêtre sur la même page, changements repris dans la carte
    await t.tap(find.text('Modifier').first);
    await t.pumpAndSettle();
    expect(find.byType(AlertDialog), findsOneWidget);
    expect(find.text('Adresse de collecte'), findsOneWidget);
    await t.enterText(find.descendant(of: find.byType(AlertDialog), matching: find.byType(TextFormField)).first, 'Awa Koné');
    await t.tap(find.text('Valider'));
    await t.pumpAndSettle();
    expect(find.byType(AlertDialog), findsNothing);
    expect(find.text('Réexpédier • 2/3'), findsOneWidget);
    expect(find.text('Remis par Awa Koné'), findsOneWidget);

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

    // étape 3 : cartes claires, champ #f7f7f7 vide avec invitation, minimum en petit dessous, plus de trajet/km
    await t.tap(find.text('Suivant'));
    await t.pump(const Duration(milliseconds: 100));
    await t.pump(const Duration(milliseconds: 600));
    await t.pumpAndSettle();
    expect(find.text('Réexpédier • 3/3'), findsOneWidget);
    expect(find.text('EXPÉDITEUR'), findsOneWidget);
    expect(t.widget<Scaffold>(find.byType(Scaffold).first).backgroundColor, Colors.white);
    final price = t.widget<TextField>(find.descendant(of: find.byType(PriceBox), matching: find.byType(TextField)));
    expect(price.controller!.text, '');
    expect(price.decoration!.hintText, 'Entrez votre prix');
    expect(price.textAlign, TextAlign.center);
    expect(price.style!.fontWeight, FontWeight.w900);
    final box = t.widget<Container>(find.ancestor(of: find.byType(TextField), matching: find.byType(Container)).first);
    expect((box.decoration as BoxDecoration).color, const Color(0xFFF7F7F7));
    expect((box.decoration as BoxDecoration).gradient, isNull);
    final minText = find.textContaining(RegExp(r'^Prix minimum : 800'));
    expect(minText, findsOneWidget);
    expect(t.getRect(minText).top, greaterThan(t.getRect(find.byType(PriceBox)).top + 70));
    expect(find.textContaining('Trajet'), findsNothing);
    expect(find.textContaining('km'), findsNothing);
    expect(btn().onPressed, isNull); // pas de prix
    await snap(t, 'step3');
    await t.tap(find.byIcon(Icons.add).last);
    await t.pump();
    expect(price.controller!.text, '900');
    await t.pumpAndSettle();
    final p3 = t.state<ScrollableState>(find.byType(Scrollable).first).position;
    expect(p3.pixels, p3.maxScrollExtent); // paiement et « Quand ? » montrés une fois le prix valide
    expect(btn().onPressed, isNotNull);

    // sous le minimum : bouton grisé et message
    await t.enterText(find.descendant(of: find.byType(PriceBox), matching: find.byType(TextField)), '700');
    await t.pump();
    expect(btn().onPressed, isNull);
    expect(find.text('Prix inférieur au minimum.'), findsOneWidget);
    await t.tap(find.byIcon(Icons.add).last);
    await t.pump();
    expect(btn().onPressed, isNotNull);

    // programmée sans date : grisé
    await t.tap(find.text('Programmer'));
    await t.pumpAndSettle();
    expect(btn().onPressed, isNull);
  });
}
