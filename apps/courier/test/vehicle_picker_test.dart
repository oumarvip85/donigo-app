import 'package:donigo_livreur/screens/account.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

/// D51 : le livreur choisit parmi les véhicules du tableau de bord, affichés avec leur image.
void main() {
  const img = 'https://donigo.test/api/v1/vehicle-types';
  final me = {
    'vehicle': 'moto',
    'vehicles': {'moto': 'Moto'},
    'vehicle_types': [
      {'value': 'tricycle', 'label': 'Tricycle', 'image_url': '$img/tricycle/image?v=1'},
      {'value': 'car', 'label': 'Voiture', 'image_url': '$img/car/image?v=2'},
    ],
  };

  test('véhicule actuel retiré du catalogue : conservé en fin de liste sans image', () {
    final l = vehicleChoices(me);
    expect(l.map((v) => v['value']), ['tricycle', 'car', 'moto']);
    expect(l.last['image_url'], isNull);
    expect(vehicleChoices({'vehicle': 'car', 'vehicle_types': me['vehicle_types']}).length, 2);
  });

  testWidgets('cartes image + libellé, sélection', (t) async {
    String? picked;
    await t.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: StatefulBuilder(
            builder: (c, set) => VehiclePicker(types: vehicleChoices(me), value: picked ?? 'moto', onChanged: (v) => set(() => picked = v)),
          ),
        ),
      ),
    );
    final urls = t.widgetList<Image>(find.byType(Image)).map((i) => (i.image as NetworkImage).url).toList();
    expect(urls, ['$img/tricycle/image?v=1', '$img/car/image?v=2']);
    expect(find.text('Tricycle'), findsOneWidget);
    expect(find.text('Vélo'), findsNothing);
    await t.tap(find.text('Voiture'));
    await t.pump();
    expect(picked, 'car');
    final sel = t.widget<Container>(find.ancestor(of: find.text('Voiture'), matching: find.byType(Container)).first);
    expect(((sel.decoration as BoxDecoration).border as Border).top.width, 2);
  });
}
