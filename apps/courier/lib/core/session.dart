import 'dart:async';
import 'dart:convert';
import 'dart:ui' show Color;

import 'package:flutter/foundation.dart';
import 'package:geolocator/geolocator.dart';

import 'api.dart';
import 'push.dart';
import 'vault.dart';
import 'gps.dart';

enum Stage { loading, out, verify, app }

/// Session livreur : jeton (mémoire ; stockage sécurisé du système sur mobile, jamais sur le web), profil,
/// et suivi GPS périodique tant que le livreur est en ligne ou en mission.
class Session extends ChangeNotifier {
  Session(this.api, {Vault? storage}) : _store = kIsWeb ? null : (storage ?? Vault()) {
    api.onUnauthorized = () {
      _clear();
      expired = true;
      notifyListeners();
    };
    api.onToken = (t, exp) => _store?.write('l_token', '$t|${exp?.toIso8601String() ?? ''}');
  }

  final Api api;
  final Vault? _store;
  Stage stage = Stage.loading;
  Map<String, dynamic> me = {};
  bool expired = false;

  /// Adresse masquée à laquelle le code de vérification a été envoyé.
  String? sentTo;

  /// Dernière position envoyée et dernier problème GPS (affiché à l'accueil).
  DateTime? lastFix;
  String? gpsIssue;
  Timer? _track;

  bool get online => me['available'] == true;
  bool get approved => me['status'] == 'approved';
  Map? get activeMission => me['active_mission'] as Map?;

  Future<void> restore() async {
    final v = await _store?.read('l_token');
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

  /// Session persistante : seule une déconnexion volontaire ou un jeton révoqué (401) ramène à la connexion.
  /// Hors réseau, le dernier profil connu est affiché et le rechargement est retenté.
  Future<void> _resume() async {
    try {
      await reload();
    } on ApiError catch (e) {
      if (api.token == null) return; // 401 : session révoquée, déjà effacée
      // seul un 401 (session révoquée, traité par onUnauthorized) déconnecte ; toute autre erreur : nouvel essai
      if (e.status != 401) await _offline();
    } catch (_) {
      if (api.token != null) await _offline();
    }
  }

  Future<void> _offline() async {
    if (stage != Stage.app && stage != Stage.verify) {
      final c = await _store?.read('l_me');
      if (c != null) {
        try {
          setMe(jsonDecode(c) as Map);
        } catch (_) {}
      }
    }
    _retry?.cancel();
    _retry = Timer(const Duration(seconds: 10), () {
      if (api.token != null) _resume();
    });
  }

  Timer? _retry;

  Future<void> reload() async {
    final r = await api.get('/courier/me') as Map;
    setMe(r['me'] as Map);
  }

  void setMe(Map m) {
    me = Map<String, dynamic>.from(m);
    if (api.token != null) {
      _store?.write('l_me', jsonEncode(me));
      stage = me['email_verified'] == true ? Stage.app : Stage.verify;
    }
    _syncTracking();
    notifyListeners();
  }

  Future<void> apply(Map r) async {
    api.setToken(r['token'] as Map?);
    expired = false;
    final c = r['code'];
    if (c is Map) sentTo = '${c['destination']}';
    setMe(r['me'] as Map);
  }

  Future<void> login(String email, String password) async =>
      apply(await api.post('/courier/auth/login', {'email': email, 'password': password, 'device': kIsWeb ? 'web' : defaultTargetPlatform.name}) as Map);

  /// Passage en ligne : position GPS obligatoire (offres triées par proximité).
  Future<String?> goOnline() async {
    final p = await Gps.current();
    if (p.error != null) return p.error;
    final r = await api.post('/courier/availability', {'available': true, 'lat': p.lat, 'lng': p.lng, 'accuracy_m': p.accuracy}) as Map;
    lastFix = DateTime.now();
    gpsIssue = null;
    setMe(r['me'] as Map);
    return null;
  }

  Future<String?> goOffline() async {
    final r = await api.post('/courier/availability', {'available': false}) as Map;
    setMe(r['me'] as Map);
    return r['notice'] as String?;
  }

  /// Flux GPS avec service de premier plan (Android) : l'application reste active en arrière-plan
  /// (notification « En ligne ») et la position reste fraîche, sinon le serveur cesse d'envoyer les demandes.
  StreamSubscription<Position>? _bg;
  DateTime? _lastSent;

  void _syncTracking() {
    final need = stage == Stage.app && (online || activeMission != null);
    if (need && _track == null) {
      _track = Timer.periodic(const Duration(seconds: 20), (_) => sendPosition());
      _startBackground();
    } else if (!need && _track != null) {
      _track?.cancel();
      _track = null;
      _bg?.cancel();
      _bg = null;
    }
  }

  void _startBackground() {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android || _bg != null) return;
    try {
      _bg = Geolocator.getPositionStream(
        locationSettings: AndroidSettings(
          accuracy: LocationAccuracy.high,
          distanceFilter: 20,
          intervalDuration: const Duration(seconds: 15),
          foregroundNotificationConfig: const ForegroundNotificationConfig(
            notificationTitle: 'Donigo Livreur : vous êtes en ligne',
            notificationText: 'Vous recevez les demandes proches, même application fermée.',
            notificationChannelName: 'Livreur en ligne',
            notificationIcon: AndroidResource(name: 'ic_stat_donigo'),
            enableWakeLock: true,
            setOngoing: true,
            color: Color(0xFFD10AA4),
          ),
        ),
      ).listen((p) => _post(p.latitude, p.longitude, p.accuracy.round()), onError: (_) => _bg = null);
    } catch (_) {
      _bg = null;
    }
  }

  Future<void> _post(double lat, double lng, int acc) async {
    if (_lastSent != null && DateTime.now().difference(_lastSent!).inSeconds < 12) return;
    _lastSent = DateTime.now();
    try {
      await api.post('/courier/position', {'lat': lat, 'lng': lng, 'accuracy_m': acc});
      lastFix = DateTime.now();
      gpsIssue = null;
    } on ApiError catch (e) {
      gpsIssue = e.code == 'not_tracking' ? null : e.message;
    } catch (_) {}
    notifyListeners();
  }

  Future<void> sendPosition() async {
    final p = await Gps.current();
    if (p.error != null) {
      gpsIssue = p.error;
      notifyListeners();
      return;
    }
    _lastSent = null;
    await _post(p.lat!, p.lng!, p.accuracy ?? 0);
  }

  Future<void> logout() async {
    await Push.unregister(api, '/courier/devices');
    try {
      await api.post('/courier/logout');
    } catch (_) {}
    _clear();
    notifyListeners();
  }

  void _clear() {
    _track?.cancel();
    _track = null;
    _bg?.cancel();
    _bg = null;
    api.token = null;
    api.expiresAt = null;
    me = {};
    stage = Stage.out;
    _retry?.cancel();
    _store?.delete('l_token');
    _store?.delete('l_me');
  }
}
