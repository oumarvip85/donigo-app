import 'dart:convert';

import 'package:donigo_livreur/core/api.dart';
import 'package:donigo_livreur/core/city.dart';
import 'package:donigo_livreur/core/session.dart';
import 'package:donigo_livreur/core/session_store.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';

/// Ville du livreur (déploiement des fonctions par ville) : choix dans la liste du tableau de bord, enregistrement.
void main() {
  testWidgets('carte « Dans quelle ville » : choix enregistré sur le serveur', (t) async {
    FlutterSecureStorage.setMockInitialValues({});
    Map? sent;
    final s = Session(
      Api(
        base: 'http://api.test',
        client: MockClient((r) async {
          if (r.method == 'PUT' && r.url.path.endsWith('/courier/city')) sent = jsonDecode(r.body) as Map;
          return http.Response(jsonEncode({'data': sent}), 200, headers: {'content-type': 'application/json'});
        }),
      ),
      storage: SessionStore('c'),
    );
    s.setMe({
      'city': null,
      'cities': ['Abidjan', 'Yamoussoukro'],
    }, persist: false);
    await t.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (c) => Scaffold(
            body: CityPromptCard(
              onDismiss: () {},
              onChoose: () async {
                final v = await pickCity(c, s.me['cities'] as List, null);
                if (v != null) await s.setCity(v);
              },
            ),
          ),
        ),
      ),
    );
    await t.tap(find.byKey(const Key('city-choose')));
    await t.pumpAndSettle();
    expect(find.text('Yamoussoukro'), findsOneWidget);
    await t.tap(find.byKey(const Key('city-Yamoussoukro')));
    await t.pumpAndSettle();
    await t.runAsync(() => Future.delayed(const Duration(milliseconds: 50)));
    expect(sent, {'city': 'Yamoussoukro'});
    expect(s.me['city'], 'Yamoussoukro');
  });
}
