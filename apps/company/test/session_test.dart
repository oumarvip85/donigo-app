import 'dart:async';
import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:donigo_entreprise/core/api.dart';
import 'package:donigo_entreprise/core/session.dart';
import 'package:donigo_entreprise/core/session_store.dart';

/// Persistance de session (cause racine : jeton tronqué à « id » au démarrage à froid) et machine d'états de restauration.
const token = '42|Xq9SecretDeTest0000000000000000000000000';

http.Response json(int code, Object body) => http.Response(jsonEncode(body), code, headers: {'content-type': 'application/json'});

Future<Session> boot(Future<http.Response> Function(http.Request r) h, {Map<String, String>? secure, Map<String, Object>? prefs}) async {
  FlutterSecureStorage.setMockInitialValues(secure ?? {SessionStore.key: SessionStore.encode(StoredSession(token))});
  SharedPreferences.setMockInitialValues(prefs ?? {});
  final s = Session(
    Api(base: 'http://api.test', client: MockClient(h)),
    storage: SessionStore('d'),
  );
  await s.restore();
  return s;
}

Future<String?> stored() => const FlutterSecureStorage().read(key: SessionStore.key);

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('SessionStore', () {
    test('ancien format « id|secret|échéance » : jeton complet conservé (régression cause racine)', () {
      expect(SessionStore.decodeLegacy('$token|')!.token, token);
      expect(SessionStore.decodeLegacy('$token|2027-01-01T00:00:00.000Z')!.token, token);
      expect(SessionStore.decodeLegacy('$token|2027-01-01T00:00:00.000Z')!.expiresAt, isNotNull);
      expect(SessionStore.decodeLegacy('42|'), isNull);
      expect(SessionStore.decodeLegacy('42'), isNull);
    });

    test('migration unique depuis l\'ancien emplacement sécurisé puis suppression de l\'ancienne copie', () async {
      FlutterSecureStorage.setMockInitialValues({'d_token': '$token|', 'd_me': '{"id":"x"}'});
      SharedPreferences.setMockInitialValues({});
      final st = SessionStore('d');
      expect((await st.read())!.token, token);
      expect(await const FlutterSecureStorage().read(key: 'd_token'), isNull);
      expect(SessionStore.decode((await stored())!)!.token, token);
      expect(await st.readProfile(), {'id': 'x'});
    });

    test('migration depuis la copie non chiffrée de la version précédente, puis effacement de cette copie', () async {
      FlutterSecureStorage.setMockInitialValues({});
      SharedPreferences.setMockInitialValues({'vault.d_token': '$token|'});
      expect((await SessionStore('d').read())!.token, token);
      expect((await SharedPreferences.getInstance()).getString('vault.d_token'), isNull);
      expect(await stored(), isNotNull);
    });

    test('écriture relue et vérifiée ; aucune session -> null', () async {
      FlutterSecureStorage.setMockInitialValues({});
      SharedPreferences.setMockInitialValues({});
      final st = SessionStore('d');
      expect(await st.read(), isNull);
      await st.save(token, null);
      expect((await st.read())!.token, token);
    });

    test('enveloppe illisible : erreur de stockage, jamais d\'effacement silencieux', () async {
      FlutterSecureStorage.setMockInitialValues({SessionStore.key: 'corrompu'});
      SharedPreferences.setMockInitialValues({});
      await expectLater(SessionStore('d').read(), throwsA(isA<SessionStorageException>()));
      expect(await stored(), 'corrompu');
    });
  });

  group('Restauration (T02-T08, T16, T19)', () {
    test('démarrage à froid : le jeton COMPLET est envoyé et la session restaurée', () async {
      String? auth;
      final s = await boot((r) async {
        auth = r.headers['Authorization'];
        return json(200, {
          'user': {
            'id': 'u1',
            'company': {'id': 'co1'},
            'permissions': [],
          },
        });
      });
      expect(auth, 'Bearer $token');
      expect(s.stage, Stage.app);
      s.dispose();
    });

    for (final c in [
      ('hors ligne', () => throw const SocketExceptionLike()),
      (
        'erreur 500',
        () => json(500, {
          'error': {'code': 'server_error', 'message': 'x'},
        }),
      ),
      (
        '429',
        () => json(429, {
          'error': {'code': 'too_many', 'message': 'x'},
        }),
      ),
      (
        '403',
        () => json(403, {
          'error': {'code': 'forbidden_other', 'message': 'x'},
        }),
      ),
      ('401 sans réponse API (proxy)', () => http.Response('<html>401</html>', 401)),
    ]) {
      test('${c.$1} : session conservée, pas d\'écran de connexion', () async {
        final s = await boot((r) async => c.$2());
        expect(s.stage, isNot(Stage.out));
        expect(s.api.token, token);
        expect(await stored(), isNotNull);
        s.dispose();
      });
    }

    test('hors ligne avec profil connu : application ouverte hors ligne', () async {
      FlutterSecureStorage.setMockInitialValues({
        SessionStore.key: SessionStore.encode(StoredSession(token)),
        SessionStore.profileKey: jsonEncode(
          {
            'user': {
              'id': 'u1',
              'company': {'id': 'co1'},
              'permissions': [],
            },
          }.values.first,
        ),
      });
      SharedPreferences.setMockInitialValues({});
      final s = Session(
        Api(base: 'http://api.test', client: MockClient((r) async => throw const SocketExceptionLike())),
        storage: SessionStore('d'),
      );
      await s.restore();
      expect(s.stage, Stage.app);
      expect(s.restoreIssue, isNotNull);
      s.dispose();
    });

    test('401 confirmé par le serveur (jeton révoqué) : retour à la connexion et effacement', () async {
      final s = await boot(
        (r) async => json(401, {
          'error': {'code': 'session_revoked', 'message': 'x'},
        }),
      );
      expect(s.stage, Stage.out);
      expect(await stored(), isNull);
      s.dispose();
    });

    test('aucune session enregistrée : écran de connexion', () async {
      final s = await boot(
        (r) async => json(200, {
          'user': {
            'id': 'u1',
            'company': {'id': 'co1'},
            'permissions': [],
          },
        }),
        secure: {},
      );
      expect(s.stage, Stage.out);
      s.dispose();
    });

    test('déconnexion volontaire puis réponse tardive de l\'ancienne session ignorée', () async {
      final late = Completer<http.Response>();
      var calls = 0;
      FlutterSecureStorage.setMockInitialValues({SessionStore.key: SessionStore.encode(StoredSession(token))});
      SharedPreferences.setMockInitialValues({});
      final s = Session(
        Api(
          base: 'http://api.test',
          client: MockClient((r) async {
            if (r.url.path == '/api/v1/mobile/tenant/me' && calls++ == 0) return late.future;
            return json(200, {});
          }),
        ),
        storage: SessionStore('d'),
      );
      final restoring = s.restore();
      await Future<void>.delayed(const Duration(milliseconds: 50));
      await s.logout();
      late.complete(
        json(200, {
          'user': {
            'id': 'u1',
            'company': {'id': 'co1'},
            'permissions': [],
          },
        }),
      );
      await restoring;
      expect(s.stage, Stage.out);
      expect(await stored(), isNull);
      s.dispose();
    });
  });
}

class SocketExceptionLike implements Exception {
  const SocketExceptionLike();
}
