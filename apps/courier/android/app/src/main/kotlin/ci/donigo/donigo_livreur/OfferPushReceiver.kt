package ci.donigo.donigo_livreur

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/**
 * Réception brute des messages Firebase (même principe que le récepteur du module Firebase de Flutter, qui reste actif) :
 * une demande d'expédition envoyée en message « données » lance aussitôt la sonnerie native, application ouverte, en arrière-plan
 * ou fermée, sans attendre l'interface Flutter. Les messages avec notification système (anciennes versions du serveur) sont ignorés ici.
 */
class OfferPushReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val extras = intent.extras ?: return
        val type = extras.getString("type") ?: return
        if (type != "delivery_offer" && type != "push_test") return
        if (extras.keySet().any { it.startsWith("gcm.n.") || it.startsWith("gcm.notification.") }) return
        val data = HashMap<String, String>()
        for (k in listOf("type", "offer_id", "reference", "expires_at", "title", "body", "attempt", "ack", "ack_url", "match_basis", "ring_seq")) {
            extras.getString(k)?.let { data[k] = it }
        }
        data["src"] = "push"
        RingService.ack(context, data, "received " + RingService.phoneState(context))
        RingService.ring(context.applicationContext, data)
    }
}
