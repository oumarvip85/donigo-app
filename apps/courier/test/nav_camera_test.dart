import 'package:donigo_livreur/screens/navigate.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

/// Même séquence que l'écran de navigation : rotation selon le cap puis déplacement décalé.
void main() {
  testWidgets('position du livreur dans le bas de l’écran, sens de marche vers le haut', (t) async {
    t.view.physicalSize = const Size(1080, 2400);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    final map = MapController();
    const me = LatLng(5.36, -4.0), ahead = LatLng(5.36, -3.99); // plein est
    await t.pumpWidget(
      MaterialApp(
        home: FlutterMap(
          mapController: map,
          options: const MapOptions(initialCenter: me, initialZoom: 15),
          children: const [],
        ),
      ),
    );
    final size = t.getSize(find.byType(FlutterMap));
    final heading = navBearing(me, null, ahead);
    map.rotate(-heading);
    map.move(me, 17, offset: Offset(0, size.height * navOffsetRatio));
    await t.pump();
    final pMe = map.camera.latLngToScreenOffset(me), pAhead = map.camera.latLngToScreenOffset(ahead);
    expect(pMe.dy, closeTo(size.height * (0.5 + navOffsetRatio), 2));
    expect(pMe.dx, closeTo(size.width / 2, 2));
    expect(pAhead.dy, lessThan(pMe.dy)); // la direction à prendre est en haut de l'écran
    expect((pAhead.dx - pMe.dx).abs(), lessThan(5));
  });
}
