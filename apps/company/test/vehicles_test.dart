import 'package:donigo_entreprise/core/vehicles.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

/// D51 : libellés et images des véhicules issus du tableau de bord (aucune liste figée).
void main() {
  testWidgets('libellé et image du catalogue, mise à jour immédiate', (t) async {
    VehicleCatalog.set([
      {'value': 'tricycle', 'label': 'Tricycle', 'image_url': 'https://donigo.test/api/v1/vehicle-types/tricycle/image?v=1'},
    ]);
    expect(VehicleCatalog.name('tricycle'), 'Tricycle');
    expect(VehicleCatalog.name('moto'), 'moto');
    expect(VehicleCatalog.name(null), '—');
    await t.pumpWidget(const MaterialApp(home: Scaffold(body: VehicleImage('tricycle', size: 30))));
    expect((t.widget<Image>(find.byType(Image)).image as NetworkImage).url, endsWith('/tricycle/image?v=1'));
    VehicleCatalog.set([]);
    await t.pump();
    expect(find.byType(Image), findsNothing);
    expect(find.byIcon(Icons.local_shipping_outlined), findsOneWidget);
  });
}
