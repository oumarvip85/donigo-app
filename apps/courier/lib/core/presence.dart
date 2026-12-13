import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

/// Présence « en ligne » côté Android : service natif de premier plan qui transmet la position toutes les 30 s,
/// même application quittée ou livreur immobile (sinon le serveur n'envoie plus les demandes immédiates après 5 min).
class Presence {
  static const _ch = MethodChannel('donigo/presence');
  static bool get supported => !kIsWeb && defaultTargetPlatform == TargetPlatform.android;
  static String? _running;

  /// Démarre (ou relance avec une nouvelle session) le service ; sans effet si déjà actif pour ce jeton.
  static Future<void> start(String base, String token) async {
    if (!supported || _running == token) return;
    try {
      final ok = await _ch.invokeMethod<bool>('start', {'base': base, 'token': token});
      if (ok == true) _running = token;
    } catch (_) {}
  }

  static Future<void> stop() async {
    if (!supported) return;
    _running = null;
    try {
      await _ch.invokeMethod('stop');
    } catch (_) {}
  }

  /// L'économie de batterie du téléphone peut endormir l'application : vrai si Donigo en est exempté.
  static Future<bool> batteryFree() async {
    if (!supported) return true;
    try {
      return await _ch.invokeMethod<bool>('batteryFree') ?? true;
    } catch (_) {
      return true;
    }
  }

  static Future<void> askBattery() async {
    if (!supported) return;
    try {
      await _ch.invokeMethod('askBattery');
    } catch (_) {}
  }
}
