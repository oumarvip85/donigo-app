import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// Page 1 : « Destinataire enregistré » ; une fois choisi, la page 2 s'ouvre déjà descendue sur la nature du colis.
void main() {
  testWidgets('destinataire enregistré choisi en page 1 → page 2 défile vers la nature du colis', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    final prev = {
      'id': 'R1',
      'vehicle_type': 'moto',
      'pickup': {'label': '927 Avenue Hamed Bakayoko', 'commune': 'Cocody', 'contact': 'Fatou', 'phone': '+2250778148008', 'lat': 5.36, 'lng': -3.99},
      'dropoff': {'label': '2 Plateaux', 'commune': 'Cocody', 'recipient': 'Abdou', 'phone': '+2250546294698', 'lat': 5.37, 'lng': -3.98},
      'parcel': {'description': '', 'size': 'small'},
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
              {'value': 'cash_delivery', 'available': true},
            ],
          };
        }
        if (p.endsWith('/sender/requests/R1')) data = prev;
        if (p.endsWith('/geo/config')) data = {'available': false};
        return http.Response(jsonEncode({'data': data}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final router = GoRouter(
      routes: [
        GoRoute(
          path: '/',
          builder: (c, st) => const NewRequestScreen(from: 'R1'),
        ),
        GoRoute(
          path: '/destinataires',
          builder: (c, st) => Scaffold(
            body: TextButton(
              onPressed: () => c.pop({'name': 'Mariam', 'phone': '+2250707070707', 'address': 'Rue des Jardins', 'commune': 'Cocody', 'lat': 5.38, 'lng': -3.97}),
              child: const Text('Mariam'),
            ),
          ),
        ),
      ],
    );
    await t.pumpWidget(
      SessionScope(
        session: Session(api, storage: SessionStore('c')),
        child: MaterialApp.router(routerConfig: router),
      ),
    );
    for (var i = 0; i < 6; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    // fond blanc
    expect(t.widget<Scaffold>(find.byType(Scaffold).first).backgroundColor, Colors.white);
    await t.ensureVisible(find.text('Destinataire enregistré'));
    await t.tap(find.text('Destinataire enregistré'));
    await t.pumpAndSettle();
    await t.tap(find.text('Mariam'));
    await t.pumpAndSettle();
    await t.tap(find.text('Suivant'));
    await t.pump();
    await t.pump(const Duration(milliseconds: 500));
    await t.pumpAndSettle();
    expect(find.text('Envoyer un colis • 2/3').evaluate().isNotEmpty || find.text('Réexpédier • 2/3').evaluate().isNotEmpty, isTrue);
    expect(find.text('Rue des Jardins'), findsOneWidget); // carte destinataire
    expect(find.widgetWithText(TextFormField, '0707070707'), findsOneWidget);
    final pos = t.state<ScrollableState>(find.byType(Scrollable).first).position;
    expect(pos.pixels, pos.maxScrollExtent);
    expect(pos.pixels, greaterThan(0));
    final desc = t.widget<TextField>(find.descendant(of: find.widgetWithText(TextFormField, 'Ex. 2 chemises, un dossier'), matching: find.byType(TextField)));
    expect(desc.focusNode!.hasFocus, isTrue);
  });
}
