package ci.donigo.donigo_livreur

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.location.Location
import android.os.Build
import android.os.IBinder
import android.os.Looper
import android.os.PowerManager
import com.google.android.gms.location.LocationCallback
import com.google.android.gms.location.LocationRequest
import com.google.android.gms.location.LocationResult
import com.google.android.gms.location.LocationServices
import com.google.android.gms.location.Priority
import java.net.HttpURLConnection
import java.net.URL
import java.util.concurrent.Executors

/**
 * Livreur en ligne : service de premier plan natif, indépendant de l'interface Flutter.
 * Il continue quand l'application est quittée (balayée des récentes) et transmet la position toutes les 30 s,
 * même immobile : sans position récente (< 5 min), le serveur n'envoie pas les demandes immédiates.
 * S'arrête seul si le serveur répond que le livreur n'est plus en ligne ou que la session a expiré.
 */
class PresenceService : Service() {
    private val io = Executors.newSingleThreadExecutor()
    private var base: String? = null
    private var token: String? = null
    private var lastSent = 0L
    private var lock: PowerManager.WakeLock? = null
    private val fused by lazy { LocationServices.getFusedLocationProviderClient(this) }

    private val callback = object : LocationCallback() {
        override fun onLocationResult(r: LocationResult) {
            r.lastLocation?.let { send(it) }
        }
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == STOP) {
            stopAll()
            return START_NOT_STICKY
        }
        if (intent?.action == OFFLINE) {
            goOffline() // bouton « Passer hors ligne » de la notification
            return START_NOT_STICKY
        }
        intent?.getStringExtra("base")?.let { base = it }
        intent?.getStringExtra("token")?.let { token = it }
        if (base == null || token == null) {
            stopAll()
            return START_NOT_STICKY
        }
        try {
            startForegroundCompat() // refusé sans autorisation de localisation : arrêt propre, jamais de plantage
        } catch (e: Exception) {
            stopSelf()
            return START_NOT_STICKY
        }
        try {
            val req = LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, INTERVAL_MS)
                .setMinUpdateIntervalMillis(15_000)
                .setMinUpdateDistanceMeters(0f)
                .setMaxUpdateDelayMillis(INTERVAL_MS)
                .build()
            fused.removeLocationUpdates(callback)
            fused.requestLocationUpdates(req, callback, Looper.getMainLooper())
            fused.lastLocation.addOnSuccessListener { it?.let { l -> send(l) } }
        } catch (e: SecurityException) {
            stopAll()
            return START_NOT_STICKY
        }
        if (lock == null) {
            lock = (getSystemService(Context.POWER_SERVICE) as PowerManager)
                .newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "donigo:presence").apply { setReferenceCounted(false) }
        }
        return START_REDELIVER_INTENT // redémarré par le système avec la même session s'il est arrêté
    }

    private fun send(l: Location) {
        val now = System.currentTimeMillis()
        if (now - lastSent < 12_000) return
        lastSent = now
        val b = base ?: return
        val t = token ?: return
        io.execute {
            lock?.acquire(20_000)
            try {
                val c = URL("$b/api/v1/courier/position").openConnection() as HttpURLConnection
                c.requestMethod = "POST"
                c.connectTimeout = 15_000
                c.readTimeout = 15_000
                c.doOutput = true
                c.setRequestProperty("Content-Type", "application/json")
                c.setRequestProperty("Accept", "application/json")
                c.setRequestProperty("Authorization", "Bearer $t")
                val body = """{"lat":${l.latitude},"lng":${l.longitude},"accuracy_m":${l.accuracy.toInt()}}"""
                c.outputStream.use { it.write(body.toByteArray()) }
                val code = c.responseCode
                val text = (if (code < 400) c.inputStream else c.errorStream)?.bufferedReader()?.use { it.readText() } ?: ""
                c.disconnect()
                // hors ligne (et sans mission) ou session expirée : plus rien à transmettre
                if (code == 401 || code == 403 || text.contains("not_tracking")) {
                    android.os.Handler(Looper.getMainLooper()).post { stopAll() }
                }
            } catch (_: Exception) {
                // réseau indisponible : nouvel essai à la prochaine position
            } finally {
                if (lock?.isHeld == true) lock?.release()
            }
        }
    }

    /** Hors ligne depuis la notification : le serveur est prévenu, puis le service s'arrête (les alertes de zone restent actives). */
    private fun goOffline() {
        val b = base
        val t = token
        if (b == null || t == null) {
            stopAll()
            return
        }
        io.execute {
            try {
                val c = URL("$b/api/v1/courier/availability").openConnection() as HttpURLConnection
                c.requestMethod = "POST"
                c.connectTimeout = 15_000
                c.readTimeout = 15_000
                c.doOutput = true
                c.setRequestProperty("Content-Type", "application/json")
                c.setRequestProperty("Accept", "application/json")
                c.setRequestProperty("Authorization", "Bearer $t")
                c.outputStream.use { it.write("{\"available\":false}".toByteArray()) }
                c.responseCode
                c.disconnect()
            } catch (_: Exception) {
            }
            android.os.Handler(Looper.getMainLooper()).post { stopAll() }
        }
    }

    private fun startForegroundCompat() {
        val nm = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            nm.createNotificationChannel(NotificationChannel(CHANNEL, "Livreur en ligne", NotificationManager.IMPORTANCE_LOW))
        }
        val open = PendingIntent.getActivity(
            this, 0, packageManager.getLaunchIntentForPackage(packageName),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val n: Notification = (if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) Notification.Builder(this, CHANNEL) else @Suppress("DEPRECATION") Notification.Builder(this))
            .setSmallIcon(R.drawable.ic_stat_donigo)
            .setContentTitle("Donigo Livreur : vous êtes en ligne")
            .setContentText("Position partagée toutes les 30 s pour les demandes proches.")
            .setColor(0xFFD10AA4.toInt())
            .setOngoing(true)
            .setContentIntent(open)
            .addAction(
                @Suppress("DEPRECATION") Notification.Action.Builder(
                    0, "Passer hors ligne",
                    PendingIntent.getService(this, 1, Intent(this, PresenceService::class.java).setAction(OFFLINE), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
                ).build()
            )
            .build()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            startForeground(NOTIF_ID, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION)
        } else {
            startForeground(NOTIF_ID, n)
        }
    }

    private fun stopAll() {
        try {
            fused.removeLocationUpdates(callback)
        } catch (_: Exception) {
        }
        if (lock?.isHeld == true) lock?.release()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.N) stopForeground(STOP_FOREGROUND_REMOVE) else @Suppress("DEPRECATION") stopForeground(true)
        stopSelf()
    }

    override fun onDestroy() {
        try {
            fused.removeLocationUpdates(callback)
        } catch (_: Exception) {
        }
        io.shutdown()
        super.onDestroy()
    }

    companion object {
        const val STOP = "ci.donigo.livreur.STOP_PRESENCE"
        const val OFFLINE = "ci.donigo.livreur.GO_OFFLINE"
        private const val CHANNEL = "presence"
        private const val NOTIF_ID = 7101
        private const val INTERVAL_MS = 30_000L
    }
}
