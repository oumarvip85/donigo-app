import 'dart:convert';

import 'package:donigo_entreprise/core/api.dart';
import 'package:donigo_entreprise/core/app_config.dart';
import 'package:donigo_entreprise/core/session.dart';
import 'package:donigo_entreprise/core/session_store.dart';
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
  final api = Api(
    base: 'http://api.test',
    client: MockClient((r) async {
      if (r.url.path == '/api/v1/app-config/entreprise') {
        return http.Response(
          jsonEncode({
            'data': {'app': 'entreprise', 'version': 1, 'features': features},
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
}
