import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'api.dart';
import 'push.dart';

enum Stage { loading, out, onboarding, personal }

/// État de session : jeton (mémoire ; stockage sécurisé du système sur mobile, jamais sur le web) et profil de l'expéditeur.
class Session extends ChangeNotifier {
  Session(this.api, {FlutterSecureStorage? storage}) : _store = kIsWeb ? null : (storage ?? const FlutterSecureStorage()) {
    api.onUnauthorized = () {
      _clear();
      expired = true;
      notifyListeners();
    };
    api.onToken = (t, exp) => _store?.write(key: 'b_token', value: '$t|${exp?.toIso8601String() ?? ''}');
  }

  final Api api;
  final FlutterSecureStorage? _store;
  Stage stage = Stage.loading;
  Map<String, dynamic>? me;
  String onboardingStep = 'verify';
  List organizations = const [];
  bool expired = false;

  Map get user => (me?['user'] as Map?) ?? const {};
  int get unread => (me?['unread'] as int?) ?? 0;

  Future<void> restore() async {
    final v = await _store?.read(key: 'b_token');
    if (v == null || !v.contains('|')) {
      stage = Stage.out;
      notifyListeners();
      return;
    }
    final parts = v.split('|');
    api.token = parts[0];
    api.expiresAt = DateTime.tryParse(parts[1]);
    await reload();
  }

  Future<void> reload() async {
    try {
      final p = await api.get('/sender/profile') as Map;
      me = {'user': Map<String, dynamic>.from(p['data'] as Map)};
      stage = Stage.personal;
    } on ApiError catch (e) {
      if (e.code == 'email_unverified') {
        onboardingStep = 'verify';
        stage = Stage.onboarding;
      } else if (e.status == 401 || e.status == 403) {
        _clear();
      } else {
        rethrow;
      }
    }
    notifyListeners();
  }

  /// Applique la réponse de connexion / inscription : vérification de l'e-mail ou espace personnel.
  Future<void> apply(Map r) async {
    api.setToken(r['token'] as Map?);
    expired = false;
    final step = '${r['step']}';
    if (step == 'personal') {
      me = {'user': r['me']};
      onboardingStep = step;
      stage = Stage.personal;
    } else {
      onboardingStep = step;
      stage = Stage.onboarding;
    }
    notifyListeners();
  }

  Future<void> login(String email, String password) async =>
      apply(await api.post('/merchant/auth/login', {'email': email, 'password': password, 'space': 'sender', 'device': kIsWeb ? 'web' : defaultTargetPlatform.name}) as Map);

  Future<void> logout() async {
    await Push.unregister(api, '/sender/devices');
    try {
      await api.post('/merchant/logout');
    } catch (_) {}
    _clear();
    notifyListeners();
  }

  void setUnread(int n) {
    if (me != null) {
      me!['unread'] = n;
      notifyListeners();
    }
  }

  void _clear() {
    api.token = null;
    api.expiresAt = null;
    me = null;
    stage = Stage.out;
    _store?.delete(key: 'b_token');
  }
}
