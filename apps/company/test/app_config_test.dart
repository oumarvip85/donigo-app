import 'dart:convert';

import 'package:donigo_entreprise/core/api.dart';
import 'package:donigo_entreprise/core/app_config.dart';
import 'package:donigo_entreprise/core/session.dart';
import 'package:donigo_entreprise/core/session_store.dart';
import 'package:donigo_entreprise/core/theme.dart';
import 'package:donigo_entreprise/router.dart';
import 'package:donigo_entreprise/screens/account.dart';
import 'package:material_ui/material_ui.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Fonctions de l'application entreprise réglées depuis le tableau de bord super administrateur.
void main() {
  var features = <String, bool>{};
  var extra = <String, dynamic>{};
  final api = Api(
    base: 'http://api.test',
    client: MockClient((r) async {
      if (r.url.path == '/api/v1/app-config/entreprise') {
        return http.Response(
          jsonEncode({
            'data': {'app': 'entreprise', 'version': 1, 'features': features, ...extra},
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }
      return http.Response(jsonEncode({'data': []}), 200, headers: {'content-type': 'application/json'});
    }),
  );
  tearDown(() {
    AppConfig.instance.stop();
    AppConfig.instance.reset();
  });

  testWidgets('compte : carte en direct et réclamations masquées si désactivées', (t) async {
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    final s = Session(api, storage: SessionStore('cfg'));
    s.me = {
      'name': 'Awa Koné',
      'permissions': ['dashboard.read', 'claims.read'],
      'company': {'name': 'Rapide CI'},
    };
    features = {'company_map': true, 'company_claims': true};
    await t.runAsync(() => AppConfig.instance.start(api));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: AppConfigScope(child: const MaterialApp(home: AccountScreen())),
      ),
    );
    await t.pump();
    expect(find.text('Carte en direct'), findsOneWidget);
    expect(find.text('Réclamations'), findsOneWidget);
    features = {'company_map': false, 'company_claims': false};
    await t.runAsync(() => AppConfig.instance.refresh());
    await t.pump();
    expect(find.text('Carte en direct'), findsNothing);
    expect(find.text('Réclamations'), findsNothing);
  });

  testWidgets('compte : contacts du service client réglés depuis le tableau de bord', (t) async {
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({});
    final s = Session(api, storage: SessionStore('cfg2'));
    s.me = {
      'name': 'Awa Koné',
      'permissions': ['dashboard.read'],
      'company': {'name': 'Rapide CI'},
    };
    features = {};
    extra = {
      'contacts': {'phone': '+2250700000000', 'whatsapp': '+2250500000000', 'email': null},
      'banner': {'text': 'Maintenance ce soir à 22 h', 'tone': 'warning', 'id': 'm1'},
    };
    await t.runAsync(() => AppConfig.instance.start(api));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: AppConfigScope(
          child: const MaterialApp(
            home: Scaffold(
              body: Column(
                children: [
                  AppBanner(),
                  Expanded(child: AccountScreen()),
                ],
              ),
            ),
          ),
        ),
      ),
    );
    await t.pump();
    expect(find.text('Maintenance ce soir à 22 h'), findsOneWidget);
    await t.scrollUntilVisible(find.byKey(const Key('support-contacts')), 200, scrollable: find.byType(Scrollable).last);
    expect(find.text('Service client DoniGo'), findsOneWidget);
    expect(find.text('WhatsApp'), findsOneWidget);
    expect(find.text('E-mail'), findsNothing);
    extra = {};
  });

  test('thème : couleurs appliquées puis origine rétablie', () {
    AppConfig.instance.apply({
      'features': {},
      'theme': {'primary': '#6A1B9A', 'bg': '#F7F3EE'},
    });
    expect(C.primary, const Color(0xFF6A1B9A));
    expect(C.bg, const Color(0xFFF7F3EE));
    expect(buildTheme().scaffoldBackgroundColor, const Color(0xFFF7F3EE));
    expect(buildTheme().colorScheme.primary, const Color(0xFF6A1B9A));
    // couleur invalide ignorée : couleur d'origine
    AppConfig.instance.apply({
      'features': {},
      'theme': {'primary': 'rouge', 'bg': null},
    });
    expect(C.primary, C.defaultPrimary);
    expect(C.bg, C.defaultBg);
  });

  testWidgets('écran bloquant : maintenance, mise à jour obligatoire, puis application ouverte', (t) async {
    SharedPreferences.setMockInitialValues({});
    Api.appBuild = 158;
    addTearDown(() => Api.appBuild = 0);
    AppConfig.instance.apply({
      'features': {},
      'maintenance': {'message': 'Maintenance du service', 'until': '2030-01-02T13:30:00Z'},
    });
    await t.pumpWidget(
      AppConfigScope(
        child: MaterialApp(
          builder: (c, child) => AppGate(child: child!),
          home: const Scaffold(body: Text('ACCUEIL')),
        ),
      ),
    );
    expect(find.byKey(const Key('gate-maintenance')), findsOneWidget);
    expect(find.textContaining('Retour prévu le'), findsOneWidget);
    AppConfig.instance.apply({
      'features': {},
      'update': {'min_build': 159, 'url': 'https://donigo.prix2gros.fr/telechargement/x.apk'},
    });
    await t.pump();
    expect(find.byKey(const Key('gate-update')), findsOneWidget);
    AppConfig.instance.apply({
      'features': {},
      'update': {'min_build': 158},
    });
    await t.pump();
    expect(find.text('ACCUEIL'), findsOneWidget);
  });
}
