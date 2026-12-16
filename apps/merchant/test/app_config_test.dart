import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/app_config.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/home_map.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Fonctions réglées depuis le tableau de bord super administrateur : lecture, mémorisation hors ligne, boutons masqués.
void main() {
  HomeMap.locator = () async => throw 'Localisation désactivée : activez le GPS.';
  var features = <String, bool>{};
  var down = false;
  final api = Api(
    base: 'http://api.test',
    client: MockClient((r) async {
      if (r.url.path.endsWith('/app-config/expediteur')) {
        if (down) return http.Response('{"error":{"code":"server_error","message":"Panne"}}', 500, headers: {'content-type': 'application/json'});
        return http.Response(
          jsonEncode({
            'data': {'app': 'expediteur', 'version': 3, 'features': features},
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }
      Object data = [];
      if (r.url.path.endsWith('/sender/config')) data = {'open': true, 'vehicles': []};
      return http.Response(jsonEncode({'data': data}), 200, headers: {'content-type': 'application/json'});
    }),
  );
  tearDown(() {
    AppConfig.instance.stop();
    AppConfig.instance.reset();
  });

  test('par défaut tout est activé ; configuration lue puis gardée hors ligne', () async {
    SharedPreferences.setMockInitialValues({});
    expect(AppConfig.on('station'), isTrue);
    features = {'station': false, 'chat': true};
    await AppConfig.instance.start(api);
    expect(AppConfig.on('station'), isFalse);
    expect(AppConfig.on('chat'), isTrue);
    expect(AppConfig.on('inconnue'), isTrue);
    // redémarrage hors ligne : la dernière configuration connue s'applique
    AppConfig.instance.stop();
    AppConfig.instance.reset();
    down = true;
    await AppConfig.instance.start(api);
    expect(AppConfig.on('station'), isFalse);
    down = false;
  });

  testWidgets('accueil : boutons des fonctions désactivées masqués, réapparition sans redémarrer', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    final s = Session(api, storage: SessionStore('cfg'));
    s.stage = Stage.personal;
    features = {'station': false, 'group': false, 'immediate': true, 'scheduled': true};
    await t.runAsync(() => AppConfig.instance.start(api));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: AppConfigScope(
          child: MaterialApp.router(
            routerConfig: GoRouter(
              routes: [GoRoute(path: '/', builder: (c, st) => const SenderHomeScreen())],
            ),
          ),
        ),
      ),
    );
    for (var i = 0; i < 6; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    expect(find.text('Envoyer un colis'), findsOneWidget);
    expect(find.byKey(const Key('envoi-gare')), findsNothing);
    expect(find.byKey(const Key('envoi-groupe')), findsNothing);
    // réactivation depuis le tableau de bord : lue au retour au premier plan, l'écran se met à jour
    features = {'station': true, 'group': true};
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(find.byKey(const Key('envoi-gare')), findsOneWidget);
    expect(find.byKey(const Key('envoi-groupe')), findsOneWidget);
    // envoi groupé : immédiat uniquement, masqué si la livraison immédiate est coupée
    features = {'immediate': false};
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(find.byKey(const Key('envoi-groupe')), findsNothing);
    expect(find.text('Envoyer un colis'), findsOneWidget); // reste la livraison programmée
  });

  testWidgets('retour : choix « maintenant (payant) » masqué si désactivé', (t) async {
    AppConfig.instance.set({'return_now': false});
    String? mode = 'x';
    await t.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (c) => TextButton(onPressed: () async => mode = await askReturnMode(c), child: const Text('go')),
        ),
      ),
    );
    await t.tap(find.text('go'));
    await t.pumpAndSettle();
    expect(find.byKey(const Key('return-later')), findsOneWidget);
    expect(find.byKey(const Key('return-now')), findsNothing);
    await t.tap(find.byKey(const Key('return-later')));
    await t.pumpAndSettle();
    expect(mode, 'later');
  });
}
