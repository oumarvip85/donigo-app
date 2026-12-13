import 'package:donigo_pro/core/geo.dart';
import 'package:donigo_pro/core/vehicles.dart';
import 'package:material_ui/material_ui.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:latlong2/latlong.dart';

/// Carte de suivi : image du véhicule (catalogue du tableau de bord), déplacement animé le long du tracé routier.
void main() {
  const base = 'https://donigo.test/api/v1/vehicle-types';
  setUp(
    () => VehicleCatalog.set([
      for (final v in ['foot', 'bike', 'moto', 'car', 'van', 'tricycle']) {'value': v, 'label': v, 'image_url': '$base/$v/image?v=2'},
    ]),
  );
  final cfg = GeoConfig(false, null, null);
  const a = LatLng(5.3400, -4.0300), mid = LatLng(5.3420, -4.0250), b = LatLng(5.3440, -4.0200), dest = LatLng(5.3600, -3.9900);
  final path = [a, mid, b, const LatLng(5.3500, -4.0100), dest];

  void phone(WidgetTester t) {
    t.view.physicalSize = const Size(1080, 2400);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
  }

  Widget host(LatLng from, String vehicle) => MaterialApp(
    home: Scaffold(
      body: RouteMap(cfg: cfg, from: from, to: dest, path: path, vehicle: vehicle, fromLabel: 'Ladji', height: 500, controls: false),
    ),
  );

  LatLng vehiclePoint(WidgetTester t) {
    final layer = t.widgetList<MarkerLayer>(find.byType(MarkerLayer)).last;
    return layer.markers.last.point;
  }

  for (final v in ['moto', 'car', 'bike', 'van', 'foot', 'tricycle']) {
    testWidgets('image du tableau de bord « $v » affichée à la place du point', (t) async {
      phone(t);
      await t.pumpWidget(host(a, v));
      await t.pump();
      expect(find.byType(VehicleIcon), findsOneWidget);
      final img = t.widget<Image>(find.descendant(of: find.byType(VehicleIcon), matching: find.byType(Image)));
      expect((img.image as NetworkImage).url, '$base/$v/image?v=2');
    });
  }

  testWidgets('véhicule absent du catalogue : pictogramme neutre, aucune image locale', (t) async {
    phone(t);
    VehicleCatalog.set([]);
    await t.pumpWidget(host(a, 'moto'));
    await t.pump();
    expect(find.descendant(of: find.byType(VehicleIcon), matching: find.byType(Image)), findsNothing);
    expect(find.descendant(of: find.byType(VehicleIcon), matching: find.byIcon(Icons.local_shipping_outlined)), findsOneWidget);
    // catalogue mis à jour : l'image apparaît sans recharger l'écran
    VehicleCatalog.set([
      {'value': 'moto', 'label': 'Moto', 'image_url': '$base/moto/image?v=3'},
    ]);
    await t.pump();
    expect((t.widget<Image>(find.descendant(of: find.byType(VehicleIcon), matching: find.byType(Image))).image as NetworkImage).url, '$base/moto/image?v=3');
  });

  testWidgets('nouvelle position : le véhicule glisse le long du tracé, sans saut', (t) async {
    phone(t);
    await t.pumpWidget(host(a, 'moto'));
    await t.pump();
    expect(vehiclePoint(t), a);
    await t.pumpWidget(host(b, 'moto'));
    await t.pump(const Duration(milliseconds: 4500)); // mi-parcours
    final m = vehiclePoint(t);
    expect(m.latitude, greaterThan(a.latitude));
    expect(m.latitude, lessThan(b.latitude));
    // suit le tracé : à mi-chemin (en distance) il est proche du point intermédiaire du trajet
    expect(const Distance().as(LengthUnit.Meter, m, mid), lessThan(80));
    await t.pump(const Duration(seconds: 6));
    expect(vehiclePoint(t), b);
    // vers l'est : l'image (orientée à gauche) est retournée
    final f = t.widget<Transform>(find.descendant(of: find.byType(VehicleIcon), matching: find.byType(Transform)).last);
    expect(f.transform.storage[0], -1);
  });

  testWidgets('position très éloignée (reprise) : placement direct', (t) async {
    phone(t);
    await t.pumpWidget(host(a, 'car'));
    await t.pump();
    const far = LatLng(5.40, -3.95);
    await t.pumpWidget(host(far, 'car'));
    await t.pump(const Duration(milliseconds: 50));
    expect(vehiclePoint(t), far);
  });
}
