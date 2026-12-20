import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/api.dart';
import '../core/call.dart';
import '../core/city.dart';
import '../core/presence.dart';
import '../core/price.dart';
import '../core/pro.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'company.dart';

const payLabels = {'cash_pickup': 'Espèces à la collecte', 'cash_delivery': 'Espèces à la livraison', 'prepaid': 'Déjà payé en ligne'};
const sizeLabels = {'small': 'Petit colis', 'medium': 'Colis moyen', 'large': 'Grand colis'};

/// Distance au point de collecte, seulement si la position est récente ; sinon « proximité non vérifiée » (ciblage par zone).
String pickupCaption(Map o) => o['distance_to_pickup_m'] == null ? 'Collecte · proximité non vérifiée' : 'Collecte · à ${km(o['distance_to_pickup_m'] as num?)} de vous';

/// Destination d'une offre : gare de la compagnie (envoi vers une ville de l'intérieur) ou adresse de livraison.
String dropoffCaption(Map o) {
  final g = o['group'] as Map?;
  if (g != null) return 'Envoi groupé · ${g['count']} adresses de livraison';
  final st = o['station'] as Map?;
  return st == null ? 'Livraison · trajet ${km(o['trip_distance_m'])}' : 'Gare ${st['company']} → ${st['city']} · trajet ${km(o['trip_distance_m'])}';
}

/// Envoi en gare : frais de car à recevoir de l'expéditeur à la collecte, en plus de la course.
/// Envoi groupé : un seul livreur pour tous les colis ; communes et prix de chaque arrêt, espèces à la collecte et à la livraison.
String? groupNote(Map o) {
  final g = o['group'] as Map?;
  if (g == null) return null;
  final stops = ((g['stops'] as List?) ?? const []).cast<Map>();
  return [
    'Envoi groupé ${g['count']} livraisons : ${stops.map((x) => '${x['commune'] ?? '—'} ${Fmt.xof(x['price_xof'])}').join(', ')}',
    if (((g['cash_pickup_xof'] ?? 0) as num) > 0) 'à encaisser à la collecte ${Fmt.xof(g['cash_pickup_xof'])}',
    if (((g['cash_delivery_xof'] ?? 0) as num) > 0) 'à la livraison ${Fmt.xof(g['cash_delivery_xof'])}',
  ].join(' · ');
}

/// Article payé à la livraison : le destinataire remet au livreur le prix de l'article (et la course si payée à la livraison), à remettre ensuite au vendeur.
String? articleNote(Map o) {
  final a = ((o['article_xof'] ?? 0) as num);
  if (a <= 0) return null;
  return 'Article payé à la livraison ${Fmt.xof(a)} : le destinataire vous remet ${Fmt.xof(o['collect_at_dropoff_xof'])}, puis vous remettez ${Fmt.xof(a)} au vendeur';
}

/// Expédition vers une ville de l'intérieur : colis à déposer à la gare d'une compagnie de car (affiché sur tous les écrans).
const stationTitle = 'Expédition du colis en gare';
bool isStation(Map? x) => x?['station'] is Map;
String stationDest(Map x) {
  final st = x['station'] as Map;
  return 'Dépôt à la gare ${st['company']} · vers ${st['city']}';
}

String? stationNote(Map o) {
  final st = o['station'] as Map?;
  return st == null ? null : 'Envoi en gare : recevez aussi ${Fmt.xof(st['fare_xof'])} de frais de car à la collecte';
}

/// Titre de la notification d'appel : expédition en gare, sinon nouvelle demande.
String ringTitle(Map o) => isStation(o)
    ? '$stationTitle : ${o['pickup_commune'] ?? ''} → gare ${(o['station'] as Map)['company']} (${(o['station'] as Map)['city']})'
    : 'Nouvelle demande : ${o['pickup_commune'] ?? ''} → ${o['dropoff_commune'] ?? ''}';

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
  Map? today;
  int unread = 0, _n = 0;

  @override
  void initState() {
    super.initState();
    _tick = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted && offers.isNotEmpty) setState(() {});
    });
    _poll = Timer.periodic(const Duration(seconds: 4), (_) => refresh());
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
      // en ligne, ou hors ligne avec alertes de zone actives (D52) : les offres reçues restent consultables ici
      if (s.online || (s.me['receives_offers'] != false && s.me['receives_requests'] == true)) {
        final r = await s.api.get('/courier/offers') as Map;
        final st = DateTime.tryParse('${r['server_time']}');
        if (st != null) skew = st.difference(DateTime.now().toUtc());
        offers = r['data'] as List;
        OfferCall.pruneStale(offers.map((o) => '${(o as Map)['id']}').toSet());
        _ringIfNew();
      } else {
        offers = [];
      }
      if (_n++ % 5 == 0 && s.approved) {
        final e = await s.api.get('/courier/earnings') as Map;
        today = (e['data'] as Map?)?['today'] as Map?;
        final n = await s.api.get('/courier/notifications') as Map;
        unread = ((n['unread'] ?? 0) as num).toInt();
      }
      pollError = null;
    } on ApiError catch (e) {
      pollError = e.message;
    } finally {
      loading = false;
      if (mounted) setState(() {});
    }
  }

  /// Nouvelle demande vue par l'actualisation (push absent ou en retard) : sonnerie + écran d'appel, une fois par offre.
  void _ringIfNew() {
    final fresh = offers.cast<Map>().where((o) => o['status'] != 'countered' && left(o) > 0 && !OfferCall.seen.contains('${o['id']}')).toList();
    if (fresh.isEmpty || !mounted) return;
    if (WidgetsBinding.instance.lifecycleState != AppLifecycleState.resumed) {
      // application en arrière-plan (push absent ou en retard) : sonnerie native seule, une fois par demande ;
      // rien n'est marqué vu, l'écran de réponse s'ouvrira au retour ou par la notification
      final o = fresh.first;
      OfferCall.ring(id: '${o['id']}', title: ringTitle(o), body: Fmt.xof(o['price_xof']), expiresAt: o['expires_at']?.toString(), seconds: left(o));
      return;
    }
    for (final o in fresh) {
      OfferCall.seen.add('${o['id']}');
    }
    if (!OfferCall.canRing) return; // une offre sonne déjà à l'écran
    final o = fresh.first;
    OfferCall.ring(id: '${o['id']}', title: ringTitle(o), body: Fmt.xof(o['price_xof']), expiresAt: o['expires_at']?.toString(), seconds: left(o));
    if (OfferCall.showing) {
      OfferCall.focus = '${o['id']}';
      OfferCall.reload?.call(); // écran resté ouvert sur une offre terminée : il affiche la nouvelle
      return;
    }
    OfferCall.showing = true;
    context.push('/appel');
  }

  Future<void> toggle(bool on) async {
    final s = context.session;
    setState(() => switching = true);
    try {
      final msg = on ? await s.goOnline() : await s.goOffline();
      if (msg != null && mounted) toast(context, msg, error: on);
      if (on && msg == null && mounted) toast(context, 'Vous êtes en ligne : les demandes proches vont arriver ici.');
      if (on && msg == null && mounted) await _batteryCheck();
      await refresh();
    } on ApiError catch (e) {
      if (mounted) toast(context, e.message, error: true);
    } finally {
      if (mounted) setState(() => switching = false);
    }
  }

  /// Économie de batterie active : certains téléphones retardent les notifications une fois l'application quittée.
  /// Information seulement : le livreur choisit d'ouvrir les réglages (aucune exemption forcée).
  Future<void> _batteryCheck() async {
    if (await Presence.batteryFree() || !mounted) return;
    final ok = await confirm(
      context,
      title: 'Économie de batterie',
      body:
          'Sur certains téléphones, l’économie de batterie peut retarder les notifications de DoniGo Livreur une fois l’application quittée. '
          'Si des demandes vous échappent, vous pouvez retirer DoniGo Livreur de l’optimisation dans les réglages.',
      ok: 'Ouvrir les réglages',
      danger: false,
    );
    if (ok) await Presence.openBatterySettings();
  }

  int left(Map o) {
    final exp = DateTime.tryParse('${o['expires_at']}');
    if (exp == null) return 0;
    return exp.difference(DateTime.now().toUtc().add(skew)).inSeconds.clamp(0, 99999);
  }

  Future<void> respond(Map o, String action, [int? price, Map<String, int>? prices]) async {
    final s = context.session;
    final r = await act(
      context,
      () => s.api.post('/courier/offers/${o['id']}', {'action': action, 'price_xof': ?price, 'prices': ?prices}),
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
      title: isStation(o) ? 'Accepter l’expédition en gare ?' : 'Accepter la course ?',
      body:
          '${isStation(o) ? '$stationTitle : ${stationDest(o)}. ${stationNote(o)}. ' : ''}'
          'Prix ${Fmt.xof(o['price_xof'])} (vous recevez ${Fmt.xof(o['net_xof'])} après commission). '
          '${o['group'] != null ? '${groupNote(o)}. ' : 'Paiement : ${payLabels[o['payment_mode']] ?? o['payment_mode']}. '}'
          '${articleNote(o) != null ? '${articleNote(o)}. ' : ''}'
          '${o['mode'] == 'scheduled' ? 'Réservation pour le ${Fmt.dt(o['scheduled_at'])} : soyez présent à l’heure.' : 'Rendez-vous immédiatement au point de collecte.'}',
      ok: 'Accepter',
      danger: false,
    );
    if (ok && mounted) await respond(o, 'accept');
  }

  Future<void> counter(Map o) async {
    if (o['group'] != null) {
      final prices = await askGroupCounter(context, o);
      if (prices != null && mounted) await respond(o, 'counter', null, prices);
      return;
    }
    final price = await askCounterPrice(context, o);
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
        title: Text('Bonjour ${me['first_name'] ?? me['name'] ?? ''} 👋', style: const TextStyle(fontWeight: FontWeight.w800)),
        actions: [
          IconButton(
            tooltip: 'Notifications',
            icon: Badge(isLabelVisible: unread > 0, label: Text('$unread'), backgroundColor: C.primary, child: const Icon(Icons.notifications_outlined)),
            onPressed: () async {
              await context.push('/notifications');
              unread = 0;
              if (mounted) setState(() {});
            },
          ),
        ],
      ),
      body: RefreshIndicator(
        color: C.primary,
        onRefresh: () {
          _n = 0;
          return refresh();
        },
        child: PageBody(
          children: [
            if (!s.cityPromptHidden && s.me['city'] == null && ((s.me['cities'] as List?) ?? const []).isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: CityPromptCard(
                  onDismiss: () => setState(() => s.cityPromptHidden = true),
                  onChoose: () async {
                    final c = await pickCity(context, s.me['cities'] as List, null);
                    if (c != null && context.mounted) await act(context, () => s.setCity(c), success: 'Ville enregistrée.');
                  },
                ),
              ),
            const AppBanner(padding: EdgeInsets.only(bottom: 12)),
            if (pollError != null) Alert(pollError!, tone: Tone.warn),
            const InvitationsBox(),
            ..._status(s.me),
            if (s.me['articles_pending'] is Map)
              Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: Alert(
                  key: const Key('articles-pending'),
                  s.me['articles_pending']['blocked'] == true
                      ? 'Nouvelles courses bloquées : remettez aux vendeurs ${Fmt.xof(s.me['articles_pending']['total_xof'])} encaissés pour leurs articles.'
                      : 'À remettre aux vendeurs : ${Fmt.xof(s.me['articles_pending']['total_xof'])} (${s.me['articles_pending']['count']} article(s) payés à la livraison).',
                  tone: s.me['articles_pending']['blocked'] == true ? Tone.error : Tone.warn,
                  action: Padding(
                    padding: const EdgeInsets.only(top: 8),
                    child: Btn('Voir les sommes à remettre', small: true, full: false, onPressed: () => context.push('/articles')),
                  ),
                ),
              ),
            _hero(s, ready, requests),
            if (mission != null) _mission(mission),
            if ((s.online || s.me['receives_offers'] != false) && requests) ...[
              Padding(
                padding: const EdgeInsets.only(top: 4, bottom: 10),
                child: Row(
                  children: [
                    Expanded(
                      child: Text(AppConfig.text('courier_home_title', 'Demandes à proximité', context), style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                    ),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 3),
                      decoration: BoxDecoration(color: C.primarySoft, borderRadius: BorderRadius.circular(20)),
                      child: Text(
                        '${offers.length}',
                        style: TextStyle(color: C.primaryDark, fontWeight: FontWeight.w800),
                      ),
                    ),
                  ],
                ),
              ),
              if (offers.isEmpty)
                const ProCard(
                  children: [
                    Empty(
                      title: 'Aucune demande pour le moment',
                      text: 'Les demandes de vos zones arrivent par notification, même application fermée. En ligne, vous êtes proposé en priorité selon votre position.',
                      icon: Icons.radar,
                    ),
                  ],
                ),
              for (final o in offers) _offer(o as Map),
            ],
          ],
        ),
      ),
    );
  }

  Widget _hero(Session s, bool ready, bool requests) {
    final online = s.online;
    final gps = s.gpsIssue ?? (s.lastFix == null ? 'Position : en attente du GPS…' : 'Position envoyée à ${Fmt.time(s.lastFix!.toIso8601String())}');
    return HeroBanner(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 12,
                height: 12,
                decoration: BoxDecoration(
                  color: online ? const Color(0xFF4ADE80) : Colors.white54,
                  shape: BoxShape.circle,
                  border: Border.all(color: Colors.white, width: 2),
                ),
              ),
              const SizedBox(width: 8),
              Text(online ? 'Vous êtes en ligne' : 'Vous êtes hors ligne', style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
            ],
          ),
          const SizedBox(height: 6),
          Text(
            online
                ? (requests ? 'Vous recevez les missions et les demandes proches de vous.' : 'Vous recevez les missions de votre entreprise.')
                : (requests && s.me['receives_offers'] != false
                      ? 'Les demandes de vos zones vous arrivent quand même par notification. En ligne, vous êtes proposé en priorité.'
                      : 'Passez en ligne pour recevoir des missions.'),
          ),
          if (online || s.activeMission != null) ...[const SizedBox(height: 4), Text(gps, style: TextStyle(fontSize: 12, color: s.gpsIssue != null ? const Color(0xFFFFE08A) : Colors.white))],
          if (today != null) ...[
            const SizedBox(height: 14),
            Row(
              children: [
                Expanded(child: PinkStat('Gains du jour', Fmt.xof(today!['net_xof']))),
                const SizedBox(width: 10),
                Expanded(child: PinkStat('Courses du jour', '${today!['missions'] ?? 0}')),
              ],
            ),
          ],
          const SizedBox(height: 16),
          SizedBox(
            width: double.infinity,
            height: 52,
            child: switching
                ? const Center(
                    child: SizedBox(width: 28, height: 28, child: CircularProgressIndicator(strokeWidth: 3, color: Colors.white)),
                  )
                : online
                ? OutlinedButton.icon(
                    onPressed: () => toggle(false),
                    style: OutlinedButton.styleFrom(
                      foregroundColor: Colors.white,
                      side: const BorderSide(color: Colors.white, width: 1.5),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                    ),
                    icon: const Icon(Icons.power_settings_new),
                    label: const Text('Passer hors ligne', style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800)),
                  )
                : FilledButton.icon(
                    onPressed: ready ? () => toggle(true) : null,
                    style: FilledButton.styleFrom(
                      backgroundColor: Colors.white,
                      backgroundBuilder: plainBackground, // bouton blanc sur le bandeau
                      foregroundColor: C.primaryDark,
                      disabledBackgroundColor: Colors.white24,
                      disabledForegroundColor: Colors.white70,
                      elevation: 3,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                    ),
                    icon: const Icon(Icons.bolt),
                    label: const Text('Passer en ligne', style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800)),
                  ),
          ),
        ],
      ),
    );
  }

  Widget _mission(Map mission) => Padding(
    padding: const EdgeInsets.only(bottom: 16),
    child: Material(
      color: C.surface,
      borderRadius: BorderRadius.circular(16),
      child: InkWell(
        borderRadius: BorderRadius.circular(16),
        onTap: () => context.push('/missions/${mission['id']}'),
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(16),
            border: Border.all(color: C.primary, width: 1.5),
          ),
          child: Row(
            children: [
              Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(color: C.primarySoft, borderRadius: BorderRadius.circular(12)),
                child: Icon(Icons.route, color: C.primary),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(isStation(mission) ? 'Expédition en gare en cours' : 'Mission en cours', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                    Text(
                      '${mission['reference']} · ${statusFr(mission['status'], station: isStation(mission))}',
                      style: const TextStyle(color: C.muted),
                    ),
                    if (isStation(mission)) Text(stationDest(mission), style: const TextStyle(color: C.muted, fontSize: 12)),
                  ],
                ),
              ),
              Text(
                'Ouvrir',
                style: TextStyle(color: C.primary, fontWeight: FontWeight.w800),
              ),
              Icon(Icons.chevron_right, color: C.primary),
            ],
          ),
        ),
      ),
    ),
  );

  List<Widget> _status(Map me) {
    final out = <Widget>[];
    if (me['suspended'] == true) {
      out.add(const Alert('Compte suspendu par la plateforme : contactez le support DoniGo.', tone: Tone.error));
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

  Widget _chip(String t, {IconData? icon, Color? bg, Color fg = C.text}) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
    decoration: BoxDecoration(color: bg ?? C.bg, borderRadius: BorderRadius.circular(20)),
    child: Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        if (icon != null) ...[Icon(icon, size: 14, color: fg), const SizedBox(width: 4)],
        Text(
          t,
          style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: fg),
        ),
      ],
    ),
  );

  Widget _offer(Map o) {
    final p = (o['parcel'] as Map?) ?? {};
    final countered = o['status'] == 'countered';
    final sec = left(o);
    final scheduled = o['mode'] == 'scheduled';
    return ProCard(
      children: [
        Row(
          children: [
            _chip(
              scheduled ? 'Réservation ${Fmt.dt(o['scheduled_at'])}' : 'Immédiat',
              icon: scheduled ? Icons.event : Icons.flash_on,
              bg: scheduled ? C.infoSoft : C.primarySoft,
              fg: scheduled ? C.info : C.primaryDark,
            ),
            if (isStation(o)) ...[
              const SizedBox(width: 6),
              Flexible(
                child: _chip('Expédition en gare', icon: Icons.directions_bus_outlined, bg: C.warnSoft, fg: C.warn),
              ),
            ],
            const Spacer(),
            Semantics(
              liveRegion: true,
              child: _chip(
                sec > 0 ? '${sec ~/ 60}:${(sec % 60).toString().padLeft(2, '0')}' : 'Expirée',
                icon: Icons.timer_outlined,
                bg: sec < 15 ? C.errorSoft : C.bg,
                fg: sec < 15 ? C.error : C.muted,
              ),
            ),
          ],
        ),
        if (isStation(o))
          Padding(
            padding: const EdgeInsets.only(top: 10),
            child: Text(
              '$stationTitle · ${stationDest(o)}',
              key: const Key('station-title'),
              style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15),
            ),
          ),
        const SizedBox(height: 14),
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Expanded(
              child: RouteStops(dense: true, fromCaption: pickupCaption(o), from: '${o['pickup_commune'] ?? '—'}', toCaption: dropoffCaption(o), to: '${o['dropoff_commune'] ?? '—'}'),
            ),
            const SizedBox(width: 10),
            Column(
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                Text(
                  Fmt.xof(o['price_xof']),
                  style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800, color: C.primaryDark),
                ),
                const SizedBox(height: 2),
                Text('Vous recevez', style: const TextStyle(color: C.muted, fontSize: 11)),
                Text(
                  Fmt.xof(o['net_xof']),
                  style: const TextStyle(fontWeight: FontWeight.w800, color: C.success),
                ),
              ],
            ),
          ],
        ),
        const SizedBox(height: 12),
        Wrap(
          spacing: 6,
          runSpacing: 6,
          children: [
            if (sizeLabels[p['size']] != null) _chip(sizeLabels[p['size']]!, icon: Icons.inventory_2_outlined),
            if ('${p['description'] ?? ''}'.isNotEmpty) _chip('${p['description']}'),
            if (p['fragile'] == true) _chip('Fragile', icon: Icons.warning_amber_rounded, bg: C.warnSoft, fg: C.warn),
            if (p['weight_g'] != null) _chip('${((p['weight_g'] as num) / 1000).toStringAsFixed(1).replaceAll('.', ',')} kg'),
            if (o['group'] == null) _chip(payLabels[o['payment_mode']] ?? '${o['payment_mode']}', icon: Icons.payments_outlined),
          ],
        ),
        if (groupNote(o) != null)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Alert(groupNote(o)!, tone: Tone.info),
          ),
        if (stationNote(o) != null)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Alert(stationNote(o)!, tone: Tone.info),
          ),
        if (articleNote(o) != null)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Alert(articleNote(o)!, key: const Key('offer-article'), tone: Tone.warn),
          ),
        const SizedBox(height: 6),
        Text('Commission plateforme ${'${o['commission_pct']}'.replaceAll('.', ',')} %', style: const TextStyle(color: C.muted, fontSize: 12)),
        const SizedBox(height: 12),
        if (countered)
          Alert('Contre-offre de ${Fmt.xof(o['counter_price_xof'])} envoyée : en attente de la réponse de l’expéditeur.', tone: Tone.info)
        else ...[
          Btn('Accepter', cfg: 'offer_accept', kind: K.g, icon: Icons.check, onPressed: sec > 0 ? () => accept(o) : null),
          if (AppConfig.on('counter_offer', context)) ...[
            const SizedBox(height: 10),
            Btn('Proposer un autre prix', cfg: 'offer_counter', kind: K.o, icon: Icons.sell_outlined, onPressed: sec > 0 ? () => counter(o) : null),
          ],
          Center(
            child: Btn('Refuser', cfg: 'offer_decline', kind: K.t, full: false, small: true, onPressed: sec > 0 ? () => respond(o, 'decline') : null),
          ),
        ],
      ],
    );
  }
}

String statusFr(dynamic s, {bool station = false}) =>
    (station
        ? const {'EN_ROUTE_DROPOFF': 'En route vers la gare', 'ARRIVED_DROPOFF': 'Arrivé à la gare', 'COLLECTED': 'Colis collecté (à déposer en gare)', 'DELIVERED': 'Déposé en gare'}[s]
        : null) ??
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
      // événements sans changement de statut
      'fare_requested': 'Nouveau montant demandé par la compagnie',
      'fare_adjusted': 'Nouveau montant confirmé',
      'fare_refused': 'Nouveau montant refusé',
      'station_picked_up': 'Colis récupéré en gare',
      'return_price_proposed': 'Prix du retour proposé',
      'return_price_accepted': 'Prix du retour accepté',
      'return_price_refused': 'Prix du retour refusé',
    }[s] ??
    '$s';
