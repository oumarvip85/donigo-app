import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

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

  static Future<void> stop() async {
    if (!supported || running == null) return;
    running = null;
    try {
      await _ch.invokeMethod('missionStop');
    } catch (_) {}
  }

  /// Vrai si l'APK contient une clé Google des cartes (navigation guidée Google intégrée).
  static Future<bool> navAvailable() async {
    if (!supported) return false;
    try {
      return await _ch.invokeMethod<bool>('navAvailable') ?? false;
    } catch (_) {
      return false;
    }
  }
}
