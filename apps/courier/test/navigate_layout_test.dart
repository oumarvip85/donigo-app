import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:donigo_livreur/router.dart';
import 'package:donigo_livreur/screens/navigate.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

/// Régression : « Suivre l'itinéraire » affichait le panneau contact sur tout l'écran, masquant la carte.
void main() {
  testWidgets('navigation : carte visible, bandeau en haut, panneau contact compact en bas', (t) async {
    t.view.physicalSize = const Size(1080, 2400);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    final s = Session(
      Api(base: 'http://api.test', client: MockClient((_) async => http.Response('{}', 404))),
      storage: SessionStore('l'),
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(
          home: NavigateScreen(target: LatLng(5.33, -4.02), label: 'Cocody', pickup: true, phone: '0700000000', contact: 'Fatou Bamba'),
        ),
      ),
    );
    await t.pump(const Duration(milliseconds: 100));
    final screen = t.getRect(find.byType(NavigateScreen));
    final panel = t.getRect(find.ancestor(of: find.text('Fatou Bamba'), matching: find.byType(Container)).first);
    final banner = t.getRect(find.ancestor(of: find.text('Vers la collecte'), matching: find.byType(Container)).first);
    expect(panel.height, lessThan(110));
    expect(panel.bottom, greaterThan(screen.bottom - 60));
    expect(banner.top, lessThan(80));
    expect(banner.height, lessThan(200));
    expect(screen.height - panel.height - banner.height, greaterThan(screen.height * 0.6), reason: 'la carte doit rester visible');
  });
}
