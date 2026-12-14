package ci.donigo.donigo_livreur

import android.content.Context
import android.os.Build
import java.io.File

/** Dernier plantage Java/Kotlin enregistré localement (pile d'appels technique), envoyé au serveur au lancement suivant. */
object CrashLog {
    private const val FILE = "donigo_last_crash.txt"
    @Volatile private var installed = false

    fun install(ctx: Context) {
        if (installed) return
        installed = true
        val app = ctx.applicationContext
        val previous = Thread.getDefaultUncaughtExceptionHandler()
        Thread.setDefaultUncaughtExceptionHandler { t, e ->
            try {
                val trace = android.util.Log.getStackTraceString(e).take(7000)
                File(app.filesDir, FILE).writeText("thread=${t.name}\n$trace")
            } catch (_: Throwable) {}
            previous?.uncaughtException(t, e)
        }
    }

    /** Rapport en attente (puis effacé), ou null. */
    fun take(ctx: Context): String? {
        val f = File(ctx.filesDir, FILE)
        if (!f.exists()) return null
        val s = try { f.readText() } catch (_: Throwable) { null }
        f.delete()
        return s
    }

    val device: String get() = "${Build.MANUFACTURER} ${Build.MODEL} / Android ${Build.VERSION.RELEASE} (API ${Build.VERSION.SDK_INT})".take(120)
}
