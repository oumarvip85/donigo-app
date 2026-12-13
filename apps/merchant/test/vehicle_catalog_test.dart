import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/core/vehicles.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// D51 : l'écran de création n'affiche que les véhicules du tableau de bord, avec leur image.
void main() {
  for (final pre in [null, 'car']) {
    testWidgets('véhicules et images du tableau de bord, aucun véhicule figé (tuile $pre)', (t) async {
      t.view.physicalSize = const Size(1080, 2400);
      t.view.devicePixelRatio = 2.75;
      addTearDown(t.view.reset);
      FlutterSecureStorage.setMockInitialValues({});
      const img = 'http://api.test/api/v1/vehicle-types';
      final vehicles = [
        {'value': 'tricycle', 'label': 'Tricycle', 'image_url': '$img/tricycle/image?v=1', 'parcel_size': 'large'},
        {'value': 'car', 'label': 'Voiture', 'image_url': '$img/car/image?v=4', 'parcel_size': 'medium'},
      ];
      final api = Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          final p = r.url.path;
          Object data = {};
          if (p.endsWith('/sender/config')) data = {'open': true, 'min_price_xof': 500, 'vehicles': vehicles, 'categories': [], 'payment_modes': []};
          if (p.endsWith('/vehicle-types')) data = vehicles;
          if (p.endsWith('/sender/addresses')) data = [];
          if (p.endsWith('/geo/config')) data = {'available': false};
          return http.Response(jsonEncode({'data': data}), 200, headers: {'content-type': 'application/json'});
        }),
      );
      final s = Session(api, storage: SessionStore('b'));
      await t.pumpWidget(
        SessionScope(
          session: s,
          child: MaterialApp(home: NewRequestScreen(vehicle: pre)),
        ),
      );
      for (var i = 0; i < 5; i++) {
        await t.pump(const Duration(milliseconds: 50));
      }
      expect(find.text('Tricycle'), findsWidgets);
      expect(find.text('Voiture'), findsWidgets);
      expect(find.text('Moto'), findsNothing);
      expect(find.text('Vélo'), findsNothing);
      final urls = t.widgetList<Image>(find.descendant(of: find.byType(VehicleImage), matching: find.byType(Image))).map((i) => (i.image as NetworkImage).url).toSet();
      expect(urls, containsAll(['$img/tricycle/image?v=1', '$img/car/image?v=4']));
      // véhicule de la tuile d'accueil, sinon premier du catalogue
      double w(String l) =>
          ((t.widget<AnimatedContainer>(find.ancestor(of: find.text(l).first, matching: find.byType(AnimatedContainer)).first).decoration as BoxDecoration).border as Border).top.width;
      expect(w('Tricycle'), pre == null ? 2 : 1);
      expect(w('Voiture'), pre == 'car' ? 2 : 1);
      await t.pump(const Duration(seconds: 1));
    });
  }
}
