import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'api.dart';
import 'push.dart';

enum Stage { loading, out, select, app }

/// Session de l'application Entreprise : jeton porteur « tenant » (stockage sécurisé du téléphone),
/// profil, rôle et permissions de l'entreprise choisie.
class Session extends ChangeNotifier {
  Session(this.api, {FlutterSecureStorage? storage}) : _store = kIsWeb ? null : (storage ?? const FlutterSecureStorage()) {
    api.onUnauthorized = () {
      _clear();
      expired = true;
      notifyListeners();
    };
    api.onToken = (t, exp) => _store?.write(key: 'd_token', value: '$t|${exp?.toIso8601String() ?? ''}');
  }

  final Api api;
  final FlutterSecureStorage? _store;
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

  Future<void> restore() async {
    final v = await _store?.read(key: 'd_token');
    if (v == null || !v.contains('|')) {
      stage = Stage.out;
      notifyListeners();
      return;
    }
    final parts = v.split('|');
    api.token = parts[0];
    api.expiresAt = DateTime.tryParse(parts[1]);
    try {
      // rotation du jeton à moins de 24 h de son expiration
      if (api.expiresAt != null && api.expiresAt!.difference(DateTime.now()).inHours < 24) {
        final r = await api.post(t('/token/refresh')) as Map;
        api.setToken(r['token'] as Map?);
      }
      await reload();
    } on ApiError catch (e) {
      if (api.token == null) return; // 401 : session révoquée, déjà effacée
      if (e.status == 0 || e.status >= 500) {
        await _offline();
      } else {
        _clear();
        notifyListeners();
      }
    } catch (_) {
      if (api.token != null) await _offline();
    }
  }

  /// Session persistante : hors réseau, dernier profil connu affiché et nouvelle tentative.
  Future<void> _offline() async {
    if (me == null) {
      final c = await _store?.read(key: 'd_me');
      if (c != null) {
        try {
          me = Map<String, dynamic>.from(jsonDecode(c) as Map);
          stage = Stage.app;
          notifyListeners();
        } catch (_) {}
      }
    }
    _retry?.cancel();
    _retry = Timer(const Duration(seconds: 10), () async {
      if (api.token == null) return;
      try {
        await reload();
      } on ApiError catch (e) {
        if (api.token != null && (e.status == 0 || e.status >= 500)) await _offline();
      } catch (_) {
        if (api.token != null) await _offline();
      }
    });
  }

  Timer? _retry;

  void _saveMe() {
    if (me != null) _store?.write(key: 'd_me', value: jsonEncode(me));
  }

  Future<void> reload() async {
    final r = await api.get(t('/me')) as Map;
    me = Map<String, dynamic>.from(r['user'] as Map);
    stage = Stage.app;
    _saveMe();
    notifyListeners();
  }

  void _apply(Map r) {
    expired = false;
    if (r['step'] == 'select') {
      ticket = '${r['ticket']}';
      companies = (r['companies'] as List?) ?? const [];
      stage = Stage.select;
    } else {
      api.setToken(r['token'] as Map?);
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
    _store?.delete(key: 'd_token');
    _store?.delete(key: 'd_me');
  }
}
