import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/geo.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/core/ui.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// Envoi en gare : compagnie et ville obligatoires, frais de car saisis, course payée à la collecte, pas de code de remise.
void main() {
  testWidgets('formulaire envoi en gare : champs, total à remettre, envoi', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    Map? sent;
    final prev = {
      'id': 'R1',
      'vehicle_type': 'moto',
      'pickup': {'label': 'Riviera 2', 'commune': 'Cocody', 'contact': 'Fatou', 'phone': '+2250778148008', 'lat': 5.36, 'lng': -3.99},
      'dropoff': {'label': 'Gare routière', 'commune': 'Adjamé', 'recipient': 'Abdou', 'phone': '+2250546294698', 'lat': 5.37, 'lng': -4.02},
      'parcel': {'description': 'carton', 'size': 'small'},
      'station': {'company': 'Compagnie test', 'city': 'Bouaké', 'fare_xof': 3000},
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
        if (p.endsWith('/sender/requests') && r.method == 'POST') {
          sent = jsonDecode(r.body) as Map;
          data = {'id': 'R2'};
        }
        if (p.endsWith('/sender/quote')) data = {'distance_m': 5000, 'distance_source': 'road', 'min_price_xof': 800};
        if (p.endsWith('/geo/config')) data = {'available': false};
        return http.Response(jsonEncode({'data': data}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final s = Session(api, storage: SessionStore('st'));
    final router = GoRouter(
      initialLocation: '/n',
      routes: [
        GoRoute(
          path: '/n',
          builder: (c, st) => const NewRequestScreen(from: 'R1'),
        ),
        GoRoute(path: '/demandes/:id', builder: (c, st) => Text('ok ${st.pathParameters['id']}')),
      ],
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: MaterialApp.router(routerConfig: router),
      ),
    );
    for (var i = 0; i < 6; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    expect(find.text('Gare de la compagnie de car'), findsOneWidget);
    expect(find.text('Destinataire enregistré'), findsNothing);
    expect(t.widget<Field>(find.byKey(const Key('station_company'))).controller!.text, 'Compagnie test');
    // nouvelle gare recherchée : la compagnie suit la nouvelle gare
    final st = t.state(find.byType(NewRequestScreen)) as dynamic;
    st.setState(() => st.setDropoff(Place(title: 'Gare CA-Transt', subtitle: 'Yopougon', commune: 'Yopougon', lat: 5.33, lng: -4.07)));
    await t.pump();
    expect(t.widget<Field>(find.byKey(const Key('station_company'))).controller!.text, 'Gare CA-Transt');
    st.setState(() => st.setDropoff(Place(title: 'Gare SBTA', subtitle: 'Adjamé', commune: 'Adjamé', lat: 5.35, lng: -4.02)));
    await t.pump();
    expect(t.widget<Field>(find.byKey(const Key('station_company'))).controller!.text, 'Gare SBTA');

    // compagnie vidée : blocage page 1
    await t.enterText(find.descendant(of: find.byKey(const Key('station_company')), matching: find.byType(TextFormField)), '');
    await t.tap(find.text('Suivant'));
    await t.pump();
    expect(find.text('Nom de la compagnie de car obligatoire.'), findsOneWidget);
    await t.enterText(find.descendant(of: find.byKey(const Key('station_company')), matching: find.byType(TextFormField)), 'UTB');
    await t.tap(find.text('Suivant'));
    await t.pumpAndSettle();
    expect(find.text('Destinataire dans la ville de Bouaké'), findsOneWidget);
    await t.tap(find.text('Suivant'));
    await t.pump(const Duration(milliseconds: 700));
    await t.pumpAndSettle();

    // page 3 : pas de choix de paiement, frais de car obligatoires
    expect(find.text('Payer à la livraison'), findsNothing);
    await t.enterText(find.descendant(of: find.byType(PriceBox), matching: find.byType(EditableText)), '1500');
    await t.pump();
    Btn go() => t.widget<Btn>(find.byType(Btn).last);
    expect(go().onPressed, isNull);
    final fare = find.descendant(of: find.byKey(const Key('station_fare')), matching: find.byType(TextFormField));
    await t.ensureVisible(fare);
    await t.enterText(fare, '3000');
    await t.pump();
    expect(find.textContaining(RegExp(r'= 4.500')), findsOneWidget);
    expect(go().onPressed, isNotNull);
    go().onPressed!();
    await t.pumpAndSettle();
    expect(sent!['kind'], 'station');
    expect(sent!['station_company'], 'UTB');
    expect(sent!['station_city'], 'Bouaké');
    expect(sent!['station_fare_xof'], 3000);
    expect(sent!['payment_mode'], 'cash_pickup');
    expect(sent!['require_delivery_code'], false);
    expect(find.text('ok R2'), findsOneWidget);
  });

  testWidgets('gares déjà utilisées : un toucher remplit gare, compagnie et ville', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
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
            ],
          };
        }
        if (p.endsWith('/sender/addresses')) data = [];
        if (p.endsWith('/sender/stations')) {
          data = [
            {'company': 'UTB', 'city': 'Korhogo', 'place_id': 'pl1', 'label': 'Gare UTB, Adjamé', 'commune': 'Adjamé', 'lat': 5.36, 'lng': -4.02},
          ];
        }
        if (p.endsWith('/geo/config')) data = {'available': false};
        return http.Response(jsonEncode({'data': data}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final s = Session(api, storage: SessionStore('fav'));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: NewRequestScreen(station: true)),
      ),
    );
    for (var i = 0; i < 8; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    expect(find.text('Expédition à l’intérieur • 1/3'), findsOneWidget);
    expect(find.text('Gares déjà utilisées'), findsOneWidget);
    await t.tap(find.text('UTB → Korhogo'));
    await t.pump();
    expect(find.text('Gare UTB, Adjamé'), findsOneWidget);
    expect(t.widget<Field>(find.byKey(const Key('station_company'))).controller!.text, 'UTB');
    expect(t.widget<Field>(find.byKey(const Key('station_city'))).controller!.text, 'Korhogo');
    expect(t.widget<ChoiceChip>(find.byType(ChoiceChip)).selected, isTrue);
  });
}
