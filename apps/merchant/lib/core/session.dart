import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';

import 'api.dart';
import 'push.dart';
import 'vault.dart';

enum Stage { loading, out, onboarding, personal }

/// État de session : jeton (mémoire ; stockage sécurisé du système sur mobile, jamais sur le web) et profil de l'expéditeur.
class Session extends ChangeNotifier {
  Session(this.api, {Vault? storage}) : _store = kIsWeb ? null : (storage ?? Vault()) {
    api.onUnauthorized = () {
      _clear();
      expired = true;
      notifyListeners();
    };
    api.onToken = (t, exp) => _store?.write('b_token', '$t|${exp?.toIso8601String() ?? ''}');
  }

  final Api api;
  final Vault? _store;
  Stage stage = Stage.loading;
  Map<String, dynamic>? me;
  String onboardingStep = 'verify';
  List organizations = const [];
  bool expired = false;

  Map get user => (me?['user'] as Map?) ?? const {};
  int get unread => (me?['unread'] as int?) ?? 0;

  Future<void> restore() async {
    final v = await _store?.read('b_token');
    if (v == null || !v.contains('|')) {
      stage = Stage.out;
      notifyListeners();
      return;
    }
    final parts = v.split('|');
    api.token = parts[0];
    api.expiresAt = DateTime.tryParse(parts[1]);
    await _resume();
  }

  /// Session persistante : seule une déconnexion volontaire ou un jeton révoqué ramène à la connexion.
  /// Hors réseau, le dernier profil connu est affiché et le rechargement est retenté.
  Future<void> _resume() async {
    try {
      await reload();
    } catch (_) {
      if (api.token == null) return;
      if (me == null) {
        final c = await _store?.read('b_me');
        if (c != null) {
          try {
            me = {'user': Map<String, dynamic>.from(jsonDecode(c) as Map)};
            stage = Stage.personal;
            notifyListeners();
          } catch (_) {}
        }
      }
      _retry?.cancel();
      _retry = Timer(const Duration(seconds: 10), () {
        if (api.token != null) _resume();
      });
    }
  }

  Timer? _retry;

  void _saveMe() {
    final u = me?['user'];
    if (u is Map) _store?.write('b_me', jsonEncode(u));
  }

  Future<void> reload() async {
    try {
      final p = await api.get('/sender/profile') as Map;
      me = {'user': Map<String, dynamic>.from(p['data'] as Map)};
      stage = Stage.personal;
      _saveMe();
    } on ApiError catch (e) {
      if (e.code == 'email_unverified') {
        onboardingStep = 'verify';
        stage = Stage.onboarding;
      } else if (e.status == 403 && e.code == 'forbidden') {
        // jeton d'inscription (e-mail à vérifier) : on reprend l'inscription, sans déconnexion
        onboardingStep = 'verify';
        stage = Stage.onboarding;
      } else if (e.status == 401) {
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
      _saveMe();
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
    _retry?.cancel();
    _store?.delete('b_token');
    _store?.delete('b_me');
  }
}
