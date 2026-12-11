import 'dart:async';

import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'company.dart';

const payLabels = {
  'cash_pickup': 'Espèces à la collecte',
  'cash_delivery': 'Espèces à la livraison',
  'prepaid': 'Déjà payé en ligne',
};
const sizeLabels = {'small': 'Petit colis', 'medium': 'Colis moyen', 'large': 'Grand colis'};

String km(num? m) => m == null ? '—' : (m < 1000 ? '${m.round()} m' : '${(m / 1000).toStringAsFixed(1).replaceAll('.', ',')} km');

/// Accueil livreur : statut du dossier, passage en ligne (GPS), mission en cours et offres reçues en temps réel.
class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});
  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  List offers = [];
  Duration skew = Duration.zero;
  Timer? _poll, _tick;
  bool switching = false, loading = false;
  String? pollError;
  String? _lastMission;

  @override
  void initState() {
    super.initState();
    _tick = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted && offers.isNotEmpty) setState(() {});
    });
    _poll = Timer.periodic(const Duration(seconds: 6), (_) => refresh());
    WidgetsBinding.instance.addPostFrameCallback((_) => refresh());
  }

  @override
  void dispose() {
    _poll?.cancel();
    _tick?.cancel();
    super.dispose();
  }

  Future<void> refresh() async {
    if (!mounted || loading) return;
    final s = context.session;
    loading = true;
    try {
      await s.reload();
      final m = s.activeMission?['id'] as String?;
      if (m != null && _lastMission != m && _lastMission != null && mounted) toast(context, 'Mission attribuée : ${s.activeMission!['reference']}');
      _lastMission = m ?? '';
      if (s.online) {
        final r = await s.api.get('/courier/offers') as Map;
        final st = DateTime.tryParse('${r['server_time']}');
        if (st != null) skew = st.difference(DateTime.now().toUtc());
        offers = r['data'] as List;
      } else {
        offers = [];
      }
      pollError = null;
    } on ApiError catch (e) {
      pollError = e.message;
    } finally {
      loading = false;
      if (mounted) setState(() {});
    }
  }

  Future<void> toggle(bool on) async {
    final s = context.session;
    setState(() => switching = true);
    try {
      final msg = on ? await s.goOnline() : await s.goOffline();
      if (msg != null && mounted) toast(context, msg, error: on);
      if (on && msg == null && mounted) toast(context, 'Vous êtes en ligne : les demandes proches vont arriver ici.');
      await refresh();
    } on ApiError catch (e) {
      if (mounted) toast(context, e.message, error: true);
    } finally {
      if (mounted) setState(() => switching = false);
    }
  }

  int left(Map o) {
    final exp = DateTime.tryParse('${o['expires_at']}');
    if (exp == null) return 0;
    return exp.difference(DateTime.now().toUtc().add(skew)).inSeconds.clamp(0, 99999);
  }

  Future<void> respond(Map o, String action, [int? price]) async {
    final s = context.session;
    final r = await act(
      context,
      () => s.api.post('/courier/offers/${o['id']}', {'action': action, 'price_xof': ?price}),
      success: switch (action) {
        'accept' => 'Course acceptée : rendez-vous au point de collecte.',
        'counter' => 'Contre-offre envoyée à l’expéditeur.',
        _ => 'Demande refusée.',
      },
    );
    await refresh();
    if (r is Map && r['mission'] != null && mounted) context.push('/missions/${r['mission']}');
  }

  Future<void> accept(Map o) async {
    final ok = await confirm(
      context,
      title: 'Accepter la course ?',
      body: 'Prix ${Fmt.xof(o['price_xof'])} (vous recevez ${Fmt.xof(o['net_xof'])} après commission). '
          'Paiement : ${payLabels[o['payment_mode']] ?? o['payment_mode']}. '
          '${o['mode'] == 'scheduled' ? 'Réservation pour le ${Fmt.dt(o['scheduled_at'])} : soyez présent à l’heure.' : 'Rendez-vous immédiatement au point de collecte.'}',
      ok: 'Accepter',
      danger: false,
    );
    if (ok && mounted) await respond(o, 'accept');
  }

  Future<void> counter(Map o) async {
    final c = TextEditingController(text: '${(o['price_xof'] as num) + 500}');
    String? err;
    final price = await showDialog<int>(
      context: context,
      builder: (d) => StatefulBuilder(
        builder: (d, set) => AlertDialog(
          title: const Text('Proposer un autre prix'),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('Prix proposé par l’expéditeur : ${Fmt.xof(o['price_xof'])}. Votre prix doit être supérieur ; l’expéditeur l’accepte ou non.'),
              const SizedBox(height: 12),
              Field('Votre prix (F CFA)', controller: c, keyboard: TextInputType.number, formatters: [FilteringTextInputFormatter.digitsOnly], error: err),
            ],
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(d), child: const Text('Annuler')),
            FilledButton(
              onPressed: () {
                final v = int.tryParse(c.text) ?? 0;
                if (v <= (o['price_xof'] as num)) return set(() => err = 'Indiquez un prix supérieur à ${Fmt.xof(o['price_xof'])}.');
                Navigator.pop(d, v);
              },
              child: const Text('Envoyer'),
            ),
          ],
        ),
      ),
    );
    if (price != null && mounted) await respond(o, 'counter', price);
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final me = s.me;
    final mission = s.activeMission;
    final ready = s.approved && me['suspended'] != true;
    final requests = me['receives_requests'] == true;
    return Scaffold(
      appBar: AppBar(
        title: Text('Bonjour ${me['first_name'] ?? me['name'] ?? ''}'),
        actions: [
          IconButton(tooltip: 'Notifications', icon: const Icon(Icons.notifications_outlined), onPressed: () => context.push('/notifications')),
        ],
      ),
      body: RefreshIndicator(
        color: C.primary,
        onRefresh: refresh,
        child: PageBody(
          children: [
            if (pollError != null) Alert(pollError!, tone: Tone.warn),
            const InvitationsBox(),
            ..._status(s.me),
            Box(
              color: s.online ? C.successSoft : C.surface,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(s.online ? 'En ligne' : 'Hors ligne', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                            Text(
                              s.online
                                  ? (requests ? 'Vous recevez les missions et les demandes proches de vous.' : 'Vous pouvez recevoir les missions de votre entreprise.')
                                  : 'Passez en ligne pour recevoir des missions.',
                              style: const TextStyle(color: C.muted),
                            ),
                          ],
                        ),
                      ),
                      switching
                          ? const SizedBox(width: 28, height: 28, child: CircularProgressIndicator(strokeWidth: 3, color: C.primary))
                          : Switch(
                              value: s.online,
                              activeThumbColor: Colors.white,
                              activeTrackColor: C.success,
                              onChanged: ready || s.online ? toggle : null,
                            ),
                    ],
                  ),
                  if (s.online || mission != null) ...[
                    const SizedBox(height: 8),
                    Text(
                      s.gpsIssue ?? (s.lastFix == null ? 'Position : en attente du GPS…' : 'Position envoyée à ${Fmt.time(s.lastFix!.toIso8601String())}'),
                      style: TextStyle(fontSize: 12, color: s.gpsIssue != null ? C.error : C.muted),
                    ),
                  ],
                ],
              ),
            ),
            if (mission != null)
              Box(
                color: C.primarySoft,
                onTap: () => context.push('/missions/${mission['id']}'),
                child: Row(
                  children: [
                    const Icon(Icons.route, color: C.primary),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Text('Mission en cours', style: TextStyle(fontWeight: FontWeight.w700)),
                          Text('${mission['reference']} · ${statusFr(mission['status'])}', style: const TextStyle(color: C.muted)),
                        ],
                      ),
                    ),
                    const Icon(Icons.chevron_right),
                  ],
                ),
              ),
            if (s.online && requests) ...[
              H('Demandes reçues', trailing: Text('${offers.length}', style: const TextStyle(color: C.muted))),
              if (offers.isEmpty)
                const Empty(
                  title: 'Aucune demande pour le moment',
                  text: 'Restez en ligne : les demandes sont proposées d’abord aux livreurs les plus proches du point de collecte.',
                  icon: Icons.radar,
                ),
              for (final o in offers) _offer(o as Map),
            ],
          ],
        ),
      ),
    );
  }

  List<Widget> _status(Map me) {
    final out = <Widget>[];
    if (me['suspended'] == true) {
      out.add(const Alert('Compte suspendu par la plateforme : contactez le support Donigo.', tone: Tone.error));
    } else if (me['status'] != 'approved') {
      final missing = (me['missing_documents'] as List?) ?? [];
      final noVehicle = me['vehicle'] == null;
      out.add(
        Alert(
          noVehicle
              ? 'Étape 1 : indiquez votre véhicule et votre zone, puis déposez vos pièces.'
              : missing.isNotEmpty
              ? 'Étape 2 : déposez les pièces manquantes (${missing.map((t) => (me['doc_types'] as Map?)?[t] ?? t).join(', ')}).'
              : me['last_decision_reason'] != null
              ? 'Dossier à compléter : ${me['last_decision_reason']}'
              : 'Dossier en cours de vérification par la plateforme. Vous serez notifié dès sa validation.',
          tone: Tone.warn,
          action: noVehicle || missing.isNotEmpty || me['last_decision_reason'] != null
              ? Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: Btn('Compléter mon dossier', small: true, full: false, onPressed: () => context.push('/dossier')),
                )
              : null,
        ),
      );
    } else if (me['receives_requests'] != true) {
      out.add(
        Alert(
          me['marketplace'] != true
              ? 'Colis des particuliers : votre entreprise ${me['company'] ?? ''} ne vous les a pas encore autorisés.'
              : 'Colis des particuliers désactivés : activez-les dans Compte pour recevoir les demandes proches.',
          tone: Tone.info,
          action: me['marketplace'] == true
              ? Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: Btn('Ouvrir Compte', small: true, full: false, onPressed: () => context.go('/compte')),
                )
              : null,
        ),
      );
    }
    return out;
  }

  Widget _offer(Map o) {
    final p = (o['parcel'] as Map?) ?? {};
    final countered = o['status'] == 'countered';
    final sec = left(o);
    return Box(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Pill(o['mode'] == 'scheduled' ? 'Réservation ${Fmt.dt(o['scheduled_at'])}' : 'Immédiat', tone: o['mode'] == 'scheduled' ? Tone.info : Tone.primary),
              const Spacer(),
              Semantics(
                liveRegion: true,
                child: Text(
                  sec > 0 ? 'Expire dans ${sec ~/ 60 > 0 ? '${sec ~/ 60} min ' : ''}${sec % 60} s' : 'Expirée',
                  style: TextStyle(fontSize: 12, color: sec < 15 ? C.error : C.muted, fontWeight: FontWeight.w600),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Text('${o['pickup_commune'] ?? '—'} – ${o['dropoff_commune'] ?? '—'}', style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w700)),
          const SizedBox(height: 4),
          Text(
            'Collecte à ${km(o['distance_to_pickup_m'])} de vous · trajet ${km(o['trip_distance_m'])}',
            style: const TextStyle(color: C.muted),
          ),
          const SizedBox(height: 8),
          Text(
            [sizeLabels[p['size']] ?? p['size'], p['description'], if (p['fragile'] == true) 'Fragile', if (p['weight_g'] != null) '${((p['weight_g'] as num) / 1000).toStringAsFixed(1)} kg']
                .where((x) => x != null && '$x'.isNotEmpty)
                .join(' · '),
          ),
          const Divider(height: 20),
          KV('Prix proposé', Fmt.xof(o['price_xof']), bold: true),
          KV('Vous recevez', Fmt.xof(o['net_xof']), bold: true),
          KV('Commission plateforme', '${'${o['commission_pct']}'.replaceAll('.', ',')} %'),
          KV('Paiement', payLabels[o['payment_mode']] ?? '${o['payment_mode']}'),
          const SizedBox(height: 10),
          if (countered)
            Alert('Contre-offre de ${Fmt.xof(o['counter_price_xof'])} envoyée : en attente de la réponse de l’expéditeur.', tone: Tone.info)
          else
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                Btn('Accepter', kind: K.g, full: false, icon: Icons.check, onPressed: sec > 0 ? () => accept(o) : null),
                Btn('Proposer un prix', kind: K.o, full: false, onPressed: sec > 0 ? () => counter(o) : null),
                Btn('Refuser', kind: K.t, full: false, onPressed: sec > 0 ? () => respond(o, 'decline') : null),
              ],
            ),
        ],
      ),
    );
  }
}

String statusFr(dynamic s) =>
    const {
      'ASSIGNED': 'Attribuée',
      'EN_ROUTE_PICKUP': 'En route vers la collecte',
      'ARRIVED_PICKUP': 'Arrivé à la collecte',
      'COLLECTED': 'Colis collecté',
      'EN_ROUTE_DROPOFF': 'En route vers la livraison',
      'ARRIVED_DROPOFF': 'Arrivé à destination',
      'DELIVERED': 'Livrée',
      'FAILED_ATTEMPT': 'Tentative échouée',
      'RESCHEDULED': 'Relivraison programmée',
      'RETURN_PENDING': 'Retour à faire',
      'RETURNING': 'Retour en cours',
      'RETURNED': 'Retournée',
      'CANCELLED': 'Annulée',
    }[s] ??
    '$s';
