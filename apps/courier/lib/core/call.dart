import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

/// Nouvelle demande d'expédition : sonnerie DoniGo et écran de réponse.
/// La sonnerie est jouée par le code natif Android (RingService) : à la réception du push, application ouverte, en arrière-plan
/// ou fermée, et ici quand l'application voit la demande la première (actualisation). Elle ne dépend plus du son du canal de
/// notification, que certains téléphones coupent. Une seule sonnerie par demande ; aucun plein écran forcé.
class OfferCall {
  static const _native = MethodChannel('donigo/ring');
  static bool _nativeReady = false;

  /// Demande touchée dans la notification de sonnerie native (application ouverte ou relancée par elle).
  static void Function(String offerId)? onOpenOffer;

  static void _listenNative() {
    if (_nativeReady || !supported) return;
    _nativeReady = true;
    _native.setMethodCallHandler((c) async {
      if (c.method == 'open' && c.arguments is String) onOpenOffer?.call(c.arguments as String);
    });
  }

  /// Demande touchée au lancement de l'application (notification de sonnerie native), une seule fois.
  static Future<String?> pendingOffer() async {
    if (!supported) return null;
    _listenNative();
    try {
      return await _native.invokeMethod<String>('pending');
    } catch (_) {
      return null;
    }
  }

  /// État du téléphone pour le diagnostic serveur (mode sonnerie, volume, autorisation, canal) ; null si indisponible.
  static Future<String?> phoneState() async {
    if (!supported) return null;
    try {
      return await _native.invokeMethod<String>('state');
    } catch (_) {
      return null;
    }
  }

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
    _listenNative();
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

  /// Fait sonner une demande (sonnerie native, une fois par demande, jusqu'à [stop] ou son expiration, 2 min au plus).
  /// Sans code natif (ancienne installation), repli : notification locale sur le canal sonore.
  static Future<void> ring({String? id, String? title, String? body, String? expiresAt, int seconds = 60}) async {
    if (!supported) return;
    _listenNative();
    try {
      // natif d'abord : la sonnerie ne dépend jamais de l'initialisation des notifications locales
      await _native.invokeMethod('ring', {
        'type': 'delivery_offer',
        'offer_id': ?id,
        'title': title ?? 'Nouvelle demande de livraison',
        'body': body ?? 'Touchez pour voir et répondre',
        'expires_at': expiresAt ?? DateTime.now().toUtc().add(Duration(seconds: seconds)).toIso8601String(),
      });
      return;
    } on MissingPluginException {
      // repli ci-dessous
    } catch (_) {}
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
      await _native.invokeMethod('stop');
    } catch (_) {}
    try {
      await init();
      await _fln.cancel(id: _id);
    } catch (_) {}
  }

  /// Retire la notification système d'une offre (tag « offer_ID » posé par le serveur) une fois traitée.
  static Future<void> clearOffer(String id) async {
    if (!supported) return;
    try {
      await _native.invokeMethod('cancel', {'id': id});
    } catch (_) {}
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
