import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';

// Jeton FCM classique (getToken / onTokenRefresh) : cible acceptée par l'API HTTP v1 utilisée par le serveur.
// ignore_for_file: deprecated_member_use

import 'api.dart';
import 'call.dart';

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

  /// Ouverture d'une notification (application en arrière-plan ou fermée) : données {type, offer_id…} ou {id, type, link}.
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

  /// Version de l'application (numéro de build injecté par l'intégration continue).
  static const appVersion = String.fromEnvironment('APP_VERSION', defaultValue: 'dev');

  /// Dernière synchronisation réussie du téléphone avec le serveur, dernière erreur, autorisation connue.
  static DateTime? lastSync;
  static String? lastError;
  static bool? allowed;
  static Api? _api;
  static String? _path;

  /// Après connexion : autorisation (Android 13+, demandée une fois), jeton, enregistrement sur le serveur avec l'état
  /// des notifications. Même refusées, le jeton est enregistré : le diagnostic montre « notifications refusées ».
  static Future<bool> register(Api api, String path, {bool ask = true}) async {
    _api = api;
    _path = path;
    try {
      if (!await _init()) {
        lastError = 'Notifications push non disponibles sur cette version.';
        return false;
      }
      final perm = ask ? await FirebaseMessaging.instance.requestPermission() : await FirebaseMessaging.instance.getNotificationSettings();
      allowed = perm.authorizationStatus == AuthorizationStatus.authorized || perm.authorizationStatus == AuthorizationStatus.provisional;
      final t = await FirebaseMessaging.instance.getToken();
      if (t == null) {
        lastError = 'Jeton de notification indisponible (services Google Play ?).';
        return false;
      }
      _token = t;
      _phone = await OfferCall.phoneState();
      await api.post(path, _body(t));
      lastSync = DateTime.now();
      lastError = null;
      await _refresh?.cancel();
      _refresh = FirebaseMessaging.instance.onTokenRefresh.listen((n) {
        _token = n;
        api.post(path, _body(n)).then<void>((_) => lastSync = DateTime.now()).catchError((_) {});
      });
      return true;
    } on ApiError catch (e) {
      lastError = e.message;
    } catch (e) {
      lastError = 'Synchronisation impossible. Réessayez.';
      debugPrint('push: $e');
    }
    return false;
  }

  /// Retour au premier plan : resynchronise (sans redemander l'autorisation) si l'état a changé ou après 15 min.
  /// Un jeton refusé par Firebase (application réinstallée, jeton renouvelé) est retiré par le serveur : le téléphone se réinscrit vite.
  static Future<void> resync() async {
    final api = _api, path = _path;
    if (api == null || path == null || !configured) return;
    bool? now;
    try {
      final st = (await FirebaseMessaging.instance.getNotificationSettings()).authorizationStatus;
      now = st == AuthorizationStatus.authorized || st == AuthorizationStatus.provisional;
    } catch (_) {}
    final stale = lastSync == null || DateTime.now().difference(lastSync!) > const Duration(minutes: 15);
    if (stale || now != allowed) await register(api, path, ask: false);
  }

  /// État du téléphone (mode sonnerie, volume, canal) transmis pour le diagnostic des sonneries.
  static String? _phone;

  // « ring: native » : cette installation joue elle-même la sonnerie ; le serveur lui envoie des messages « données »
  static Map<String, Object?> _body(String t) => {
    'token': t,
    'platform': 'android',
    'app_version': appVersion,
    if (allowed != null) 'notifications_allowed': allowed,
    if (OfferCall.supported) 'ring': 'native',
    if (_phone != null) 'channel_state': _phone!.length > 160 ? _phone!.substring(0, 160) : _phone,
  };

  /// Avant déconnexion : le téléphone ne reçoit plus les notifications de ce compte.
  static Future<void> unregister(Api api, String path) async {
    final t = _token;
    await _refresh?.cancel();
    _refresh = null;
    _token = null;
    _api = null;
    lastSync = null;
    if (t == null) return;
    try {
      await api.delete('$path?token=${Uri.encodeQueryComponent(t)}');
    } catch (_) {}
  }
}
