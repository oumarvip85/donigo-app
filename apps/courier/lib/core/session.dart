import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:geolocator/geolocator.dart';

import 'api.dart';
import 'push.dart';
import 'session_store.dart';
import 'gps.dart';
import 'mission_tracking.dart';
import 'presence.dart';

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

  /// Carte « Votre ville » masquée pour cette ouverture de l'application.
  bool cityPromptHidden = false;

  /// Ville choisie (liste du tableau de bord) ; sert au déploiement des fonctions par ville.
  Future<void> setCity(String city) async {
    await api.put('/courier/city', {'city': city});
    setMe({...me, 'city': city});
    notifyListeners();
  }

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
    if (stage == Stage.app && !_reported) {
      _reported = true;
      MissionTracking.report(api); // dernier plantage éventuel (sans bloquer l'ouverture)
    }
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

  /// En ligne ou en mission : position toutes les 20 s application ouverte, et service natif Android
  /// (notification « En ligne ») qui continue application quittée ; sans position récente, plus de demandes.
  DateTime? _lastSent;

  bool _reported = false;

  // relais du partage de position de mission par l'application (service natif arrêté ou refusé par Android)
  Timer? _relay;
  DateTime? _trackSince;
  bool _relayBusy = false;
  int _relaySeq = 0;
  final _relayStream = 'd${DateTime.now().microsecondsSinceEpoch.toRadixString(36)}';
  final _relayReported = <String>{};

  void _syncTracking() {
    // mission en cours : partage de position dédié (service « Suivi de livraison »), qui remplace la présence
    final m = stage == Stage.app ? activeMission : null;
    final t = api.token;
    final tracked = m != null && trackedStatuses.contains(m['status']) && t != null;
    if (tracked) {
      MissionTracking.start(api.base, t, '${m['id']}');
      if (Presence.running) Presence.stop();
      _trackSince ??= DateTime.now();
      _relay ??= Timer.periodic(const Duration(seconds: 5), (_) => relayTick());
    } else {
      MissionTracking.stop();
      _relay?.cancel();
      _relay = null;
      _trackSince = null;
    }
    final need = stage == Stage.app && (online || activeMission != null);
    if (need && _track == null) {
      _track = Timer.periodic(const Duration(seconds: 20), (_) => sendPosition());
      if (!tracked) _startBackground();
    } else if (!need && _track != null) {
      _track?.cancel();
      _track = null;
      Presence.stop();
    } else if (need && !tracked) {
      _startBackground(); // jeton renouvelé ou mission terminée : présence relancée avec la session
    }
  }

  void _startBackground() {
    final t = api.token;
    if (t != null) Presence.start(api.base, t);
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

  /// Si le service natif n'a fait accepter aucun point depuis 30 s (refus Android, service tué), l'application
  /// envoie elle-même la position de la mission toutes les 5 s tant qu'elle est ouverte. Jamais de position inventée.
  @visibleForTesting
  Future<void> relayTick() async {
    final m = activeMission;
    if (m == null || _relayBusy || _trackSince == null || !trackedStatuses.contains(m['status'])) return;
    final (ago, last) = await MissionTracking.health();
    final warm = DateTime.now().difference(_trackSince!).inSeconds < 30;
    if ((ago >= 0 && ago < 30000) || (ago < 0 && warm)) return; // service natif opérationnel (ou démarrage)
    _relayBusy = true;
    try {
      final id = '${m['id']}';
      if (_relayReported.add(id) && MissionTracking.supported) {
        // une fois par mission : cause côté téléphone, pour corriger le service natif
        api.post('/courier/diagnostics', {'kind': 'tracking', 'message': 'Relais du suivi par l’application. Service natif : $last', 'app_version': Push.appVersion}).catchError((_) => null);
      }
      final p = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 10)),
      );
      await api.post('/courier/missions/$id/tracking', {
        'stream': _relayStream,
        'seq': ++_relaySeq,
        'captured_at': p.timestamp.toUtc().toIso8601String(),
        'lat': p.latitude,
        'lng': p.longitude,
        'accuracy_m': p.accuracy,
        'speed_mps': p.speed >= 0 ? p.speed : null,
        'bearing_deg': p.speed >= 1.5 && p.heading >= 0 ? p.heading : null,
      });
    } catch (_) {
      // GPS ou réseau indisponible : nouvel essai au prochain tour
    } finally {
      _relayBusy = false;
    }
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
    _relay?.cancel();
    _relay = null;
    _trackSince = null;
    Presence.stop();
    MissionTracking.stop();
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
