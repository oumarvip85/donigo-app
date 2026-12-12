import 'dart:async';

import 'package:flutter/foundation.dart';

import 'api.dart';
import 'push.dart';
import 'session_store.dart';

enum Stage { loading, out, select, app }

/// Session de l'application Entreprise : jeton porteur « tenant » (stockage sécurisé du téléphone),
/// profil, rôle et permissions de l'entreprise choisie.
class Session extends ChangeNotifier {
  Session(this.api, {SessionStore? storage}) : _store = kIsWeb ? null : (storage ?? SessionStore('d')) {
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
  bool expired = false;
  String? ticket;
  List companies = const [];

  /// Notifications non lues (pastille de la cloche et du menu Compte).
  int unread = 0;

  Future<void> refreshUnread() async {
    try {
      final r = await api.get(t('/notifications'), {'per_page': 1}) as Map;
      final n = (r['unread'] as num?)?.toInt() ?? 0;
      if (n != unread) {
        unread = n;
        notifyListeners();
      }
    } catch (_) {}
  }

  Map get user => me ?? const {};
  Map get company => (user['company'] as Map?) ?? const {};
  bool can(String p) => ((user['permissions'] as List?) ?? const []).contains(p);

  /// Chemin de l'API mobile Entreprise.
  static String t(String p) => '/mobile/tenant$p';

  String get device => kIsWeb ? 'web' : defaultTargetPlatform.name;

  /// Problème pendant la restauration (réseau, serveur, coffre) : affiché sur l'écran de chargement, sans déconnexion.
  String? restoreIssue;
  int _gen = 0;
  Future<void>? _saving;
  Timer? _retry;
  int _attempt = 0;

  /// Restauration : seule une déconnexion volontaire ou un refus confirmé par le serveur (jeton inconnu, révoqué,
  /// expiré, accès retiré) ramène à la connexion. Aucune rotation de jeton côté application (renouvelé par le serveur).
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
      me = cached;
      stage = Stage.app;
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
    if (me != null) _store?.saveProfile(me!);
  }

  Future<void> reload() async {
    final g = _gen;
    final r = await api.get(t('/me')) as Map;
    if (g != _gen) return;
    me = Map<String, dynamic>.from(r['user'] as Map);
    stage = Stage.app;
    _saveMe();
    notifyListeners();
  }

  /// Connexion : la session doit être durablement enregistrée (écriture relue) avant d'entrer.
  Future<void> _apply(Map r) async {
    expired = false;
    if (r['step'] == 'select') {
      ticket = '${r['ticket']}';
      companies = (r['companies'] as List?) ?? const [];
      stage = Stage.select;
    } else {
      _gen++;
      api.setToken(r['token'] as Map?);
      try {
        await _saving;
      } on SessionStorageException {
        api.token = null;
        throw ApiError(0, 'storage', 'Impossible d’enregistrer la session sur ce téléphone. Réessayez.');
      }
      restoreIssue = null;
      me = Map<String, dynamic>.from(r['user'] as Map);
      _saveMe();
      ticket = null;
      stage = Stage.app;
    }
    notifyListeners();
  }

  Future<void> login(String email, String password) async => _apply(await api.post('/mobile/auth/tenant/token', {'email': email, 'password': password, 'device': device}) as Map);

  Future<void> choose(String companyId) async => _apply(await api.post('/mobile/auth/tenant/token/select', {'ticket': ticket, 'company': companyId}) as Map);

  void cancelSelect() {
    ticket = null;
    companies = const [];
    stage = Stage.out;
    notifyListeners();
  }

  Future<void> logout() async {
    debugPrint('auth: logout_requested');
    _gen++;
    _retry?.cancel();
    await Push.unregister(api, t('/devices'));
    try {
      await api.post(t('/logout'));
    } catch (_) {}
    _clear();
    notifyListeners();
  }

  void _clear() {
    api.token = null;
    api.expiresAt = null;
    me = null;
    stage = Stage.out;
    _retry?.cancel();
    restoreIssue = null;
    _store?.clear();
  }

  @override
  void dispose() {
    _retry?.cancel();
    super.dispose();
  }
}
