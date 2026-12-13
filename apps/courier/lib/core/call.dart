import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

/// Nouvelle demande d'expédition, application ouverte : sonnerie DoniGo et écran de réponse.
/// Application fermée ou en arrière-plan, c'est Android qui affiche la notification envoyée par le serveur
/// (même canal « donigo_appel », même son) : aucune notification locale en double, aucun plein écran forcé.
class OfferCall {
  static const _id = 7001;
  static const payload = 'offer';
  static final _fln = FlutterLocalNotificationsPlugin();
  static bool _ready = false;

  /// Écran d'appel ouvert (évite deux écrans pour la même sonnerie).
  static bool showing = false;

  /// Écran d'appel ouvert mais sans offre active (prise par un autre livreur, expirée) : une nouvelle demande doit sonner et s'y afficher.
  static bool idle = false;

  /// Une nouvelle demande peut sonner : aucun écran d'appel, ou écran resté ouvert sans offre active.
  static bool get canRing => !showing || idle;

  /// Offres déjà présentées (pas de nouvelle sonnerie pour elles).
  static final seen = <String>{};

  /// Offre à afficher en priorité (ouverte depuis sa notification).
  static String? focus;

  /// Écran de réponse ouvert : recharge (nouvelle offre touchée).
  static VoidCallback? reload;

  /// Toucher la notification ou ouverture plein écran : afficher l'écran d'appel.
  static VoidCallback? onOpen;

  static bool get supported => !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

  static const channel = AndroidNotificationChannel(
    // la sonnerie d'un canal Android est figée à sa création : nouveau canal pour la sonnerie DoniGo
    'donigo_appel',
    'Nouvelles demandes (sonnerie DoniGo)',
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

  /// Application ouverte : sonne (en boucle jusqu'à [stop] ou [seconds]) avec une notification discrète.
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
          category: AndroidNotificationCategory.event,
          autoCancel: true,
          visibility: NotificationVisibility.private,
          timeoutAfter: seconds.clamp(10, 600) * 1000,
          vibrationPattern: Int64List.fromList([0, 1000, 700, 1000, 700, 1000, 700, 1000]),
          // FLAG_INSISTENT (4) : application ouverte, la sonnerie se répète tant que l'écran de réponse est affiché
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

  /// Arrête la sonnerie.
  static Future<void> stop() async {
    if (!supported) return;
    try {
      await init();
      await _fln.cancel(id: _id);
    } catch (_) {}
  }

  /// Retire la notification système d'une offre (tag « offer_ID » posé par le serveur) une fois traitée.
  static Future<void> clearOffer(String id) async {
    if (!supported) return;
    try {
      await init();
      await _fln.cancel(id: 0, tag: 'offer_$id');
    } catch (_) {}
  }

  /// Retire du tiroir les notifications d'offres qui ne sont plus ouvertes (prises, refusées, expirées).
  static Future<void> pruneStale(Set<String> open) async {
    if (!supported) return;
    try {
      await init();
      final android = _fln.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
      for (final n in await android?.getActiveNotifications() ?? const <ActiveNotification>[]) {
        final tag = n.tag ?? '';
        if (tag.startsWith('offer_') && !open.contains(tag.substring(6))) await _fln.cancel(id: n.id ?? 0, tag: tag);
      }
    } catch (_) {}
  }

  /// Secondes restantes d'une offre d'après son expiration (données du push).
  static int secondsLeft(Object? expiresAt) {
    final exp = DateTime.tryParse('${expiresAt ?? ''}');
    if (exp == null) return 60;
    return exp.difference(DateTime.now()).inSeconds.clamp(5, 600);
  }
}
