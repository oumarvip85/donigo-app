import 'dart:convert';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/app_config.dart';
import 'package:donigo_pro/core/ui.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/core/theme.dart';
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
  var extra = <String, dynamic>{};
  var down = false;
  final api = Api(
    base: 'http://api.test',
    client: MockClient((r) async {
      if (r.url.path.endsWith('/app-config/expediteur')) {
        if (down) return http.Response('{"error":{"code":"server_error","message":"Panne"}}', 500, headers: {'content-type': 'application/json'});
        return http.Response(
          jsonEncode({
            'data': {'app': 'expediteur', 'version': 3, 'features': features, ...extra},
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
    extra = {};
    AppConfig.instance.stop();
    AppConfig.instance.reset();
  });

  test('mise à jour : APK 32 bits pour les anciens téléphones', () {
    const u = 'https://donigo.prix2gros.fr/telechargement/donigo-expediteur.apk';
    expect(AppConfig.apkUrl(u, arm32: false), u);
    expect(AppConfig.apkUrl(u, arm32: true), 'https://donigo.prix2gros.fr/telechargement/donigo-expediteur-32bits.apk');
    expect(AppConfig.apkUrl(AppConfig.apkUrl(u, arm32: true), arm32: true), endsWith('-32bits.apk'));
    expect(AppConfig.apkUrl('', arm32: true), '');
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

  testWidgets('accueil : libellés, couleurs, textes et bandeau réglés depuis le tableau de bord', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    final s = Session(api, storage: SessionStore('cfg2'));
    s.stage = Stage.personal;
    features = {};
    extra = {
      'buttons': {
        'home_send': {'visible': true, 'label': 'Expédier maintenant', 'color': '#087D5D', 'on_color': '#FFFFFF'},
        'home_group': {'visible': false},
      },
      'texts': {'home_title': 'Livraison express à Abidjan'},
      'banner': {'text': 'Service réduit ce dimanche', 'tone': 'warning', 'id': 'abc123'},
      'contacts': {'phone': '+2250700000000'},
    };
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
    expect(find.text('Expédier maintenant'), findsOneWidget);
    expect(find.text('Envoyer un colis'), findsNothing);
    expect(find.text('Livraison express à Abidjan'), findsOneWidget);
    expect(find.byKey(const Key('envoi-groupe')), findsNothing);
    expect(find.byKey(const Key('envoi-gare')), findsOneWidget);
    final btn = t.widget<OutlinedButton>(find.ancestor(of: find.text('Expédier maintenant'), matching: find.byType(OutlinedButton)));
    expect(btn.style!.foregroundColor!.resolve({}), const Color(0xFF087D5D)); // fond blanc, texte et contour de la couleur réglée
    expect(btn.style!.backgroundColor!.resolve({}), Colors.white);
    // bandeau : affiché puis fermé, reste fermé pour ce texte
    expect(find.text('Service réduit ce dimanche'), findsOneWidget);
    await t.tap(find.byKey(const Key('app-banner-close')));
    await t.pump();
    expect(find.byKey(const Key('app-banner')), findsNothing);
    final prefs = await t.runAsync(SharedPreferences.getInstance);
    expect(prefs!.getString('app_banner_closed'), 'abc123');
    // retour aux réglages d'origine sans redémarrer
    extra = {};
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(find.text('Envoyer un colis'), findsOneWidget);
    expect(find.byKey(const Key('envoi-groupe')), findsOneWidget);
    expect(find.text('Proposez votre prix aux livreurs proches'), findsOneWidget);
  });

  testWidgets('Btn : bouton masqué, libellé et couleur réglés', (t) async {
    AppConfig.instance.apply({
      'features': {},
      'buttons': {
        'form_search': {'visible': true, 'label': 'Trouver un livreur', 'color': '#B42336', 'on_color': '#FFFFFF'},
        'courier_call': {'visible': false},
      },
    });
    await t.pumpWidget(
      AppConfigScope(
        child: MaterialApp(
          home: Scaffold(
            body: Column(
              children: [
                Btn('Chercher un livreur', cfg: 'form_search', onPressed: () {}),
                Btn('Appeler', cfg: 'courier_call', onPressed: () {}),
              ],
            ),
          ),
        ),
      ),
    );
    expect(find.text('Trouver un livreur'), findsOneWidget);
    expect(find.text('Appeler'), findsNothing);
  });

  testWidgets('aide : contacts du service client', (t) async {
    AppConfig.instance.apply({
      'features': {},
      'contacts': {'phone': '+2250700000000', 'whatsapp': '+2250500000000', 'email': null},
    });
    await t.pumpWidget(
      AppConfigScope(
        child: MaterialApp(
          home: Scaffold(
            body: SupportContacts(builder: (c, a) => Column(children: [for (final x in a) Text(x.$1)])),
          ),
        ),
      ),
    );
    expect(find.text('Appeler'), findsOneWidget);
    expect(find.text('WhatsApp'), findsOneWidget);
    expect(find.text('E-mail'), findsNothing);
  });

  testWidgets('thème : couleur principale et fond appliqués sans redémarrer, retour à l’origine', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    final s = Session(api, storage: SessionStore('cfg3'));
    s.stage = Stage.personal;
    features = {};
    await t.runAsync(() => AppConfig.instance.start(api));
    final router = GoRouter(
      routes: [GoRoute(path: '/', builder: (c, st) => const SenderHomeScreen())],
    );
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: AppConfigScope(
          child: Builder(
            builder: (c) => MaterialApp.router(theme: buildTheme(), routerConfig: router),
          ),
        ),
      ),
    );
    for (var i = 0; i < 6; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    // bouton d'accueil à fond blanc : la couleur (thème ou réglée) est celle du texte et du contour
    Color sendBg() => t.widget<OutlinedButton>(find.ancestor(of: find.text('Envoyer un colis'), matching: find.byType(OutlinedButton))).style!.foregroundColor!.resolve({})!;
    expect(sendBg(), C.defaultPrimary);
    extra = {
      'theme': {'primary': '#00695C', 'bg': '#FFFFFF'},
    };
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(C.primary, const Color(0xFF00695C));
    expect(C.bg, const Color(0xFFFFFFFF));
    expect(C.primarySoft, isNot(C.defaultPrimarySoft));
    expect(sendBg(), const Color(0xFF00695C)); // écran déjà ouvert redessiné
    for (var i = 0; i < 5; i++) {
      await t.pump(const Duration(milliseconds: 100)); // transition du thème
    }
    final ctx = t.element(find.text('Envoyer un colis'));
    expect(Theme.of(ctx).colorScheme.primary, const Color(0xFF00695C));
    // couleur d'un bouton réglée : prioritaire sur le thème
    extra = {
      'theme': {'primary': '#00695C', 'bg': null},
      'buttons': {
        'home_send': {'visible': true, 'label': null, 'color': '#B42336', 'on_color': '#FFFFFF'},
      },
    };
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(sendBg(), const Color(0xFFB42336));
    expect(C.bg, C.defaultBg);
    // couleurs d'origine
    extra = {};
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(sendBg(), C.defaultPrimary);
    expect(C.primarySoft, C.defaultPrimarySoft);
  });

  testWidgets('maintenance puis mise à jour obligatoire : écran bloquant, levé sans redémarrer', (t) async {
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    Api.appBuild = 158;
    addTearDown(() => Api.appBuild = 0);
    features = {};
    extra = {
      'maintenance': {'message': 'Mise à jour du service jusqu’à 14 h.', 'until': null},
      'contacts': {'phone': '+2250700000000'},
    };
    await t.runAsync(() => AppConfig.instance.start(api));
    await t.pumpWidget(
      AppConfigScope(
        child: MaterialApp(
          builder: (c, child) => AppGate(child: child!),
          home: const Scaffold(body: Text('ACCUEIL')),
        ),
      ),
    );
    expect(find.byKey(const Key('gate-maintenance')), findsOneWidget);
    expect(find.text('Mise à jour du service jusqu’à 14 h.'), findsOneWidget);
    expect(find.text('ACCUEIL'), findsNothing);
    expect(find.text('Appeler'), findsOneWidget); // contacts du service client
    // fin de maintenance, version minimale au-dessus de la version installée
    extra = {
      'update': {'min_build': 160, 'recommended_build': 160, 'message': null, 'url': 'https://donigo.prix2gros.fr/telechargement/donigo-expediteur.apk'},
    };
    await t.tap(find.byKey(const Key('gate-retry')));
    await t.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
    await t.pump();
    expect(find.byKey(const Key('gate-update')), findsOneWidget);
    expect(find.text('Télécharger la mise à jour'), findsOneWidget);
    // version installée suffisante : application ouverte, nouvelle version conseillée en bandeau
    extra = {
      'update': {'min_build': 150, 'recommended_build': 160, 'url': 'https://donigo.prix2gros.fr/telechargement/donigo-expediteur.apk'},
    };
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(find.text('ACCUEIL'), findsOneWidget);
    expect(AppConfig.instance.canUpdate, isTrue);
    await t.pumpWidget(
      AppConfigScope(
        child: const MaterialApp(home: Scaffold(body: AppBanner())),
      ),
    );
    await t.pump();
    expect(find.textContaining('Nouvelle version disponible'), findsOneWidget);
  });

  test('erreur « maintenance » du serveur : configuration relue ; numéro de version envoyé', () async {
    SharedPreferences.setMockInitialValues({});
    String? sent;
    var configCalls = 0;
    Api.appBuild = 158;
    addTearDown(() => Api.appBuild = 0);
    final a = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        if (r.url.path.endsWith('/app-config/expediteur')) {
          configCalls++;
          return http.Response(
            jsonEncode({
              'data': {
                'features': {},
                'maintenance': {'message': 'Maintenance', 'until': null},
              },
            }),
            200,
            headers: {'content-type': 'application/json'},
          );
        }
        sent = r.headers['x-app-build'];
        return http.Response(
          jsonEncode({
            'error': {'code': 'maintenance', 'message': 'Maintenance'},
          }),
          503,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
    await AppConfig.instance.start(a);
    expect(configCalls, 1);
    await expectLater(a.get('/sender/config'), throwsA(isA<ApiError>().having((e) => e.code, 'code', 'maintenance')));
    await Future<void>.delayed(const Duration(milliseconds: 20));
    expect(sent, '158');
    expect(configCalls, 2);
    expect(AppConfig.instance.maintenance?['message'], 'Maintenance');
  });
}
