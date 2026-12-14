import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'api.dart';
import 'push.dart';

/// Statuts où la position du livreur est partagée (étapes vers la collecte, la remise ou le retour, et attentes sur place).
const trackedStatuses = {'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'RETURNING'};

/// Télémétrie GPS de la mission en cours : service natif Android « Suivi de livraison » (survit à l'interface),
/// arrêté à la fin de la mission par le serveur ou par l'application.
class MissionTracking {
  static const _ch = MethodChannel('donigo/presence');
  static bool get supported => !kIsWeb && defaultTargetPlatform == TargetPlatform.android;
  static String? running;

  /// Démarre (ou relance avec une nouvelle session) le partage pour la mission ; sans effet si déjà actif à l'identique.
  static Future<void> start(String base, String token, String mission) async {
    final key = '$mission|$token';
    if (!supported || running == key) return;
    try {
      final ok = await _ch.invokeMethod<bool>('missionStart', {'base': base, 'token': token, 'mission': mission});
      if (ok == true) running = key;
    } catch (_) {}
  }

  /// État du service natif : ms depuis le dernier point accepté par le serveur (-1 : aucun) et dernier résultat.
  static Future<(int, String)> health() async {
    if (!supported) return (-1, 'non pris en charge');
    try {
      final m = await _ch.invokeMethod<Map>('missionHealth');
      return (((m?['okAgoMs'] ?? -1) as num).toInt(), '${m?['last'] ?? ''}');
    } catch (_) {
      return (-1, 'indisponible');
    }
  }

  static Future<void> stop() async {
    if (!supported || running == null) return;
    running = null;
    try {
      await _ch.invokeMethod('missionStop');
    } catch (_) {}
  }

  /// Vrai si l'APK contient une clé Google des cartes (navigation guidée Google intégrée) et si la navigation
  /// Google n'a pas fait planter cette version de l'application sur ce téléphone (sinon carte DoniGo).
  static Future<bool> navAvailable() async {
    if (!supported) return false;
    try {
      final p = await SharedPreferences.getInstance();
      if (p.getString(_navOff) == Push.appVersion) return false;
      return await _ch.invokeMethod<bool>('navAvailable') ?? false;
    } catch (_) {
      return false;
    }
  }

  static const _navPending = 'nav_sdk_pending', _navOff = 'nav_sdk_off';

  /// Navigation Google en cours d'ouverture ou affichée : si l'application s'arrête brutalement pendant ce temps,
  /// le lancement suivant le détecte et repasse sur la carte DoniGo.
  static Future<void> navGuard(bool active) async {
    try {
      final p = await SharedPreferences.getInstance();
      active ? await p.setBool(_navPending, true) : await p.remove(_navPending);
    } catch (_) {}
  }

  /// Au lancement : envoie le dernier plantage (pile technique) et désactive la navigation Google si elle en est la cause.
  static Future<void> report(Api api) async {
    if (!supported) return;
    try {
      final p = await SharedPreferences.getInstance();
      final navCrash = p.getBool(_navPending) == true;
      final last = await _ch.invokeMethod<Map>('lastCrash');
      if (!navCrash && last == null) return;
      await p.remove(_navPending);
      if (navCrash) await p.setString(_navOff, Push.appVersion);
      final device = '${last?['device'] ?? await _ch.invokeMethod<String>('device') ?? ''}';
      await api.post('/courier/diagnostics', {
        'kind': navCrash ? 'nav_crash' : 'crash',
        'message': '${last?['message'] ?? 'Arrêt brutal pendant la navigation Google, sans pile Java (plantage natif ou arrêt par le système).'}',
        'app_version': Push.appVersion,
        'device': device,
      });
    } catch (_) {}
  }
}
