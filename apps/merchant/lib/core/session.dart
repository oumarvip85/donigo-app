import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'api.dart';

enum Stage { loading, out, onboarding, select, personal, app }

/// État de session : jeton (mémoire ; stockage sécurisé du système sur mobile, jamais sur le web), profil et organisation.
class Session extends ChangeNotifier {
  Session(this.api, {FlutterSecureStorage? storage})
    : _store = kIsWeb ? null : (storage ?? const FlutterSecureStorage()) {
    api.onUnauthorized = () {
      _clear();
      expired = true;
      notifyListeners();
    };
    api.onToken = (t, exp) => _store?.write(
      key: 'b_token',
      value: '$t|${exp?.toIso8601String() ?? ''}',
    );
  }

  final Api api;
  final FlutterSecureStorage? _store;
  Stage stage = Stage.loading;
  Map<String, dynamic>? me;
  String onboardingStep = 'verify';
  List organizations = const [];
  bool expired = false;

  Map get user => (me?['user'] as Map?) ?? const {};
  Map get org => (me?['organization'] as Map?) ?? const {};
  List get carriers => (me?['carriers'] as List?) ?? const [];
  int get unread => (me?['unread'] as int?) ?? 0;
  bool can(String p) =>
      ((user['permissions'] as List?) ?? const []).contains(p);
  bool get pending =>
      org['status'] == 'pending' ||
      !carriers.any(
        (c) => c['status'] == 'approved' || c['status'] == 'suspended',
      );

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
      me = Map<String, dynamic>.from(await api.get('/merchant/me') as Map);
      stage = Stage.app;
    } on ApiError catch (e) {
      if (e.code == 'onboarding_required') {
        final s = await api.get('/merchant/onboarding/status') as Map;
        onboardingStep = '${s['step']}';
        if (onboardingStep == 'personal') {
          me = {'user': s['me']};
          stage = Stage.personal;
        } else {
          stage = Stage.onboarding;
        }
      } else if (e.status == 401 || e.status == 403) {
        _clear();
      } else {
        rethrow;
      }
    }
    notifyListeners();
  }

  /// Applique la réponse de connexion / inscription : étape suivante.
  Future<void> apply(Map r) async {
    api.setToken(r['token'] as Map?);
    expired = false;
    final step = '${r['step']}';
    if (step == 'ok' || step == 'pending') {
      me = Map<String, dynamic>.from(r['me'] as Map);
      stage = Stage.app;
    } else if (step == 'personal') {
      // compte vérifié sans organisation : espace d'expédition personnel (D25)
      me = {'user': r['me']};
      onboardingStep = step;
      stage = Stage.personal;
    } else if (step == 'select') {
      organizations = (r['organizations'] as List?) ?? const [];
      stage = Stage.select;
    } else {
      onboardingStep = step;
      stage = Stage.onboarding;
    }
    notifyListeners();
  }

  Future<void> login(String email, String password) async => apply(
    await api.post('/merchant/auth/login', {
      'email': email,
      'password': password,
      'device': kIsWeb ? 'web' : defaultTargetPlatform.name,
    }) as Map,
  );

  Future<void> select(String orgId) async => apply(
    await api.post('/merchant/auth/select', {'organization': orgId}) as Map,
  );

  void setOrgToken(Map token) {
    api.setToken(token);
  }

  Future<void> logout() async {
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
