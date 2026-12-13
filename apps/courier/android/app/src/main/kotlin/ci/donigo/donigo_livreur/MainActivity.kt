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
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Canal des notifications push (identifiant « donigo » envoyé par le serveur).
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel("donigo", "Notifications DoniGo", NotificationManager.IMPORTANCE_HIGH)
            channel.description = "Missions, demandes, messages et suivi des livraisons"
            getSystemService(NotificationManager::class.java)?.createNotificationChannel(channel)
        }
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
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

    private fun open(i: Intent): Boolean = try {
        startActivity(i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        true
    } catch (_: Exception) {
        false
    }
}
