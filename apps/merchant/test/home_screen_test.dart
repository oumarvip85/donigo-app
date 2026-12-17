import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:ui' show instantiateImageCodec;

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/core/vehicles.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/home_map.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:geolocator/geolocator.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// Accueil Expéditeur : tuiles des véhicules du tableau de bord, suivi, renvoi, bouton principal.
void main() {
  // capture d'écran : flutter test --dart-define=SHOT=true --update-goldens (écrit test/shots/, non versionné)
  const shot = bool.fromEnvironment('SHOT');
  const img = 'https://donigo.prix2gros.fr/api/v1/vehicle-types';
  final vehicles = [
    for (final v in [('bike', 'Vélo'), ('moto', 'Moto'), ('car', 'Voiture'), ('van', 'Camionnette'), ('foot', 'Coursier à pied')])
      {'value': v.$1, 'label': v.$2, 'image_url': shot ? 'http://127.0.0.1:8765/${v.$1}.png' : '$img/${v.$1}/image?v=1'},
  ];

  String? pushed;
  HomeMap.locator = () async => throw 'Localisation désactivée : activez le GPS.';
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
            for (final (id, label) in [('R8', 'Carrefour Siporex'), ('R7', 'Marché de Treichville')])
              {
                'id': id,
                'route': 'Cocody – Yopougon',
                'dropoff_label': label,
                'dropoff_commune': 'Yopougon',
                'recipient': 'Koné',
                'status': 'completed',
                'price_xof': 1200,
                'created_at': '2026-12-11T10:00:00Z',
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

  testWidgets('accueil : carte de la zone en haut, une ligne d’historique dessous, le reste en faisant défiler', (t) async {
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
    // carte de la zone de l'utilisateur à la place des tuiles ; position indisponible en test : message, pas de plantage
    expect(find.byKey(const Key('home-map')), findsOneWidget);
    expect(find.text('Bonjour Awa 👋'), findsNothing);
    expect(find.byType(VehicleImage), findsNothing);
    expect(find.byKey(const Key('home-map-issue')), findsOneWidget);
    // sous la carte : une seule ligne d'historique visible, la suivante en faisant défiler
    final mapRect = t.getRect(find.byKey(const Key('home-map')));
    final list = t.getRect(find.byKey(const Key('home-history')));
    expect(mapRect.bottom, lessThanOrEqualTo(list.top + 1));
    expect(mapRect.height, greaterThan(list.height * 2));
    final first = t.getRect(find.text('Rue 281, Zone 4'));
    expect(first.bottom, lessThanOrEqualTo(list.bottom));
    expect(t.getRect(find.text('Carrefour Siporex')).top, greaterThanOrEqualTo(list.bottom - 4));
    await t.drag(find.byKey(const Key('home-history')), const Offset(0, -300));
    await t.pumpAndSettle();
    expect(t.getRect(find.text('Carrefour Siporex')).bottom, lessThanOrEqualTo(list.bottom));
    expect(find.text('Envoyer un colis'), findsOneWidget);
    // expédition à l'intérieur : bouton plein bleu, texte sur une ligne, même hauteur que « Envoyer un colis »
    final gare = find.byKey(const Key('envoi-gare'));
    expect(find.text('Expédition à l’intérieur'), findsOneWidget);
    expect(t.getRect(gare).height, t.getRect(find.ancestor(of: find.text('Envoyer un colis'), matching: find.byType(OutlinedButton))).height);
    expect(t.getRect(find.text('Expédition à l’intérieur')).height, lessThan(40));
    await t.tap(find.text('Marché de Treichville'));
    await t.pumpAndSettle();
    expect(pushed, '/demandes/nouvelle?depuis=R7');
  });

  testWidgets('en-tête : logo DoniGo et « Suivre » ; « Suivre » ouvre le champ de référence', (t) async {
    await pumpHome(t);
    expect(find.bySemanticsLabel('DoniGo'), findsOneWidget); // logo officiel (image)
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

  testWidgets('service fermé : bouton inactif', (t) async {
    await pumpHome(t, open: false);
    expect(find.text('Service bientôt disponible'), findsOneWidget);
    expect(t.widget<OutlinedButton>(find.ancestor(of: find.text('Envoyer un colis'), matching: find.byType(OutlinedButton))).onPressed, isNull);
    expect(find.byKey(const Key('envoi-gare')), findsNothing);
  });

  testWidgets('carte : position trouvée puis suivie en temps réel, bouton « Ma position »', (t) async {
    final ctl = StreamController<Position>.broadcast();
    HomeMap.locator = () async => (5.35, -4.0, 8);
    HomeMap.positions = () => ctl.stream;
    addTearDown(() {
      HomeMap.locator = () async => throw 'Localisation désactivée : activez le GPS.';
      ctl.close();
    });
    await pumpHome(t);
    expect(find.byKey(const Key('home-map-issue')), findsNothing);
    expect(find.byIcon(Icons.my_location), findsOneWidget);
    expect(ctl.hasListener, isTrue); // flux de position ouvert
    await t.tap(find.byKey(const Key('home-recenter')));
    await t.pump();
    expect(find.byIcon(Icons.my_location), findsOneWidget);
  });
}
