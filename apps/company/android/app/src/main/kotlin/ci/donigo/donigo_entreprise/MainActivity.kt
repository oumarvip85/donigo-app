package ci.donigo.donigo_entreprise

import android.app.NotificationChannel
import android.app.NotificationManager
import android.os.Build
import android.os.Bundle
import io.flutter.embedding.android.FlutterActivity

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
}
