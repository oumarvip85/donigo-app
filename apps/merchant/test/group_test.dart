import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/core/ui.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/groups.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// Envoi groupé : formulaire multi-colis, suivi du groupe, choix du retour.
void main() {
  Future<Session> boot(WidgetTester t, Widget home, Future<Object> Function(http.Request r) reply, String key) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async => http.Response(jsonEncode({'data': await reply(r)}), 200, headers: {'content-type': 'application/json'})),
    );
    final s = Session(api, storage: SessionStore(key));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: MaterialApp(home: home),
      ),
    );
    for (var i = 0; i < 6; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    return s;
  }

  test('colis groupé : corps envoyé au serveur', () {
    final p = GroupParcel()
      ..label = 'Marcory Zone 4'
      ..commune = 'Marcory'
      ..lat = 5.3
      ..lng = -3.98
      ..phone = '0700000000'
      ..description = 'carton'
      ..price = 1500
      ..payment = 'cash_delivery';
    final j = p.toJson();
    expect(j['recipient_phone'], '+2250700000000');
    expect(j['payment_mode'], 'cash_delivery');
    expect(j['proposed_price_xof'], 1500);
    expect(j.containsKey('recipient_name'), isFalse);
    expect(j['require_delivery_code'], isFalse);
  });

  testWidgets('formulaire groupé : véhicules autorisés seulement, envoi bloqué sous 2 colis', (t) async {
    await boot(t, const GroupRequestScreen(), (r) async {
      if (r.url.path.endsWith('/sender/config')) {
        return {
          'open': true,
          'min_price_xof': 500,
          'vehicles': [
            {'value': 'bike', 'label': 'Vélo'},
            {'value': 'moto', 'label': 'Moto'},
            {'value': 'car', 'label': 'Voiture'},
          ],
          'group': {
            'max_parcels': 3,
            'vehicles': ['moto', 'car'],
            'payment_modes': ['cash_pickup', 'cash_delivery'],
          },
        };
      }
      return {};
    }, 'g1');
    expect(find.text('Colis (0/3)'), findsOneWidget);
    expect(find.text('Vélo'), findsNothing);
    expect(find.text('Moto'), findsOneWidget);
    expect(find.text('Voiture'), findsOneWidget);
    expect(t.widget<Btn>(find.byKey(const Key('group-submit'))).onPressed, isNull);
  });

  testWidgets('saisie d’un colis : contrôles, prix minimum, paiement au choix', (t) async {
    GroupParcel? out;
    await boot(
      t,
      Builder(
        builder: (c) => TextButton(
          onPressed: () async => out = await Navigator.of(c).push<GroupParcel>(
            MaterialPageRoute(
              builder: (_) => ParcelEditor(
                number: 2,
                initial: GroupParcel()
                  ..label = 'Plateau'
                  ..min = 1000,
              ),
            ),
          ),
          child: const Text('ouvrir'),
        ),
      ),
      (r) async => {},
      'g2',
    );
    await t.tap(find.text('ouvrir'));
    await t.pumpAndSettle();
    expect(find.text('Colis 2'), findsOneWidget);
    await t.tap(find.byKey(const Key('parcel-save')));
    await t.pump();
    expect(find.text('Numéro à 10 chiffres.'), findsOneWidget);
    expect(find.text('Décrivez le colis.'), findsOneWidget);
    expect(find.text('Proposez un prix.'), findsOneWidget);
    await t.enterText(find.descendant(of: find.byKey(const Key('parcel-phone')), matching: find.byType(TextFormField)), '0700000000');
    await t.enterText(find.descendant(of: find.byKey(const Key('parcel-desc')), matching: find.byType(TextFormField)), 'sac');
    await t.enterText(find.descendant(of: find.byType(PriceBox), matching: find.byType(EditableText)), '800');
    await t.tap(find.byKey(const Key('parcel-save')));
    await t.pump();
    expect(find.textContaining('Minimum pour ce trajet :'), findsNWidgets(2));
    await t.enterText(find.descendant(of: find.byType(PriceBox), matching: find.byType(EditableText)), '1200');
    await t.scrollUntilVisible(find.byKey(const Key('pay-cash_delivery')), 200, scrollable: find.byType(Scrollable).first);
    t.widget<Choice>(find.byKey(const Key('pay-cash_delivery'))).onTap();
    await t.pump();
    await t.tap(find.byKey(const Key('parcel-save')));
    await t.pumpAndSettle();
    expect(out!.price, 1200);
    expect(out!.payment, 'cash_delivery');
    expect(out!.phone, '0700000000');
  });

  testWidgets('suivi du groupe : contre-offre sur le total, code de collecte, ordre des arrêts, annulation', (t) async {
    final posts = <String>[];
    Map g(String status) => {
      'id': 'G1',
      'reference': 'GRP-1',
      'status': status,
      'total_xof': 3000,
      'min_total_xof': 2000,
      'cash_pickup_xof': 1000,
      'cash_delivery_xof': 2000,
      'pickup': {'label': 'Riviera'},
      'vehicle_label': 'Moto',
      'search': status == 'searching' ? {'couriers_contacted': 4} : null,
      'counters': status == 'searching'
          ? [
              {
                'id': 9,
                'price_xof': 3500,
                'seconds_left': 20,
                'ttl_seconds': 20,
                'courier': {'name': 'Ali', 'vehicle': 'moto'},
              },
            ]
          : [],
      'price_locked': false,
      'courier': status == 'matched' ? {'name': 'Ali', 'vehicle': 'moto'} : null,
      'pickup_code': status == 'matched' ? '482913' : null,
      'can_cancel': true,
      'parcels': [
        {
          'id': 'R2',
          'position': 2,
          'stop': status == 'matched' ? 1 : null,
          'status': status,
          'dropoff': {'label': 'Yopougon', 'recipient': 'Awa'},
          'description': 'sac',
          'price_xof': 2000,
          'payment_mode': 'cash_delivery',
          'delivery_code': '111222',
          'shipment': status == 'matched' ? {'id': 'S2', 'status': 'ASSIGNED'} : null,
        },
        {
          'id': 'R1',
          'position': 1,
          'stop': status == 'matched' ? 2 : null,
          'status': status,
          'dropoff': {'label': 'Plateau'},
          'description': 'carton',
          'price_xof': 1000,
          'payment_mode': 'cash_pickup',
          'shipment': status == 'matched' ? {'id': 'S1', 'status': 'ASSIGNED'} : null,
        },
      ],
    };
    var status = 'searching';
    await boot(t, const GroupScreen(id: 'G1'), (r) async {
      if (r.method == 'POST') {
        posts.add(r.url.path.split('/groups/G1').last);
        if (r.url.path.endsWith('/accept')) status = 'matched';
        if (r.url.path.endsWith('/cancel')) status = 'cancelled';
      }
      return g(status);
    }, 'g3');
    expect(find.text('Recherche d’un livreur'), findsNWidgets(3));
    expect(find.textContaining('4 livreur(s) contacté(s)'), findsOneWidget);
    expect(find.textContaining(RegExp(r'^3.500 F CFA$')), findsOneWidget);
    await t.tap(find.textContaining('Accepter').first);
    await t.pump(const Duration(milliseconds: 300));
    expect(posts, ['/counters/9/accept']);
    expect(find.text('482913'), findsOneWidget);
    expect(find.text('Colis dans l’ordre de livraison'), findsOneWidget);
    expect(find.text('Code de remise : 111222'), findsOneWidget);
    expect(t.getTopLeft(find.text('Yopougon')).dy, lessThan(t.getTopLeft(find.text('Plateau')).dy));
    await t.scrollUntilVisible(find.byKey(const Key('group-cancel')), 200, scrollable: find.byType(Scrollable).first);
    await t.tap(find.byKey(const Key('group-cancel')));
    await t.pumpAndSettle();
    await t.tap(find.widgetWithText(FilledButton, 'Annuler la demande').last);
    await t.pump(const Duration(milliseconds: 300));
    expect(posts.last, '/cancel');
    await t.pump(const Duration(seconds: 3));
  });

  testWidgets('retour après échec : choix gratuit au prochain passage ou immédiat payant', (t) async {
    String? mode;
    await boot(
      t,
      Builder(
        builder: (c) => TextButton(onPressed: () async => mode = await askReturnMode(c), child: const Text('retour')),
      ),
      (r) async => {},
      'g4',
    );
    await t.tap(find.text('retour'));
    await t.pumpAndSettle();
    expect(find.text('Au prochain passage (gratuit)'), findsOneWidget);
    await t.tap(find.byKey(const Key('return-now')));
    await t.pumpAndSettle();
    expect(mode, 'now');
    await t.tap(find.text('retour'));
    await t.pumpAndSettle();
    await t.tap(find.byKey(const Key('return-later')));
    await t.pumpAndSettle();
    expect(mode, 'later');
  });
}
