import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

/// Présence « en ligne » côté Android : service natif de premier plan qui transmet la position toutes les 30 s,
/// même application quittée ou livreur immobile (sinon le serveur n'envoie plus les demandes immédiates après 5 min).
class Presence {
  static const _ch = MethodChannel('donigo/presence');
  static bool get supported => !kIsWeb && defaultTargetPlatform == TargetPlatform.android;
  static String? _running;
  static bool get running => _running != null;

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

  /// L'économie de batterie du téléphone peut endormir l'application : vrai si DoniGo en est exempté.
  static Future<bool> batteryFree() async {
    if (!supported) return true;
    try {
      return await _ch.invokeMethod<bool>('batteryFree') ?? true;
    } catch (_) {
      return true;
    }
  }

  /// Réglages d'économie de batterie (jamais de demande d'exemption forcée : le livreur décide).
  static Future<bool> openBatterySettings() => _open('batterySettings');

  /// Réglages des notifications de l'application.
  static Future<bool> openNotificationSettings() => _open('notificationSettings');

  /// Réglages du canal « Nouvelles demandes » (son, importance).
  static Future<bool> openChannelSettings([String id = 'donigo_demande']) => _open('channelSettings', {'id': id});

  static Future<bool> _open(String m, [Map<String, Object?>? args]) async {
    if (!supported) return false;
    try {
      return await _ch.invokeMethod<bool>(m, args) ?? false;
    } catch (_) {
      return false;
    }
  }

  /// État réel : notifications autorisées pour l'application, importance du canal des demandes (-1 : canal absent).
  static Future<({bool enabled, int channelImportance})> notificationState([String id = 'donigo_demande']) async {
    if (!supported) return (enabled: true, channelImportance: 4);
    try {
      final m = await _ch.invokeMapMethod<String, Object?>('notificationState', {'id': id});
      return (enabled: m?['enabled'] != false, channelImportance: (m?['channel_importance'] as int?) ?? -1);
    } catch (_) {
      return (enabled: true, channelImportance: -1);
    }
  }
}
