import 'dart:async';

import 'package:flutter/foundation.dart';

import 'api.dart';
import 'push.dart';
import 'session_store.dart';

enum Stage { loading, out, onboarding, personal }

/// État de session : jeton (mémoire ; coffre sécurisé du téléphone sur mobile, jamais sur le web) et profil de l'expéditeur.
///
/// Restauration : seule une déconnexion volontaire ou un refus confirmé par le serveur (jeton inconnu, révoqué,
/// expiré) ramène à l'écran de connexion. Hors réseau, erreur serveur ou coffre momentanément illisible :
/// la session est conservée, l'écran de chargement l'indique et réessaie.
class Session extends ChangeNotifier {
  Session(this.api, {SessionStore? storage}) : _store = kIsWeb ? null : (storage ?? SessionStore('b')) {
    api.onUnauthorized = () {
      _gen++;
      debugPrint('auth: session_revoked');
      _clear();
      expired = true;
      notifyListeners();
    };
    api.onToken = (t, exp) => _saving = _store?.save(t, exp);
  }

  final Api api;
  final SessionStore? _store;
  Stage stage = Stage.loading;
  Map<String, dynamic>? me;
  String onboardingStep = 'verify';
  List organizations = const [];
  bool expired = false;

  /// Problème pendant la restauration (réseau, serveur, coffre) : affiché sur l'écran de chargement, sans déconnexion.
  String? restoreIssue;
  int _gen = 0;
  Future<void>? _saving;
  Timer? _retry;
  int _attempt = 0;

  Map get user => (me?['user'] as Map?) ?? const {};

  /// Carte « Votre ville » masquée pour cette ouverture de l'application.
  bool cityPromptHidden = false;

  /// Ville choisie (liste du tableau de bord) ; sert au déploiement des fonctions par ville.
  Future<void> setCity(String city) async {
    await api.put('/sender/city', {'city': city});
    final u = me?['user'];
    if (u is Map) {
      u['city'] = city;
      _saveMe();
    }
    notifyListeners();
  }

  int get unread => (me?['unread'] as int?) ?? 0;

  Future<void> restore() async {
    debugPrint('auth: auth_restore_started');
    restoreIssue = null;
    StoredSession? s;
    try {
      s = await _store?.read();
    } on SessionStorageException catch (e) {
      debugPrint('auth: secure_storage_read_failed ${e.reason}');
      restoreIssue = 'Lecture de la session impossible sur ce téléphone pour le moment.';
      notifyListeners();
      _retryLater(restore);
      return;
    }
    debugPrint('auth: session_present ${s != null}');
    if (s == null) {
      stage = Stage.out;
      notifyListeners();
      return;
    }
    api.token = s.token;
    api.expiresAt = s.expiresAt;
    final cached = await _store?.readProfile();
    if (cached != null && stage == Stage.loading) {
      me = {'user': cached};
      stage = Stage.personal;
      notifyListeners();
    }
    await _resume();
  }

  /// Réessai manuel depuis l'écran de chargement.
  void retryNow() {
    _retry?.cancel();
    _attempt = 0;
    api.token == null ? restore() : _resume();
  }

  Future<void> _resume() async {
    final g = _gen;
    try {
      await reload();
      if (g != _gen) return;
      restoreIssue = null;
      _attempt = 0;
      debugPrint('auth: auth_restore_completed');
    } on ApiError catch (e) {
      if (g != _gen || api.token == null) return; // fin de session confirmée : déjà traitée
      debugPrint('auth: refresh_retryable_error ${e.status} ${e.code}');
      restoreIssue = e.message;
      notifyListeners();
      _retryLater(_resume);
    } catch (e) {
      if (g != _gen || api.token == null) return;
      debugPrint('auth: refresh_retryable_error ${e.runtimeType}');
      restoreIssue = 'Connexion impossible. Nouvel essai automatique…';
      notifyListeners();
      _retryLater(_resume);
    }
  }

  void _retryLater(Future<void> Function() f) {
    _retry?.cancel();
    final secs = [5, 10, 20, 30, 60][_attempt.clamp(0, 4)];
    _attempt++;
    _retry = Timer(Duration(seconds: secs), f);
  }

  void _saveMe() {
    final u = me?['user'];
    if (u is Map) _store?.saveProfile(u);
  }

  Future<void> reload() async {
    final g = _gen;
    try {
      final p = await api.get('/sender/profile') as Map;
      if (g != _gen) return;
      me = {'user': Map<String, dynamic>.from(p['data'] as Map)};
      stage = Stage.personal;
      _saveMe();
    } on ApiError catch (e) {
      if (g != _gen) return;
      if (e.code == 'email_unverified' || (e.status == 403 && e.code == 'forbidden')) {
        // jeton d'inscription (e-mail à vérifier) : on reprend l'inscription, sans déconnexion
        onboardingStep = 'verify';
        stage = Stage.onboarding;
      } else {
        rethrow; // 401 confirmé : déjà traité par onUnauthorized ; autres erreurs : session conservée, nouvel essai
      }
    }
    notifyListeners();
  }

  /// Applique la réponse de connexion / inscription : la session doit être durablement enregistrée (écriture relue).
  Future<void> apply(Map r) async {
    _gen++;
    api.setToken(r['token'] as Map?);
    try {
      await _saving;
    } on SessionStorageException {
      api.token = null;
      throw ApiError(0, 'storage', 'Impossible d’enregistrer la session sur ce téléphone. Réessayez.');
    }
    expired = false;
    restoreIssue = null;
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
    debugPrint('auth: logout_requested');
    _gen++;
    _retry?.cancel();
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
    restoreIssue = null;
    _retry?.cancel();
    _store?.clear();
  }

  @override
  void dispose() {
    _retry?.cancel();
    super.dispose();
  }
}
