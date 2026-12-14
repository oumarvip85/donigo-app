package ci.donigo.donigo_livreur

import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.Intent
import android.os.Build
import android.net.Uri
import android.os.Bundle
import android.os.PowerManager
import android.provider.Settings
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private var ring: MethodChannel? = null

    /** Demande touchée dans sa notification (sonnerie native) avant que l'interface soit prête. */
    private var pendingOffer: String? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        CrashLog.install(this)
        super.onCreate(savedInstanceState)
        takeOffer(intent)
        RingService.ensureChannels(this)
        // Canal des notifications push (identifiant « donigo » envoyé par le serveur).
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel("donigo", "Notifications DoniGo", NotificationManager.IMPORTANCE_HIGH)
            channel.description = "Missions, demandes, messages et suivi des livraisons"
            getSystemService(NotificationManager::class.java)?.createNotificationChannel(channel)
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        takeOffer(intent)
    }

    private fun takeOffer(i: Intent?) {
        if (i?.action != OPEN_OFFER) return
        val id = i.getStringExtra("offer_id") ?: return
        val ch = ring
        if (ch != null) ch.invokeMethod("open", id) else pendingOffer = id
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        // Sonnerie native des demandes (même chemin que le push) : lancer, couper, état du téléphone, demande touchée au lancement
        ring = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "donigo/ring").apply {
            setMethodCallHandler { call, result ->
                when (call.method) {
                    "ring" -> {
                        val data = HashMap<String, String>()
                        (call.arguments as? Map<*, *>)?.forEach { (k, v) -> if (k is String && v != null) data[k] = v.toString() }
                        data["src"] = "app"
                        result.success(RingService.ring(this@MainActivity, data))
                    }
                    "stop" -> {
                        RingService.stop(this@MainActivity)
                        result.success(null)
                    }
                    "cancel" -> {
                        val id = call.argument<String>("id")
                        if (id != null) {
                            val nm = getSystemService(NotificationManager::class.java)
                            nm?.cancel("offer_$id", 0)
                            nm?.cancel(RingService.notifId(id))
                        }
                        result.success(null)
                    }
                    "state" -> result.success(RingService.phoneState(this@MainActivity))
                    "pending" -> {
                        result.success(pendingOffer)
                        pendingOffer = null
                    }
                    else -> result.notImplemented()
                }
            }
        }
        // Présence en ligne (service natif, survit à la fermeture de l'application) et économie de batterie
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "donigo/presence").setMethodCallHandler { call, result ->
            when (call.method) {
                "start" -> {
                    val i = Intent(this, PresenceService::class.java)
                        .putExtra("base", call.argument<String>("base"))
                        .putExtra("token", call.argument<String>("token"))
                    try {
                        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) startForegroundService(i) else startService(i)
                        result.success(true)
                    } catch (e: Exception) {
                        result.success(false)
                    }
                }
                "stop" -> {
                    try {
                        startService(Intent(this, PresenceService::class.java).setAction(PresenceService.STOP))
                    } catch (_: Exception) {
                    }
                    result.success(null)
                }
                // télémétrie GPS de la mission en cours (service natif « suivi de livraison »)
                "missionStart" -> {
                    val i = Intent(this, MissionTrackingService::class.java)
                        .putExtra("base", call.argument<String>("base"))
                        .putExtra("token", call.argument<String>("token"))
                        .putExtra("mission", call.argument<String>("mission"))
                    try {
                        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) startForegroundService(i) else startService(i)
                        result.success(true)
                    } catch (e: Exception) {
                        result.success(false)
                    }
                }
                "missionStop" -> {
                    try {
                        startService(Intent(this, MissionTrackingService::class.java).setAction(MissionTrackingService.STOP))
                    } catch (_: Exception) {
                    }
                    result.success(null)
                }
                // clé Google des cartes présente dans l'APK : navigation guidée Google disponible
                "navAvailable" -> {
                    val key = try {
                        packageManager.getApplicationInfo(packageName, android.content.pm.PackageManager.GET_META_DATA).metaData?.getString("com.google.android.geo.API_KEY")
                    } catch (_: Exception) {
                        null
                    }
                    result.success(!key.isNullOrBlank())
                }
                "lastCrash" -> result.success(CrashLog.take(this@MainActivity)?.let { mapOf("message" to it, "device" to CrashLog.device) })
                "device" -> result.success(CrashLog.device)
                "missionHealth" -> {
                    val ok = MissionTrackingService.lastOkAt
                    result.success(mapOf("okAgoMs" to (if (ok == 0L) -1L else System.currentTimeMillis() - ok), "last" to MissionTrackingService.lastResult))
                }
                "batteryFree" -> {
                    val pm = getSystemService(POWER_SERVICE) as PowerManager
                    result.success(Build.VERSION.SDK_INT < Build.VERSION_CODES.M || pm.isIgnoringBatteryOptimizations(packageName))
                }
                // jamais de demande d'exemption forcée : seulement le chemin vers les réglages
                "batterySettings" -> result.success(open(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS)) || open(Intent(Settings.ACTION_SETTINGS)))
                "notificationSettings" -> {
                    val i = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                        Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
                    } else {
                        Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName"))
                    }
                    result.success(open(i) || open(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName"))))
                }
                "channelSettings" -> {
                    val ok = Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && open(
                        Intent(Settings.ACTION_CHANNEL_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
                            .putExtra(Settings.EXTRA_CHANNEL_ID, call.argument<String>("id") ?: "donigo_appel")
                    )
                    result.success(ok)
                }
                // état réel des notifications : autorisées pour l'application, importance du canal des demandes
                "notificationState" -> {
                    val nm = getSystemService(NotificationManager::class.java)
                    val enabled = nm?.areNotificationsEnabled() ?: true
                    var importance = -1
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                        importance = nm?.getNotificationChannel(call.argument<String>("id") ?: "donigo_appel")?.importance ?: -1
                    }
                    result.success(mapOf("enabled" to enabled, "channel_importance" to importance))
                }
                else -> result.notImplemented()
            }
        }
    }

    companion object {
        const val OPEN_OFFER = "ci.donigo.livreur.OPEN_OFFER"
    }

    private fun open(i: Intent): Boolean = try {
        startActivity(i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        true
    } catch (_: Exception) {
        false
    }
}
