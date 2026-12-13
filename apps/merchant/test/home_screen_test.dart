import 'dart:convert';
import 'dart:io';
import 'dart:ui' show instantiateImageCodec;

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/brand.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/core/vehicles.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// Accueil Expéditeur : tuiles des véhicules du tableau de bord, suivi, renvoi, bouton principal.
void main() {
  BrandText.animate = false; // reflet en boucle : figé pour les tests
  // capture d'écran : flutter test --dart-define=SHOT=true --update-goldens (écrit test/shots/, non versionné)
  const shot = bool.fromEnvironment('SHOT');
  const img = 'https://donigo.prix2gros.fr/api/v1/vehicle-types';
  final vehicles = [
    for (final v in [('bike', 'Vélo'), ('moto', 'Moto'), ('car', 'Voiture'), ('van', 'Camionnette'), ('foot', 'Coursier à pied')])
      {'value': v.$1, 'label': v.$2, 'image_url': shot ? 'http://127.0.0.1:8765/${v.$1}.png' : '$img/${v.$1}/image?v=1'},
  ];

  String? pushed;
  Future<void> pumpHome(WidgetTester t, {bool open = true}) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        Object data = [];
        if (r.url.path.endsWith('/sender/config')) data = {'open': open, 'vehicles': vehicles};
        if (r.url.path.endsWith('/sender/requests') && r.url.queryParameters['tab'] == null) {
          data = [
            {
              'id': 'R9',
              'route': 'Cocody – Marcory',
              'dropoff_label': 'Rue 281, Zone 4',
              'dropoff_commune': 'Marcory',
              'recipient': 'Awa',
              'status': 'completed',
              'price_xof': 1500,
              'created_at': '2026-12-12T10:00:00Z',
            },
          ];
        }
        return http.Response(jsonEncode({'data': data}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final s = Session(api, storage: SessionStore('b'));
    s.stage = Stage.personal; // compte particulier : en-tête DoniGo / Suivre
    pushed = null;
    final router = GoRouter(
      routes: [
        GoRoute(path: '/', builder: (c, st) => const SenderHomeScreen()),
        GoRoute(
          path: '/livraisons',
          builder: (c, st) {
            pushed = st.uri.toString();
            return const Scaffold(body: Text('livraisons'));
          },
        ),
        GoRoute(
          path: '/demandes/nouvelle',
          builder: (c, st) {
            pushed = st.uri.toString();
            return const Scaffold(body: Text('nouvelle'));
          },
        ),
      ],
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: MaterialApp.router(
          routerConfig: router,
          theme: ThemeData(fontFamily: shot ? 'Roboto' : null),
        ),
      ),
    );
    for (var i = 0; i < 6; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
  }

  testWidgets('tuiles des véhicules du tableau de bord : 4 grandes puis petites, ouvrent la demande avec le véhicule', (t) async {
    if (shot) {
      await t.runAsync(() async {
        for (final w in ['Regular', 'Medium', 'Bold', 'Black', 'BlackItalic']) {
          final f = File('/opt/sdk/flutter/bin/cache/artifacts/material_fonts/Roboto-$w.ttf').readAsBytesSync();
          await (FontLoader('Roboto')..addFont(Future.value(ByteData.view(f.buffer)))).load();
        }
        final f = File('/opt/sdk/flutter/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf').readAsBytesSync();
        await (FontLoader('MaterialIcons')..addFont(Future.value(ByteData.view(f.buffer)))).load();
      });
      debugPrint('fonts ok');
    }
    if (shot) {
      // images du catalogue mises en cache (fichiers de reprise du serveur), comme si elles venaient du réseau
      await t.runAsync(() async {
        for (final v in vehicles) {
          final bytes = File('../../database/data/vehicles/${v['value']}.png').readAsBytesSync();
          final frame = await (await instantiateImageCodec(bytes)).getNextFrame();
          PaintingBinding.instance.imageCache.putIfAbsent(NetworkImage('${v['image_url']}'), () => OneFrameImageStreamCompleter(Future.value(ImageInfo(image: frame.image))));
        }
      });
      await pumpHome(t);
      await t.pump();
      await t.pump();
      await expectLater(find.byType(MaterialApp), matchesGoldenFile('shots/home.png'));
      await t.tap(find.byTooltip('Menu'));
      await t.pumpAndSettle();
      await expectLater(find.byType(MaterialApp), matchesGoldenFile('shots/menu.png'));
      return;
    }
    await pumpHome(t);
    if (shot) {
      await t.runAsync(() async {
        for (final e in t.elementList(find.byType(Image))) {
          await precacheImage((e.widget as Image).image, e).timeout(const Duration(seconds: 10));
          debugPrint('img ok');
        }
      });
      await t.pump();
      await expectLater(find.byType(MaterialApp), matchesGoldenFile('shots/home.png'));
      return;
    }
    for (final l in ['Vélo', 'Moto', 'Voiture', 'Camionnette', 'Coursier à pied']) {
      expect(find.text(l), findsOneWidget);
    }
    final urls = t.widgetList<Image>(find.descendant(of: find.byType(VehicleImage), matching: find.byType(Image))).map((i) => (i.image as NetworkImage).url).toList();
    expect(urls, ['$img/bike/image?v=1', '$img/moto/image?v=1', '$img/car/image?v=1', '$img/van/image?v=1', '$img/foot/image?v=1']);
    // 4 grandes tuiles (112 px) et une petite (70 px)
    expect(t.widgetList<VehicleImage>(find.byType(VehicleImage)).map((v) => v.size), [112, 112, 112, 112, 70]);
    await t.scrollUntilVisible(find.text('Rue 281, Zone 4'), 200, scrollable: find.byType(Scrollable).first);
    expect(find.text('Marcory · Awa'), findsOneWidget);
    expect(find.text('Envoyer un colis'), findsOneWidget);
    await t.tap(find.text('Rue 281, Zone 4'));
    await t.pumpAndSettle();
    expect(pushed, '/demandes/nouvelle?depuis=R9');
    t.state<NavigatorState>(find.byType(Navigator)).pop();
    await t.pumpAndSettle();
    await t.scrollUntilVisible(find.text('Voiture'), -200, scrollable: find.byType(Scrollable).first);
    await t.tap(find.text('Voiture'));
    await t.pumpAndSettle();
    expect(pushed, '/demandes/nouvelle?vehicule=car');
  });

  testWidgets('en-tête : « DoniGo » et « Suivre » ; « Suivre » ouvre le champ de référence', (t) async {
    await pumpHome(t);
    expect(find.text('DoniGo'), findsOneWidget);
    expect(find.text('Donigo'), findsNothing);
    expect(find.text('Suivre'), findsOneWidget);
    expect(t.getRect(find.text('Suivre')).top, lessThan(80)); // dans la barre du haut
    expect(find.text('Suivre un colis (référence)'), findsNothing);
    await t.tap(find.text('Suivre'));
    await t.pumpAndSettle();
    final field = find.widgetWithText(TextField, 'Suivre un colis (référence)');
    expect(field, findsOneWidget);
    expect(t.widget<TextField>(field).focusNode!.hasFocus, isTrue);
    await t.enterText(field, 'DNG-123');
    await t.testTextInput.receiveAction(TextInputAction.search);
    await t.pumpAndSettle();
    expect(pushed, '/livraisons?q=DNG-123');
  });

  testWidgets('menu ☰ : tiroir avec les raccourcis du compte', (t) async {
    await pumpHome(t);
    await t.tap(find.byTooltip('Menu'));
    await t.pumpAndSettle();
    for (final l in ['Mes livraisons', 'Notifications', 'Mes adresses', 'Mes destinataires', 'Reçus', 'Réclamations', 'Aide et assistance', 'Mon compte', 'Paramètres et sécurité']) {
      expect(
        find.descendant(of: find.byType(Drawer), matching: find.text(l)),
        findsOneWidget,
        reason: l,
      );
    }
    await t.tap(find.byTooltip('Fermer'));
    await t.pumpAndSettle();
    expect(find.text('Mes adresses'), findsNothing);
  });

  testWidgets('service fermé : tuiles et bouton inactifs', (t) async {
    await pumpHome(t, open: false);
    expect(find.text('Service bientôt disponible'), findsOneWidget);
    expect(t.widget<FilledButton>(find.ancestor(of: find.text('Envoyer un colis'), matching: find.byType(FilledButton))).onPressed, isNull);
    await t.tap(find.text('Moto'));
    await t.pump();
    expect(find.text('nouvelle'), findsNothing);
  });
}
