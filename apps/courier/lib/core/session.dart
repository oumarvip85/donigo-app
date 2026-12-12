import 'dart:async';
import 'dart:ui' show Color;

import 'package:flutter/foundation.dart';
import 'package:geolocator/geolocator.dart';

import 'api.dart';
import 'push.dart';
import 'session_store.dart';
import 'gps.dart';

enum Stage { loading, out, verify, app }

/// Session livreur : jeton (mémoire ; coffre sécurisé du téléphone sur mobile, jamais sur le web), profil,
/// et suivi GPS périodique tant que le livreur est en ligne ou en mission.
///
/// Restauration : seule une déconnexion volontaire ou un refus confirmé par le serveur (jeton inconnu, révoqué,
/// expiré) ramène à l'écran de connexion. Hors réseau, erreur serveur ou coffre momentanément illisible :
/// la session est conservée, l'écran de chargement l'indique et réessaie.
class Session extends ChangeNotifier {
  Session(this.api, {SessionStore? storage}) : _store = kIsWeb ? null : (storage ?? SessionStore('l')) {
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
  Map<String, dynamic> me = {};
  bool expired = false;

  /// Problème pendant la restauration (réseau, serveur, coffre) : affiché sur l'écran de chargement, sans déconnexion.
  String? restoreIssue;

  /// Génération de session : une réponse arrivée après une déconnexion ou un changement de compte est ignorée.
  int _gen = 0;
  Future<void>? _saving;
  Timer? _retry;
  int _attempt = 0;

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
    if (cached != null && stage == Stage.loading) setMe(cached, persist: false);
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

  Future<void> reload() async {
    final g = _gen;
    final r = await api.get('/courier/me') as Map;
    if (g != _gen) return;
    setMe(r['me'] as Map);
  }

  void setMe(Map m, {bool persist = true}) {
    me = Map<String, dynamic>.from(m);
    if (api.token != null) {
      if (persist) _store?.saveProfile(me);
      stage = me['email_verified'] == true ? Stage.app : Stage.verify;
    }
    _syncTracking();
    notifyListeners();
  }

  /// Connexion / inscription : la session doit être durablement enregistrée (écriture relue) avant d'entrer.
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
    debugPrint('auth: logout_requested');
    _gen++;
    _retry?.cancel();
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
    restoreIssue = null;
    _store?.clear();
  }

  @override
  void dispose() {
    _retry?.cancel();
    super.dispose();
  }
}
