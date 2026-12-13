package ci.donigo.donigo_livreur

import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.Intent
import android.os.Build
import android.net.Uri
import android.os.Bundle
import android.os.PowerManager
import android.provider.Settings
import android.view.WindowManager
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Canal des notifications push (identifiant « donigo » envoyé par le serveur).
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel("donigo", "Notifications Donigo", NotificationManager.IMPORTANCE_HIGH)
            channel.description = "Missions, demandes, messages et suivi des livraisons"
            getSystemService(NotificationManager::class.java)?.createNotificationChannel(channel)
        }
        showOverLockIfCall(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        showOverLockIfCall(intent)
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "donigo/call").setMethodCallHandler { call, result ->
            if (call.method == "release") {
                setLock(false)
                result.success(null)
            } else {
                result.notImplemented()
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
                "batteryFree" -> {
                    val pm = getSystemService(POWER_SERVICE) as PowerManager
                    result.success(Build.VERSION.SDK_INT < Build.VERSION_CODES.M || pm.isIgnoringBatteryOptimizations(packageName))
                }
                "askBattery" -> {
                    try {
                        startActivity(Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName")))
                        result.success(true)
                    } catch (_: Exception) {
                        try {
                            startActivity(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS))
                            result.success(true)
                        } catch (_: Exception) {
                            result.success(false)
                        }
                    }
                }
                else -> result.notImplemented()
            }
        }
    }

    /** Ouverte par la notification « appel » d'une nouvelle demande : affichée par-dessus l'écran verrouillé, écran allumé. */
    private fun showOverLockIfCall(i: Intent?) {
        if (i?.getStringExtra("payload") == "offer") setLock(true)
    }

    private fun setLock(on: Boolean) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            setShowWhenLocked(on)
            setTurnScreenOn(on)
        } else {
            @Suppress("DEPRECATION")
            val f = WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON
            if (on) window.addFlags(f) else window.clearFlags(f)
        }
    }
}
