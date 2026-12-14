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
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.PowerManager
import android.os.SystemClock
import com.google.android.gms.location.LocationCallback
import com.google.android.gms.location.LocationRequest
import com.google.android.gms.location.LocationResult
import com.google.android.gms.location.LocationServices
import com.google.android.gms.location.Priority
import java.net.HttpURLConnection
import java.net.URL
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone
import java.util.UUID
import java.util.concurrent.Executors
import java.util.concurrent.atomic.AtomicBoolean

/**
 * Télémétrie GPS d'une mission en cours (cahier navigation §7) : service de premier plan natif « location »,
 * indépendant de l'interface Flutter (écran éteint, autre application, interface détruite).
 * - Fused Location haute précision toutes les ~2 s ; envoi toutes les 3 s en mouvement, 15 s à l'arrêt (le serveur ajuste).
 * - Un seul envoi à la fois : seul le dernier fix est conservé, jamais de rafale de positions anciennes au retour du réseau.
 * - seq croissant par flux ; un nouveau flux (UUID) à chaque démarrage du service.
 * - S'arrête seul à la fin de la mission (409/403/404) ou si la session a expiré (401).
 * Remplace le service de présence pendant la mission (un seul circuit GPS).
 */
class MissionTrackingService : Service() {
    private val io = Executors.newSingleThreadExecutor()
    private val main = Handler(Looper.getMainLooper())
    private var base: String? = null
    private var token: String? = null
    private var mission: String? = null
    private var stream = ""
    private var seq = 0L
    private var nextIntervalMs = 3_000L
    private var lastSentAt = 0L
    private var lastSentLoc: Location? = null
    private val busy = AtomicBoolean(false)
    @Volatile private var pending: Location? = null
    private var lock: PowerManager.WakeLock? = null
    private val fused by lazy { LocationServices.getFusedLocationProviderClient(this) }

    private val callback = object : LocationCallback() {
        override fun onLocationResult(r: LocationResult) {
            r.lastLocation?.let { offer(it) }
        }
    }

    // battement : un fix est renvoyé à l'arrêt même si Android ne livre plus de nouvelles positions
    private val heartbeat = object : Runnable {
        override fun run() {
            lastSentLoc?.let { if (SystemClock.elapsedRealtime() - lastSentAt >= 15_000) refreshLast() }
            main.postDelayed(this, 5_000)
        }
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        CrashLog.install(this)
        if (intent?.action == STOP) {
            stopAll()
            return START_NOT_STICKY
        }
        val newMission = intent?.getStringExtra("mission")
        intent?.getStringExtra("base")?.let { base = it }
        intent?.getStringExtra("token")?.let { token = it }
        if (newMission != null && newMission != mission) {
            mission = newMission
            stream = "a" + UUID.randomUUID().toString().replace("-", "").take(24)
            seq = 0
            lastSentLoc = null
            lastSentAt = 0
        }
        if (base == null || token == null || mission == null) {
            stopAll()
            return START_NOT_STICKY
        }
        try {
            startForegroundCompat()
        } catch (e: Exception) {
            lastResult = "démarrage refusé : " + e.javaClass.simpleName
            stopSelf() // localisation refusée : état affiché par l'application, aucun fix fabriqué
            return START_NOT_STICKY
        }
        // pendant la mission, ce service remplace la présence (pas de double circuit GPS)
        try {
            startService(Intent(this, PresenceService::class.java).setAction(PresenceService.STOP))
        } catch (_: Exception) {
        }
        try {
            val req = LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, 2_000)
                .setMinUpdateIntervalMillis(1_000)
                .setMinUpdateDistanceMeters(0f)
                .setMaxUpdateDelayMillis(4_000)
                .setWaitForAccurateLocation(false)
                .build()
            fused.removeLocationUpdates(callback)
            fused.requestLocationUpdates(req, callback, Looper.getMainLooper())
            fused.lastLocation.addOnSuccessListener { it?.let { l -> offer(l) } }
        } catch (e: SecurityException) {
            stopAll()
            return START_NOT_STICKY
        }
        if (lock == null) {
            lock = (getSystemService(Context.POWER_SERVICE) as PowerManager)
                .newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "donigo:mission").apply { setReferenceCounted(false) }
        }
        main.removeCallbacks(heartbeat)
        main.postDelayed(heartbeat, 5_000)
        return START_REDELIVER_INTENT
    }

    private fun refreshLast() {
        try {
            fused.lastLocation.addOnSuccessListener { it?.let { l -> offer(l, force = true) } }
        } catch (_: SecurityException) {
        }
    }

    /** Fix reçu : envoyé si l'intervalle est écoulé ou après un déplacement significatif. */
    private fun offer(l: Location, force: Boolean = false) {
        // fix trop ancien (Android peut livrer un cache) : jamais présenté comme position actuelle
        if (System.currentTimeMillis() - l.time > 120_000) return
        val now = SystemClock.elapsedRealtime()
        val moved = lastSentLoc?.distanceTo(l) ?: Float.MAX_VALUE
        val due = now - lastSentAt >= nextIntervalMs || (moved >= 15f && now - lastSentAt >= 2_000) || force
        if (!due) return
        pending = l
        flush()
    }

    private fun flush() {
        val b = base ?: return
        val t = token ?: return
        val m = mission ?: return
        if (!busy.compareAndSet(false, true)) return // un envoi en cours : le dernier fix attend
        val l = pending ?: run { busy.set(false); return }
        pending = null
        lastSentAt = SystemClock.elapsedRealtime()
        lastSentLoc = l
        val s = ++seq
        io.execute {
            lock?.acquire(20_000)
            var stop = false
            try {
                val c = URL("$b/api/v1/courier/missions/$m/tracking").openConnection() as HttpURLConnection
                c.requestMethod = "POST"
                c.connectTimeout = 10_000
                c.readTimeout = 15_000
                c.doOutput = true
                c.setRequestProperty("Content-Type", "application/json")
                c.setRequestProperty("Accept", "application/json")
                c.setRequestProperty("Authorization", "Bearer $t")
                val f = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss.SSS'Z'", Locale.US).apply { timeZone = TimeZone.getTimeZone("UTC") }
                val speed = if (l.hasSpeed()) l.speed.toString() else "null"
                val bearing = if (l.hasBearing() && l.hasSpeed() && l.speed >= 1.5f) l.bearing.toString() else "null"
                val body = """{"stream":"$stream","seq":$s,"captured_at":"${f.format(Date(l.time))}","lat":${l.latitude},"lng":${l.longitude},"accuracy_m":${if (l.hasAccuracy()) l.accuracy else "null"},"speed_mps":$speed,"bearing_deg":$bearing}"""
                c.outputStream.use { it.write(body.toByteArray()) }
                val code = c.responseCode
                val text = (if (code < 400) c.inputStream else c.errorStream)?.bufferedReader()?.use { it.readText() } ?: ""
                c.disconnect()
                if (code in 200..299 && text.contains("\"accepted\":true")) lastOkAt = System.currentTimeMillis()
                lastResult = "http $code " + (Regex("\"reason\":\"([a-z_]+)\"").find(text)?.groupValues?.get(1) ?: "")
                Regex("\"next_interval_s\":(\\d+)").find(text)?.groupValues?.get(1)?.toLongOrNull()?.let { nextIntervalMs = (it * 1000).coerceIn(2_000, 30_000) }
                // mission terminée, attribution retirée ou session expirée : arrêt du partage
                stop = code == 401 || code == 403 || code == 404 || code == 409
            } catch (e: Exception) {
                lastResult = "réseau : " + e.javaClass.simpleName
                // réseau indisponible : le prochain fix frais partira au retour du réseau
            } finally {
                if (lock?.isHeld == true) lock?.release()
                busy.set(false)
                main.post { if (stop) stopAll() else if (pending != null) flush() }
            }
        }
    }

    private fun startForegroundCompat() {
        val nm = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            nm.createNotificationChannel(NotificationChannel(CHANNEL, "Suivi de livraison", NotificationManager.IMPORTANCE_LOW))
        }
        val open = PendingIntent.getActivity(
            this, 2, packageManager.getLaunchIntentForPackage(packageName),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val n: Notification = (if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) Notification.Builder(this, CHANNEL) else @Suppress("DEPRECATION") Notification.Builder(this))
            .setSmallIcon(R.drawable.ic_stat_donigo)
            .setContentTitle("DoniGo : suivi de votre livraison en cours")
            .setContentText("Votre position est partagée avec l'expéditeur jusqu'à la remise du colis.")
            .setColor(0xFF4A1640.toInt())
            .setOngoing(true)
            .setContentIntent(open)
            .build()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            startForeground(NOTIF_ID, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION)
        } else {
            startForeground(NOTIF_ID, n)
        }
    }

    private fun stopAll() {
        main.removeCallbacks(heartbeat)
        try {
            fused.removeLocationUpdates(callback)
        } catch (_: Exception) {
        }
        mission = null
        if (lock?.isHeld == true) lock?.release()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.N) stopForeground(STOP_FOREGROUND_REMOVE) else @Suppress("DEPRECATION") stopForeground(true)
        stopSelf()
    }

    override fun onDestroy() {
        main.removeCallbacks(heartbeat)
        try {
            fused.removeLocationUpdates(callback)
        } catch (_: Exception) {
        }
        io.shutdown()
        super.onDestroy()
    }

    companion object {
        /** Dernier envoi accepté par le serveur (horloge système, ms) : l'application prend le relais s'il est trop ancien. */
        @Volatile
        var lastOkAt = 0L

        /** Dernier résultat d'envoi (code HTTP ou erreur), pour le diagnostic. */
        @Volatile
        var lastResult = "aucun envoi"
        const val STOP = "ci.donigo.livreur.STOP_MISSION_TRACKING"
        private const val CHANNEL = "delivery_tracking"
        private const val NOTIF_ID = 7102
    }
}
