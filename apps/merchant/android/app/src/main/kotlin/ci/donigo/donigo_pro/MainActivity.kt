package ci.donigo.donigo_pro

import android.app.Activity
import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.provider.ContactsContract
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private var pending: MethodChannel.Result? = null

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
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "donigo/contacts").setMethodCallHandler { call, result ->
            if (call.method != "pickPhone") return@setMethodCallHandler result.notImplemented()
            pending?.success(null)
            pending = result
            try {
                startActivityForResult(contactsOnly(), PICK)
            } catch (e: Exception) {
                pending = null
                result.error("no_picker", "Aucune application Contacts", null)
            }
        }
    }

    /** Sélection d'un numéro limitée aux applications de contacts (pas de gestionnaire de fichiers proposé). */
    private fun contactsOnly(): Intent {
        val pick = Intent(Intent.ACTION_PICK, ContactsContract.CommonDataKinds.Phone.CONTENT_URI)
        val handlers = packageManager.queryIntentActivities(pick, 0).map { it.activityInfo.packageName }.distinct()
        val contactsApps = packageManager.queryIntentActivities(
            Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_APP_CONTACTS), 0
        ).map { it.activityInfo.packageName }
        val target = handlers.firstOrNull { it in contactsApps }
            ?: handlers.firstOrNull { it.contains("contact", ignoreCase = true) }
            ?: handlers.firstOrNull { isSystem(it) }
        if (target != null) pick.setPackage(target)
        return pick
    }

    private fun isSystem(pkg: String): Boolean = try {
        (packageManager.getApplicationInfo(pkg, 0).flags and android.content.pm.ApplicationInfo.FLAG_SYSTEM) != 0
    } catch (e: PackageManager.NameNotFoundException) {
        false
    }

    @Deprecated("API Activity")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        if (requestCode != PICK) return super.onActivityResult(requestCode, resultCode, data)
        val r = pending ?: return
        pending = null
        val uri = data?.data
        if (resultCode != Activity.RESULT_OK || uri == null) return r.success(null)
        try {
            contentResolver.query(
                uri,
                arrayOf(ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME, ContactsContract.CommonDataKinds.Phone.NUMBER),
                null, null, null
            )?.use { c ->
                if (c.moveToFirst()) {
                    return r.success(mapOf("name" to (c.getString(0) ?: ""), "phone" to (c.getString(1) ?: "")))
                }
            }
            r.success(null)
        } catch (e: Exception) {
            r.error("read_failed", "Contact illisible", null)
        }
    }

    companion object {
        private const val PICK = 2016
    }
}
