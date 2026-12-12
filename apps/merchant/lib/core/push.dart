import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';

// Jeton FCM classique (getToken / onTokenRefresh) : cible acceptée par l'API HTTP v1 utilisée par le serveur.
// ignore_for_file: deprecated_member_use

import 'api.dart';

/// Notifications push (Firebase Cloud Messaging). Identifiants publics de l'application Firebase injectés à la compilation
/// par l'intégration continue (--dart-define, depuis le secret GOOGLE_SERVICES_JSON) : sans eux, le push reste inactif.
class Push {
  static const _apiKey = String.fromEnvironment('FB_API_KEY');
  static const _appId = String.fromEnvironment('FB_APP_ID');
  static const _sender = String.fromEnvironment('FB_SENDER_ID');
  static const _project = String.fromEnvironment('FB_PROJECT_ID');

  static bool get configured => !kIsWeb && defaultTargetPlatform == TargetPlatform.android && _apiKey.isNotEmpty && _appId.isNotEmpty;

  static String? _token;
  static bool _started = false;
  static StreamSubscription<String>? _refresh;

  /// Ouverture d'une notification (application en arrière-plan ou fermée) : données {id, type, link}.
  static void Function(Map<String, dynamic> data)? onOpen;

  /// Notification reçue application ouverte (le système ne l'affiche pas) : titre, texte, données.
  static void Function(String? title, String? body, Map<String, dynamic> data)? onForeground;

  static Future<bool> _init() async {
    if (!configured) return false;
    if (Firebase.apps.isEmpty) {
      try {
        // configuration native (ressources générées par la CI) : Firebase démarre aussi application fermée
        await Firebase.initializeApp();
      } catch (_) {
        await Firebase.initializeApp(
          options: const FirebaseOptions(apiKey: _apiKey, appId: _appId, messagingSenderId: _sender, projectId: _project),
        );
      }
    }
    if (!_started) {
      _started = true;
      FirebaseMessaging.onMessage.listen((m) => onForeground?.call(m.notification?.title, m.notification?.body, m.data));
      FirebaseMessaging.onMessageOpenedApp.listen((m) => onOpen?.call(m.data));
      final first = await FirebaseMessaging.instance.getInitialMessage();
      if (first != null) Timer(const Duration(milliseconds: 600), () => onOpen?.call(first.data));
    }
    return true;
  }

  /// Après connexion : autorisation (Android 13+), jeton, enregistrement sur le serveur. Silencieux en cas d'échec.
  static Future<void> register(Api api, String path) async {
    try {
      if (!await _init()) return;
      final perm = await FirebaseMessaging.instance.requestPermission();
      if (perm.authorizationStatus == AuthorizationStatus.denied) return;
      final t = await FirebaseMessaging.instance.getToken();
      if (t == null) return;
      _token = t;
      await api.post(path, {'token': t, 'platform': 'android'});
      await _refresh?.cancel();
      _refresh = FirebaseMessaging.instance.onTokenRefresh.listen((n) {
        _token = n;
        api.post(path, {'token': n, 'platform': 'android'}).catchError((_) => null);
      });
    } catch (e) {
      debugPrint('push: $e');
    }
  }

  /// Avant déconnexion : le téléphone ne reçoit plus les notifications de ce compte.
  static Future<void> unregister(Api api, String path) async {
    final t = _token;
    await _refresh?.cancel();
    _refresh = null;
    _token = null;
    if (t == null) return;
    try {
      await api.delete('$path?token=${Uri.encodeQueryComponent(t)}');
    } catch (_) {}
  }
}
