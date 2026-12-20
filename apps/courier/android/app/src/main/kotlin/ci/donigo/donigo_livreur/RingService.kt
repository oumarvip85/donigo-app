package ci.donigo.donigo_livreur

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.media.AudioAttributes
import android.media.AudioManager
import android.media.MediaPlayer
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.PowerManager
import android.os.VibrationEffect
import android.os.Vibrator
import android.os.VibratorManager
import java.net.HttpURLConnection
import java.net.URL
import java.time.OffsetDateTime
import java.util.concurrent.Executors

/**
 * Sonnerie DoniGo d'une nouvelle demande, jouée par l'application elle-même (lecteur audio sur le volume de la sonnerie),
 * application ouverte, en arrière-plan ou fermée : elle ne dépend plus du son du canal de notification, que certains
 * téléphones coupent ou brident. Respecte le mode du téléphone (silencieux : rien ; vibreur : vibration seule).
 * Service de premier plan court (démarrage autorisé à la réception d'un push prioritaire), une seule demande sonne à la fois.
 * Chaque réception est accusée au serveur (reçu / sonné / raison du silence) avec une clé propre à l'envoi.
 */
class RingService : Service() {
    private var player: MediaPlayer? = null
    private var vibrating = false
    private var current: String? = null
    private var currentNotif: Notification? = null
    private val handler = Handler(Looper.getMainLooper())
    private val end = Runnable { finish(true) }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == MUTE) {
            current?.let { synchronized(Companion) { muted.add(it) } } // plus de nouvelle sonnerie pour cette demande
            finish(true) // « Couper la sonnerie » : la demande reste dans le tiroir
            return START_NOT_STICKY
        }
        if (intent == null || intent.action != RING) {
            finish(false)
            return START_NOT_STICKY
        }
        val data = HashMap<String, String>()
        val extras = intent.extras
        extras?.keySet()?.forEach { k -> extras.getString(k)?.let { data[k] = it } }
        val id = key(data)
        // demande précédente encore en sonnerie : elle reste dans le tiroir, la nouvelle prend la sonnerie
        if (current != null && current != id) detach()
        stopSound()
        current = id
        ringingOffer = id
        val n = notification(this, data, ringing = true)
        currentNotif = n
        try {
            if (Build.VERSION.SDK_INT >= 34) {
                startForeground(notifId(id), n, ServiceInfo.FOREGROUND_SERVICE_TYPE_SHORT_SERVICE)
            } else {
                startForeground(notifId(id), n)
            }
        } catch (e: Exception) {
            fallback(this, data, "fgs_refused:" + e.javaClass.simpleName)
            stopSelf()
            return START_NOT_STICKY
        }
        val state = play()
        ack(this, data, state + " " + phoneState(this) + " src=" + (data["src"] ?: "push"))
        handler.removeCallbacks(end)
        handler.postDelayed(end, ringMillis(data))
        return START_NOT_STICKY
    }

    /** Joue la sonnerie selon le mode du téléphone ; renvoie l'issue (« rang », « vibrate_only », « silent_mode », « muted_volume », « error:… »). */
    private fun play(): String {
        val am = getSystemService(AUDIO_SERVICE) as AudioManager
        val mode = am.ringerMode
        if (mode == AudioManager.RINGER_MODE_SILENT) return "silent_mode"
        vibrate()
        if (mode == AudioManager.RINGER_MODE_VIBRATE) return "vibrate_only"
        if (am.getStreamVolume(AudioManager.STREAM_RING) == 0) return "muted_volume"
        return try {
            val afd = resources.openRawResourceFd(R.raw.donigo_sonnerie)
            player = MediaPlayer().apply {
                setAudioAttributes(
                    AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_NOTIFICATION_RINGTONE)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION).build()
                )
                setDataSource(afd.fileDescriptor, afd.startOffset, afd.length)
                afd.close()
                isLooping = true
                setWakeMode(this@RingService, PowerManager.PARTIAL_WAKE_LOCK)
                prepare()
                start()
            }
            "rang"
        } catch (e: Exception) {
            "error:" + e.javaClass.simpleName
        }
    }

    private fun vibrator(): Vibrator? = if (Build.VERSION.SDK_INT >= 31) {
        (getSystemService(VIBRATOR_MANAGER_SERVICE) as? VibratorManager)?.defaultVibrator
    } else {
        @Suppress("DEPRECATION") getSystemService(VIBRATOR_SERVICE) as? Vibrator
    }

    private fun vibrate() {
        try {
            val v = vibrator() ?: return
            val pattern = longArrayOf(0, 1000, 700)
            if (Build.VERSION.SDK_INT >= 26) v.vibrate(VibrationEffect.createWaveform(pattern, 0)) else @Suppress("DEPRECATION") v.vibrate(pattern, 0)
            vibrating = true
        } catch (_: Exception) {
        }
    }

    private fun stopSound() {
        try {
            player?.stop()
        } catch (_: Exception) {
        }
        try {
            player?.release()
        } catch (_: Exception) {
        }
        player = null
        if (vibrating) {
            try {
                vibrator()?.cancel()
            } catch (_: Exception) {
            }
            vibrating = false
        }
    }

    /** La sonnerie s'arrête, la demande reste visible (sans son) dans le tiroir jusqu'à son expiration. */
    private fun detach() {
        val id = current ?: return
        stopSound()
        val nm = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= 24) stopForeground(STOP_FOREGROUND_REMOVE) else @Suppress("DEPRECATION") stopForeground(true)
        last[id]?.let { data -> if (!id.startsWith("test_")) nm?.notify("offer_$id", 0, notification(this, data, ringing = false)) }
        current = null
    }

    private fun finish(keepInTray: Boolean) {
        handler.removeCallbacks(end)
        if (keepInTray) detach() else {
            stopSound()
            if (Build.VERSION.SDK_INT >= 24) stopForeground(STOP_FOREGROUND_REMOVE) else @Suppress("DEPRECATION") stopForeground(true)
            current = null
        }
        stopSelf()
    }

    override fun onTimeout(startId: Int) {
        finish(true) // limite du service court (Android 14+) : jamais atteinte, la sonnerie dure au plus 120 s
    }

    override fun onTimeout(startId: Int, fgsType: Int) {
        finish(true)
    }

    override fun onDestroy() {
        handler.removeCallbacks(end)
        stopSound()
        super.onDestroy()
    }

    companion object {
        const val RING = "ci.donigo.livreur.RING"
        const val MUTE = "ci.donigo.livreur.MUTE_RING"
        const val CHANNEL = "donigo_demande"
        private const val FALLBACK_CHANNEL = "donigo_appel"
        private val io = Executors.newSingleThreadExecutor()

        /** Sonneries déjà jouées : une par demande et par relance (ring_seq), même reçue par push et par l'actualisation. */
        private val done = LinkedHashMap<String, Long>()

        /** Demandes dont le livreur a coupé la sonnerie ou quitté l'écran : les relances (élargissement du cercle) ne sonnent plus. */
        private val muted = HashSet<String>()

        @Volatile
        private var ringingOffer: String? = null

        /** Dernières données de chaque demande (notification sans son après la sonnerie). */
        private val last = HashMap<String, Map<String, String>>()

        private fun key(d: Map<String, String>): String = d["offer_id"]?.takeIf { it.isNotEmpty() } ?: ("test_" + (d["attempt"] ?: System.currentTimeMillis().toString()))

        fun notifId(id: String): Int = 7200 + (id.hashCode() and 0x3FF)

        /** Lance la sonnerie d'une demande (une seule fois par demande). Renvoie false si déjà sonnée ou expirée. */
        @Synchronized
        fun ring(ctx: Context, data: Map<String, String>): Boolean {
            val id = key(data)
            val seq = data["ring_seq"]?.takeIf { it.isNotEmpty() && it != "0" }
            val once = if (seq != null) "$id#$seq" else id
            val now = System.currentTimeMillis()
            done.entries.removeIf { now - it.value > 15 * 60 * 1000 }
            if (done.containsKey(once)) return false
            // relance pendant l'élargissement : seulement si le livreur n'a pas déjà vu ou coupé la demande
            if (seq != null && muted.contains(id)) return false
            if (expiresAt(data)?.let { it <= now + 1000 } == true) {
                ack(ctx, data, "expired_on_arrival " + phoneState(ctx))
                return false
            }
            done[once] = now
            done.putIfAbsent(id, now)
            last[id] = data
            ensureChannels(ctx)
            val i = Intent(ctx, RingService::class.java).setAction(RING)
            data.forEach { (k, v) -> i.putExtra(k, v) }
            try {
                if (Build.VERSION.SDK_INT >= 26) ctx.startForegroundService(i) else ctx.startService(i)
            } catch (e: Exception) {
                // démarrage refusé par le système : notification sur le canal sonore (son du canal)
                fallback(ctx, data, "start_refused:" + e.javaClass.simpleName)
            }
            return true
        }

        /** Coupe la sonnerie en cours (demande vue, acceptée, refusée ou expirée). */
        fun stop(ctx: Context) {
            ringingOffer?.let { synchronized(this) { muted.add(it) } } // écran quitté, offre acceptée, refusée ou expirée
            ringingOffer = null
            try {
                ctx.stopService(Intent(ctx, RingService::class.java))
            } catch (_: Exception) {
            }
        }

        fun ensureChannels(ctx: Context) {
            if (Build.VERSION.SDK_INT < 26) return
            val nm = ctx.getSystemService(NotificationManager::class.java) ?: return
            if (nm.getNotificationChannel(CHANNEL) == null) {
                // son joué par l'application (pas par le canal) : le canal sert à l'affichage en haut de l'écran
                val c = NotificationChannel(CHANNEL, "Nouvelles demandes", NotificationManager.IMPORTANCE_HIGH)
                c.description = "Affichage des demandes d’expédition proposées (la sonnerie DoniGo est jouée par l’application)"
                c.setSound(null, null)
                c.enableVibration(false)
                c.lockscreenVisibility = Notification.VISIBILITY_PRIVATE
                nm.createNotificationChannel(c)
            }
        }

        private fun expiresAt(d: Map<String, String>): Long? = try {
            d["expires_at"]?.let { OffsetDateTime.parse(it).toInstant().toEpochMilli() }
        } catch (_: Exception) {
            null
        }

        /** Sonne jusqu'à l'expiration de la demande, au plus 120 s (test : 8 s). */
        fun ringMillis(d: Map<String, String>): Long {
            if (d["type"] == "push_test") return 8000
            val left = (expiresAt(d) ?: (System.currentTimeMillis() + 120000)) - System.currentTimeMillis()
            return left.coerceIn(5000, 120000)
        }

        fun notification(ctx: Context, d: Map<String, String>, ringing: Boolean): Notification {
            val id = key(d)
            val open = Intent(ctx, MainActivity::class.java).setAction(MainActivity.OPEN_OFFER)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            d["offer_id"]?.let { open.putExtra("offer_id", it) }
            val pi = PendingIntent.getActivity(ctx, notifId(id), open, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
            val b = (if (Build.VERSION.SDK_INT >= 26) Notification.Builder(ctx, CHANNEL) else @Suppress("DEPRECATION") Notification.Builder(ctx))
                .setSmallIcon(R.drawable.ic_stat_donigo)
                .setColor(0xFF4A1640.toInt())
                .setContentTitle(d["title"] ?: "Nouvelle demande de livraison")
                .setContentText(d["body"] ?: "Touchez pour voir et répondre")
                .setCategory(Notification.CATEGORY_EVENT)
                .setVisibility(Notification.VISIBILITY_PRIVATE)
                .setContentIntent(pi)
                .setAutoCancel(true)
                .setOnlyAlertOnce(!ringing)
            if (Build.VERSION.SDK_INT < 26) @Suppress("DEPRECATION") b.setPriority(if (ringing) Notification.PRIORITY_MAX else Notification.PRIORITY_DEFAULT)
            expiresAt(d)?.let { at -> if (Build.VERSION.SDK_INT >= 26) b.setTimeoutAfter((at - System.currentTimeMillis()).coerceAtLeast(5000)) }
            if (ringing) {
                b.setOngoing(true)
                b.addAction(
                    @Suppress("DEPRECATION") Notification.Action.Builder(0, "Couper la sonnerie",
                        PendingIntent.getService(ctx, 1, Intent(ctx, RingService::class.java).setAction(MUTE), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)).build()
                )
            }
            return b.build()
        }

        /** Démarrage du service impossible : notification sur le canal sonore historique (son du canal). */
        fun fallback(ctx: Context, d: Map<String, String>, why: String) {
            try {
                val nm = ctx.getSystemService(NotificationManager::class.java)
                var n = notification(ctx, d, ringing = false)
                if (Build.VERSION.SDK_INT >= 26 && nm?.getNotificationChannel(FALLBACK_CHANNEL) != null) {
                    n = Notification.Builder.recoverBuilder(ctx, n).setChannelId(FALLBACK_CHANNEL).setOnlyAlertOnce(false).build()
                }
                nm?.notify("offer_" + key(d), 0, n)
            } catch (_: Exception) {
            }
            ack(ctx, d, "fallback_channel " + why + " " + phoneState(ctx))
        }

        /** État du téléphone pour le diagnostic : mode sonnerie, volume, autorisation des notifications, importance du canal, Ne pas déranger. */
        fun phoneState(ctx: Context): String {
            return try {
                val am = ctx.getSystemService(Context.AUDIO_SERVICE) as AudioManager
                val nm = ctx.getSystemService(NotificationManager::class.java)
                val ringer = when (am.ringerMode) {
                    AudioManager.RINGER_MODE_SILENT -> "silent"
                    AudioManager.RINGER_MODE_VIBRATE -> "vibrate"
                    else -> "normal"
                }
                val vol = am.getStreamVolume(AudioManager.STREAM_RING).toString() + "/" + am.getStreamMaxVolume(AudioManager.STREAM_RING)
                val perm = if (nm?.areNotificationsEnabled() != false) 1 else 0
                val ch = if (Build.VERSION.SDK_INT >= 26) nm?.getNotificationChannel(CHANNEL)?.importance ?: -1 else 4
                val dnd = if (Build.VERSION.SDK_INT >= 23) nm?.currentInterruptionFilter ?: 0 else 1
                val pm = ctx.getSystemService(Context.POWER_SERVICE) as PowerManager
                val battery = if (Build.VERSION.SDK_INT >= 23 && pm.isIgnoringBatteryOptimizations(ctx.packageName)) "free" else "opt"
                "ringer=$ringer vol=$vol perm=$perm ch=$ch dnd=$dnd bat=$battery sdk=${Build.VERSION.SDK_INT} ${Build.MANUFACTURER.take(12)}"
            } catch (_: Exception) {
                "state_unavailable"
            }
        }

        /** Accusé au serveur (clé signée de l'envoi) ; sans clé (sonnerie lancée par l'application), rien n'est envoyé. */
        fun ack(ctx: Context, d: Map<String, String>, state: String) {
            val url = d["ack_url"] ?: return
            val attempt = d["attempt"] ?: return
            val key = d["ack"] ?: return
            if (!url.startsWith("https://")) return
            io.execute {
                try {
                    val c = URL(url).openConnection() as HttpURLConnection
                    c.requestMethod = "POST"
                    c.connectTimeout = 8000
                    c.readTimeout = 8000
                    c.doOutput = true
                    c.setRequestProperty("Content-Type", "application/json")
                    c.setRequestProperty("Accept", "application/json")
                    val body = "{\"attempt\":" + attempt.toLongOrNull() + ",\"ack\":\"" + key.filter { it.isLetterOrDigit() } + "\",\"state\":\"" +
                        state.take(200).replace("\\", "").replace("\"", "") + "\"}"
                    c.outputStream.use { it.write(body.toByteArray()) }
                    c.responseCode
                    c.disconnect()
                } catch (_: Exception) {
                }
            }
        }
    }
}
