import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/presence.dart';
import '../core/pro.dart';
import '../core/push.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// Paramètres > Réception des commandes : tout ce qui conditionne l'arrivée des demandes application fermée,
/// avec l'état réel (session, alertes, autorisation, canal, synchronisation, zones, batterie) et un push de test.
class ReceptionScreen extends StatefulWidget {
  const ReceptionScreen({super.key});
  @override
  State<ReceptionScreen> createState() => _ReceptionScreenState();
}

class _ReceptionScreenState extends State<ReceptionScreen> with WidgetsBindingObserver {
  ({bool enabled, int channelImportance})? notif;
  bool? battery;
  bool saving = false, syncing = false, testing = false;
  Set<String>? zones;
  String? testResult;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _probe();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) context.session.reload().catchError((_) {});
    });
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  // retour des réglages Android : état relu
  @override
  void didChangeAppLifecycleState(AppLifecycleState st) {
    if (st == AppLifecycleState.resumed) _probe();
  }

  Future<void> _probe() async {
    final n = await Presence.notificationState();
    final b = await Presence.batteryFree();
    if (mounted) setState(() => (notif = n, battery = b));
  }

  Future<void> _prefs(Map<String, Object?> body, String ok) async {
    setState(() => saving = true);
    final s = context.session;
    try {
      final r = await s.api.post('/courier/dispatch-preferences', body) as Map;
      s.setMe(r['me'] as Map);
      if (mounted) toast(context, ok);
    } on ApiError catch (e) {
      if (mounted) toast(context, e.message, error: true);
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  Future<void> _sync() async {
    setState(() => syncing = true);
    final s = context.session;
    final ok = await Push.register(s.api, '/courier/devices');
    await s.reload().catchError((_) {});
    await _probe();
    if (!mounted) return;
    setState(() => syncing = false);
    toast(context, ok ? 'Téléphone synchronisé.' : (Push.lastError ?? 'Synchronisation impossible.'), error: !ok);
  }

  Future<void> _test() async {
    setState(() => (testing = true, testResult = null));
    final s = context.session;
    try {
      final r = await s.api.post('/courier/push-test') as Map;
      s.setMe(r['me'] as Map);
      final res = ((r['data'] as List?) ?? const []).cast<Map>();
      final ok = res.any((x) => x['status'] == 'fcm_accepted');
      testResult = ok
          ? 'Envoyé par DoniGo et accepté par Firebase. Quittez l’application : la notification « Test de réception » doit s’afficher avec le son DoniGo.'
          : 'Échec de l’envoi (${res.map((x) => x['error_code'] ?? x['status']).join(', ')}). Touchez « Synchroniser » puis réessayez.';
    } on ApiError catch (e) {
      testResult = e.status == 429 ? 'Trop de tests : réessayez dans quelques minutes.' : e.message;
    }
    if (mounted) setState(() => testing = false);
  }

  @override
  Widget build(BuildContext context) {
    final me = SessionScope.of(context).me; // reconstruit à chaque mise à jour du profil
    final receives = me['receives_offers'] != false;
    final catalog = ((me['zone_catalog'] as List?) ?? const []).map((z) => '$z').toList();
    final declared = ((me['work_zones'] as List?) ?? const []).map((z) => '$z').toSet();
    final sel = zones ?? declared;
    final devices = ((me['push_devices'] as List?) ?? const []).cast<Map>();
    final dev = devices.isEmpty ? null : devices.first;
    final last = dev?['last_push'] as Map?;
    final n = notif;
    final notifOk = n == null || (n.enabled && n.channelImportance != 0);
    final approved = me['status'] == 'approved';
    return Scaffold(
      appBar: AppBar(
        title: const Text('Réception des commandes'),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/compte')),
      ),
      body: PageBody(
        children: [
          const Text(
            'Les demandes de vos zones arrivent par notification, même application fermée ou hors ligne. '
            'Fermer l’application ne vous déconnecte pas.',
            style: TextStyle(color: C.muted),
          ),
          const SizedBox(height: 14),
          ProCard(
            title: 'Session',
            icon: Icons.verified_user_outlined,
            children: [
              _line(true, 'Connecté : ${me['name'] ?? me['email'] ?? ''}'),
              _line(approved, approved ? 'Dossier validé' : 'Dossier non validé : aucune demande tant qu’il n’est pas validé'),
              _line(me['receives_requests'] == true, me['receives_requests'] == true ? 'Colis des particuliers autorisés' : 'Colis des particuliers non activés'),
            ],
          ),
          ProCard(
            title: 'Alertes de demandes',
            icon: Icons.notifications_active_outlined,
            children: [
              Semantics(
                toggled: receives,
                child: SwitchListTile(
                  key: const Key('alerts'),
                  contentPadding: EdgeInsets.zero,
                  value: receives,
                  onChanged: saving ? null : (v) => _prefs({'receives_offers': v}, v ? 'Alertes activées.' : 'Alertes en pause.'),
                  title: const Text('Recevoir les demandes de mes zones', style: TextStyle(fontWeight: FontWeight.w700)),
                  subtitle: Text(
                    receives
                        ? 'Actif même hors ligne. « En ligne » sert à être proposé en priorité grâce à votre position.'
                        : 'En pause : vous ne recevez des demandes que lorsque vous êtes en ligne.',
                  ),
                ),
              ),
            ],
          ),
          ProCard(
            title: 'Notifications du téléphone',
            icon: Icons.phonelink_ring_outlined,
            children: [
              _line(n?.enabled ?? true, (n?.enabled ?? true) ? 'Notifications autorisées' : 'Notifications refusées : aucune demande ne s’affichera'),
              _line((n?.channelImportance ?? 4) >= 3 || n?.channelImportance == -1, switch (n?.channelImportance) {
                0 => 'Canal « Nouvelles demandes » désactivé',
                1 || 2 => 'Canal « Nouvelles demandes » silencieux',
                -1 => 'Canal « Nouvelles demandes » créé à la première demande',
                _ => 'Canal « Nouvelles demandes » actif avec le son DoniGo',
              }),
              const SizedBox(height: 10),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  Btn('Réglages des notifications', kind: notifOk ? K.o : K.p, small: true, full: false, onPressed: Presence.openNotificationSettings),
                  if (n != null && n.channelImportance >= 0) Btn('Son et importance', kind: K.o, small: true, full: false, onPressed: Presence.openChannelSettings),
                ],
              ),
            ],
          ),
          ProCard(
            title: 'Synchronisation avec DoniGo',
            icon: Icons.sync,
            children: [
              if (me['push_enabled'] == false) _line(false, 'Notifications push pas encore activées par la plateforme'),
              _line(dev != null, dev == null ? 'Téléphone non inscrit aux notifications' : 'Téléphone inscrit · ${Fmt.dt(dev['synced_at'])}'),
              if (dev?['notifications_allowed'] == false) _line(false, 'Le serveur voit les notifications refusées'),
              if (last != null) _line(last['status'] == 'fcm_accepted', 'Dernier envoi : ${_pushLabel(last)} · ${Fmt.dt(last['at'])}'),
              if (Push.lastError != null) _line(false, Push.lastError!),
              const SizedBox(height: 10),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  Btn('Synchroniser', kind: K.o, small: true, full: false, loading: syncing, onPressed: syncing ? null : _sync),
                  Btn('Envoyer une notification de test', small: true, full: false, loading: testing, onPressed: testing || dev == null ? null : _test),
                ],
              ),
              if (testResult != null) ...[const SizedBox(height: 10), Semantics(liveRegion: true, child: Text(testResult!, key: const Key('test-result')))],
            ],
          ),
          ProCard(
            title: 'Zones de travail',
            icon: Icons.map_outlined,
            children: [
              const Text('Sans position récente, vous recevez les demandes dont la collecte est dans ces communes (proximité non vérifiée).', style: TextStyle(color: C.muted, fontSize: 13)),
              const SizedBox(height: 10),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final z in catalog)
                    FilterChip(
                      label: Text(z),
                      selected: sel.contains(z),
                      onSelected: (v) {
                        final next = {...sel};
                        v ? next.add(z) : next.remove(z);
                        setState(() => zones = next);
                      },
                    ),
                ],
              ),
              if (zones != null && !_same(zones!, declared)) ...[
                const SizedBox(height: 12),
                Btn(
                  'Enregistrer mes zones',
                  loading: saving,
                  onPressed: saving || zones!.length > 12
                      ? null
                      : () async {
                          await _prefs({'work_zones': zones!.toList()}, 'Zones enregistrées.');
                          if (mounted) setState(() => zones = null);
                        },
                ),
              ],
            ],
          ),
          ProCard(
            title: 'Batterie',
            icon: Icons.battery_alert_outlined,
            children: [
              _line(
                battery ?? true,
                (battery ?? true) ? 'DoniGo Livreur n’est pas limité par l’économie de batterie' : 'Économie de batterie active : certains téléphones retardent les notifications',
              ),
              const SizedBox(height: 10),
              Btn('Ouvrir les réglages de batterie', kind: K.o, small: true, full: false, onPressed: Presence.openBatterySettings),
            ],
          ),
        ],
      ),
    );
  }

  static bool _same(Set<String> a, Set<String> b) => a.length == b.length && a.containsAll(b);

  static String _pushLabel(Map p) => switch ('${p['status']}') {
    'fcm_accepted' => 'accepté par Firebase',
    'queued' || 'sending' => 'en cours',
    'retry_wait' => 'nouvel essai prévu',
    'expired' => 'expiré',
    _ => 'échec${p['error_code'] != null ? ' (${p['error_code']})' : ''}',
  };

  Widget _line(bool ok, String text) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 3),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Icon(ok ? Icons.check_circle : Icons.error_outline, size: 18, color: ok ? C.success : C.error),
        const SizedBox(width: 8),
        Expanded(child: Text(text)),
      ],
    ),
  );
}
