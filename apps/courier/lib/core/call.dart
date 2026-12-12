import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

/// Nouvelle demande d'expédition présentée comme un appel entrant : sonnerie du téléphone en boucle, vibration,
/// affichage plein écran (même écran verrouillé) jusqu'à la réponse du livreur ou l'expiration de l'offre.
class OfferCall {
  static const _id = 7001;
  static const payload = 'offer';
  static final _fln = FlutterLocalNotificationsPlugin();
  static const _lock = MethodChannel('donigo/call');
  static bool _ready = false;

  /// Écran d'appel ouvert (évite deux écrans pour la même sonnerie).
  static bool showing = false;

  /// Offres déjà présentées (pas de nouvelle sonnerie pour elles).
  static final seen = <String>{};

  /// Toucher la notification ou ouverture plein écran : afficher l'écran d'appel.
  static VoidCallback? onOpen;

  static bool get supported => !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

  static const channel = AndroidNotificationChannel(
    // la sonnerie d'un canal Android est figée à sa création : nouveau canal pour la sonnerie Donigo
    'donigo_appel',
    'Nouvelles demandes (sonnerie Donigo)',
    description: 'Sonne comme un appel quand une demande d’expédition vous est proposée',
    importance: Importance.max,
    sound: RawResourceAndroidNotificationSound('donigo_sonnerie'),
    audioAttributesUsage: AudioAttributesUsage.notificationRingtone,
    enableVibration: true,
  );

  static Future<void> init() async {
    if (!supported || _ready) return;
    _ready = true;
    await _fln.initialize(
      settings: const InitializationSettings(android: AndroidInitializationSettings('ic_stat_donigo')),
      onDidReceiveNotificationResponse: (r) {
        if (r.payload == payload) onOpen?.call();
      },
    );
    final android = _fln.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
    await android?.createNotificationChannel(channel);
    try {
      await android?.deleteNotificationChannel(channelId: 'donigo_offres'); // ancien canal (sonnerie du téléphone)
    } catch (_) {}
  }

  /// Application lancée par la notification d'appel (écran verrouillé ou toucher).
  static Future<bool> launchedByCall() async {
    if (!supported) return false;
    await init();
    final d = await _fln.getNotificationAppLaunchDetails();
    return d?.didNotificationLaunchApp == true && d?.notificationResponse?.payload == payload;
  }

  /// Sonne (en boucle jusqu'à [stop] ou [seconds]) et affiche la notification d'appel.
  static Future<void> ring({String? title, String? body, int seconds = 60}) async {
    if (!supported) return;
    await init();
    await _fln.show(
      id: _id,
      title: title ?? 'Nouvelle demande de livraison',
      body: body ?? 'Touchez pour voir et répondre',
      payload: payload,
      notificationDetails: NotificationDetails(
        android: AndroidNotificationDetails(
          channel.id,
          channel.name,
          channelDescription: channel.description,
          importance: Importance.max,
          priority: Priority.max,
          category: AndroidNotificationCategory.call,
          fullScreenIntent: true,
          ongoing: true,
          autoCancel: true,
          visibility: NotificationVisibility.public,
          timeoutAfter: seconds.clamp(10, 600) * 1000,
          vibrationPattern: Int64List.fromList([0, 1000, 700, 1000, 700, 1000, 700, 1000]),
          // FLAG_INSISTENT (4) : la sonnerie se répète tant que la notification est affichée
          additionalFlags: Int32List.fromList([4]),
          color: const Color(0xFFD10AA4),
          icon: 'ic_stat_donigo',
          sound: const RawResourceAndroidNotificationSound('donigo_sonnerie'),
          audioAttributesUsage: AudioAttributesUsage.notificationRingtone,
          ticker: 'Nouvelle demande',
        ),
      ),
    );
  }

  /// Arrête la sonnerie et rend l'écran verrouillé à son état normal.
  static Future<void> stop() async {
    if (!supported) return;
    try {
      await init();
      await _fln.cancel(id: _id);
      await _lock.invokeMethod('release');
    } catch (_) {}
  }
}

/// Push reçu application fermée ou en arrière-plan (isolat séparé) : sonnerie d'appel pour une nouvelle demande.
@pragma('vm:entry-point')
Future<void> courierBackgroundMessage(RemoteMessage m) async {
  if (m.data['kind'] != 'call') return;
  await OfferCall.ring(title: m.data['title'], body: m.data['body'], seconds: int.tryParse('${m.data['ttl']}') ?? 60);
}
