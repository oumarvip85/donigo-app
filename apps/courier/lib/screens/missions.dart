import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'home.dart';
import '../core/geo.dart';
import 'guidance.dart';

/// Missions : en cours (dont réservations à venir) et historique.
class MissionsScreen extends StatefulWidget {
  const MissionsScreen({super.key});
  @override
  State<MissionsScreen> createState() => _MissionsScreenState();
}

class _MissionsScreenState extends State<MissionsScreen> {
  String scope = 'active';
  int page = 1;
  Key k = UniqueKey();

  void _go(int p) => setState(() {
    page = p;
    k = UniqueKey();
  });

  Widget _row(Map m) {
    final st = '${m['status']}';
    final done = st == 'DELIVERED';
    return ProCard(
      onTap: () => context.push('/missions/${m['id']}'),
      padding: const EdgeInsets.all(14),
      children: [
        Row(
          children: [
            Pill(statusFr(st), tone: shipmentTone(st)),
            const Spacer(),
            Text(
              Fmt.xof(m['price_xof']),
              style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16, color: done ? C.success : C.primaryDark),
            ),
          ],
        ),
        const SizedBox(height: 12),
        RouteStops(dense: true, from: '${m['pickup_commune'] ?? '—'}', to: '${m['dropoff_commune'] ?? '—'}'),
        const Divider(height: 20),
        Row(
          children: [
            const Icon(Icons.tag, size: 14, color: C.muted),
            const SizedBox(width: 4),
            Text(
              '${m['reference']}',
              style: const TextStyle(color: C.muted, fontSize: 12, fontWeight: FontWeight.w600),
            ),
            const Spacer(),
            Icon(m['scheduled_at'] != null ? Icons.event : Icons.schedule, size: 14, color: C.muted),
            const SizedBox(width: 4),
            Text(m['scheduled_at'] != null ? 'Réservée ${Fmt.dt(m['scheduled_at'])}' : Fmt.dt(m['updated_at']), style: const TextStyle(color: C.muted, fontSize: 12)),
            const Icon(Icons.chevron_right, color: C.muted, size: 18),
          ],
        ),
      ],
    );
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Mes missions', style: TextStyle(fontWeight: FontWeight.w800)),
    ),
    body: Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
          child: PillTabs(
            tabs: const {'active': 'En cours', 'history': 'Historique'},
            value: scope,
            onChanged: (v) => setState(() {
              scope = v;
              page = 1;
              k = UniqueKey();
            }),
          ),
        ),
        Expanded(
          child: Loader(
            key: k,
            refreshPath: '/missions',
            load: () => context.session.api.get('/courier/missions', {'scope': scope, 'page': page}),
            builder: (c, d, reload) {
              final rows = (d['data'] as List?) ?? [];
              final meta = (d['meta'] as Map?) ?? {};
              if (rows.isEmpty) {
                return ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    ProCard(
                      children: [
                        Empty(
                          title: scope == 'active' ? 'Aucune mission en cours' : 'Aucune mission terminée',
                          text: scope == 'active' ? 'Passez en ligne depuis l’accueil pour recevoir des demandes. Les réservations à venir apparaissent aussi ici.' : null,
                          icon: Icons.route_outlined,
                        ),
                      ],
                    ),
                  ],
                );
              }
              return PageBody(
                children: [
                  for (final m in rows) _row(m as Map),
                  if ((meta['last_page'] ?? 1) > 1)
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Btn('Précédent', kind: K.o, full: false, small: true, onPressed: page > 1 ? () => _go(page - 1) : null),
                        Text('Page $page / ${meta['last_page']}'),
                        Btn('Suivant', kind: K.o, full: false, small: true, onPressed: page < (meta['last_page'] as int) ? () => _go(page + 1) : null),
                      ],
                    ),
                ],
              );
            },
          ),
        ),
      ],
    ),
  );
}

const actionLabels = {
  'start_pickup': ('Je suis en route', Icons.directions_bike),
  'arrive_pickup': ('Je suis au point de collecte', Icons.place),
  'collect': ('Colis récupéré (code + photo)', Icons.inventory_2),
  'start_dropoff': ('Je pars livrer', Icons.local_shipping),
  'arrive_dropoff': ('Je suis à destination', Icons.flag),
  'deliver': ('Colis livré (photo)', Icons.check_circle),
  'fail_attempt': ('Livraison impossible', Icons.report_problem),
  'start_return': ('Je rapporte le colis', Icons.undo),
};

/// Détail d'une mission : adresses, contacts, navigation, encaissement, étapes.
class MissionScreen extends StatefulWidget {
  const MissionScreen({super.key, required this.id});
  final String id;
  @override
  State<MissionScreen> createState() => _MissionScreenState();
}

class _MissionScreenState extends State<MissionScreen> {
  final key = GlobalKey<LoaderState>();
  String? busy;

  Future<void> open(String url) async {
    if (!await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication) && mounted) {
      toast(context, 'Impossible d’ouvrir le lien.', error: true);
    }
  }

  /// Dernière mission chargée (pour les actions demandées depuis la navigation).
  Map? current;
  bool guiding = false;

  /// « Suivre l'itinéraire » : Google Maps (application normale), guidage pas à pas vers le point de l'étape en cours :
  /// expéditeur pour la collecte (et le retour), destinataire pour la livraison. Le suivi GPS de mission continue en arrière-plan.
  Future<void> guide() async {
    final m = current;
    if (m == null) return;
    final leg = legOf('${m['status']}');
    final p = (m[leg == NavLeg.dropoff ? 'dropoff' : 'pickup'] as Map?) ?? const {};
    final lat = asCoord(p['lat']), lng = asCoord(p['lng']);
    final url = p['navigation_url'];
    final links = [if (lat != null && lng != null) ...navigationLinks(lat, lng), if (url is String && url.isNotEmpty) Uri.parse(url)];
    for (final u in links) {
      try {
        if (await launchUrl(u, mode: LaunchMode.externalApplication)) return;
      } catch (_) {}
    }
    if (mounted) toast(context, 'Impossible d’ouvrir Google Maps. Installez ou activez l’application Maps.', error: true);
  }

  /// Ouverture automatique de la navigation après l'acceptation puis après la collecte (une fois par étape).
  void _autoGuide(Map m) {
    final status = '${m['status']}';
    final leg = legOf(status);
    if (m['active'] != true || leg == null || !movingStatus(status)) return;
    final k = '${widget.id}:${leg.name}';
    if (GuidanceScreen.autoOpened.add(k)) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) {
          current = m;
          guide();
        }
      });
    }
  }

  Future<void> run(Map m, String a) async {
    final api = context.session.api;
    Map<String, String> extra = {};
    XFile? photo;
    if (a == 'collect') {
      final code = await _ask('Code de collecte', 'Demandez à l’expéditeur le code à 6 chiffres affiché dans son application.', 'Code', number: true);
      if (code == null) return;
      extra['code'] = code;
      if (!mounted) return;
      photo = await _cameraPhoto('Photo du colis obligatoire', 'Photographiez le colis remis par l’expéditeur avec l’appareil photo (la galerie n’est pas acceptée).');
      if (photo == null) return;
    } else if (a == 'fail_attempt') {
      final r = await _ask('Livraison impossible', 'Indiquez le motif (destinataire absent, adresse introuvable…).', 'Motif');
      if (r == null) return;
      extra['reason'] = r;
    } else if (a == 'deliver') {
      if (((m['proof_policy'] as List?) ?? const []).contains('otp')) {
        final otp = await _ask('Code de remise', 'Demandez au destinataire le code à 6 chiffres qu’il a reçu.', 'Code de remise', number: true);
        if (otp == null) return;
        extra['otp'] = otp;
      }
      if (((m['proof_policy'] as List?) ?? ['photo']).contains('photo')) {
        if (!mounted) return;
        final src = await showModalBottomSheet<ImageSource>(
          context: context,
          builder: (c) => SafeArea(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                const ListTile(
                  title: Text('Photo de remise obligatoire', style: TextStyle(fontWeight: FontWeight.w700)),
                ),
                ListTile(leading: const Icon(Icons.photo_camera), title: const Text('Prendre une photo'), onTap: () => Navigator.pop(c, ImageSource.camera)),
                ListTile(leading: const Icon(Icons.photo_library), title: const Text('Choisir une photo'), onTap: () => Navigator.pop(c, ImageSource.gallery)),
              ],
            ),
          ),
        );
        if (src == null) return;
        photo = await ImagePicker().pickImage(source: src, maxWidth: 1600, imageQuality: 80);
        if (photo == null) return;
      }
      if (((m['cod_amount_xof'] ?? 0) as num) > 0) {
        if (!mounted) return;
        final ok = await confirm(context, title: 'Encaissement', body: 'Confirmez avoir encaissé ${Fmt.xof(m['cod_amount_xof'])} en espèces auprès du destinataire.', ok: 'Encaissé', danger: false);
        if (!ok) return;
        extra['cod_collected_xof'] = '${m['cod_amount_xof']}';
        extra['cod_method'] = 'cash';
      }
    }
    final cash = m['payment_status'] != 'paid' && ((a == 'collect' && m['payment_mode'] == 'cash_pickup') || (a == 'deliver' && m['payment_mode'] == 'cash_delivery'));
    if (cash) {
      if (!mounted) return;
      final ok = await confirm(
        context,
        title: 'Paiement de la course',
        body: 'Confirmez avoir reçu ${Fmt.xof(m['price_xof'])} en espèces ${a == 'collect' ? 'de l’expéditeur' : 'à la livraison'}.',
        ok: 'Montant reçu',
        danger: false,
      );
      if (!ok) return;
    }
    if (!mounted) return;
    setState(() => busy = a);
    final r = await act(context, () async {
      final ph = photo;
      if (ph != null) {
        final bytes = await ph.readAsBytes();
        final base = a == 'collect' ? 'colis' : 'remise';
        final name = ph.name.toLowerCase().endsWith('.png') ? '$base.png' : '$base.jpg';
        return api.multipart('/courier/missions/${widget.id}/actions', {'action': a, ...extra}, [UploadFile('photo', name, bytes)]);
      }
      return api.post('/courier/missions/${widget.id}/actions', {'action': a, ...extra});
    }, success: a == 'deliver' ? 'Livraison confirmée. Bravo !' : 'Étape enregistrée.');
    if (mounted) setState(() => busy = null);
    if (r != null) {
      key.currentState?.reload();
      if (mounted) context.session.reload().catchError((_) {});
    }
  }

  /// Photo prise uniquement avec l'appareil photo du téléphone (aucun accès à la galerie).
  Future<XFile?> _cameraPhoto(String title, String text) async {
    final go = await showDialog<bool>(
      context: context,
      builder: (d) => AlertDialog(
        icon: const Icon(Icons.photo_camera_outlined, color: C.primary, size: 32),
        title: Text(title),
        content: Text(text),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d), child: const Text('Annuler')),
          FilledButton.icon(onPressed: () => Navigator.pop(d, true), icon: const Icon(Icons.photo_camera), label: const Text('Prendre la photo')),
        ],
      ),
    );
    if (go != true) return null;
    try {
      return await ImagePicker().pickImage(source: ImageSource.camera, preferredCameraDevice: CameraDevice.rear, maxWidth: 1600, imageQuality: 80);
    } catch (_) {
      if (mounted) toast(context, 'Appareil photo indisponible : autorisez l’accès à la caméra dans les réglages du téléphone.', error: true);
      return null;
    }
  }

  Future<String?> _ask(String title, String text, String label, {bool number = false}) {
    final c = TextEditingController();
    return showDialog<String>(
      context: context,
      builder: (d) => AlertDialog(
        title: Text(title),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(text),
            const SizedBox(height: 12),
            Field(label, controller: c, keyboard: number ? TextInputType.number : null, formatters: number ? [FilteringTextInputFormatter.digitsOnly] : null),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d), child: const Text('Annuler')),
          FilledButton(onPressed: () => c.text.trim().isEmpty ? null : Navigator.pop(d, c.text.trim()), child: const Text('Valider')),
        ],
      ),
    );
  }

  Widget _place(bool pickup, Map p, bool active, String? status) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: 36,
            height: 36,
            decoration: BoxDecoration(color: pickup ? C.primarySoft : C.successSoft, borderRadius: BorderRadius.circular(10)),
            child: Icon(pickup ? Icons.inventory_2_outlined : Icons.location_on_outlined, color: pickup ? C.primary : C.success, size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  pickup ? 'Collecte' : 'Livraison',
                  style: const TextStyle(color: C.muted, fontSize: 12, fontWeight: FontWeight.w600),
                ),
                Text('${p['label'] ?? '—'}', style: const TextStyle(fontWeight: FontWeight.w700)),
                if ('${p['commune'] ?? ''}'.isNotEmpty) Text('${p['commune']}', style: const TextStyle(color: C.muted)),
                if (p['notes'] != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 4),
                    child: Text('Indications : ${p['notes']}', style: const TextStyle(fontSize: 13)),
                  ),
                if (p['contact'] != null || p['phone'] != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 4),
                    child: Row(
                      children: [
                        const Icon(Icons.person_outline, size: 15, color: C.muted),
                        const SizedBox(width: 4),
                        Expanded(
                          child: Text([p['contact'], if (p['phone'] != null) fmtPhone(p['phone'])].whereType<Object>().join(' · '), style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
                        ),
                      ],
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
      if (active) ...[
        const SizedBox(height: 10),
        Row(
          children: [
            Expanded(
              child: routeOpen(status, pickup)
                  ? Btn('Suivre l’itinéraire', icon: Icons.navigation_outlined, small: true, onPressed: guide)
                  : Semantics(
                      label: pickup ? 'Itinéraire de collecte verrouillé : colis déjà collecté' : 'Itinéraire de livraison verrouillé jusqu’à la collecte',
                      excludeSemantics: true,
                      child: Btn(pickup ? 'Collecte terminée' : 'Après la collecte', icon: Icons.lock_outline, kind: K.o, small: true),
                    ),
            ),
            if (p['phone'] != null) ...[
              const SizedBox(width: 10),
              Expanded(
                child: Btn('Appeler', icon: Icons.call_outlined, kind: K.o, small: true, onPressed: () => open('tel:${p['phone']}')),
              ),
            ],
          ],
        ),
      ],
    ],
  );

  Widget _hero(Map m, num net) {
    final st = '${m['status']}';
    final idx = stepOf(st);
    final pk = (m['pickup'] as Map?) ?? {}, dr = (m['dropoff'] as Map?) ?? {};
    return HeroBanner(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
            decoration: BoxDecoration(color: Colors.white.withValues(alpha: .18), borderRadius: BorderRadius.circular(20)),
            child: Text(statusFr(st), style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w800)),
          ),
          const SizedBox(height: 10),
          Text('${pk['commune'] ?? '—'} → ${dr['commune'] ?? '—'}', style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
          if (idx != null) ...[const SizedBox(height: 16), StepBar(idx, onPink: true)],
          const SizedBox(height: 16),
          Row(
            children: [
              Expanded(child: PinkStat('Vous gagnez', Fmt.xof(net))),
              const SizedBox(width: 10),
              Expanded(child: PinkStat('Prix convenu', Fmt.xof(m['price_xof']))),
            ],
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      titleSpacing: 0,
      title: const Text('Détails de la mission', style: TextStyle(fontWeight: FontWeight.w800)),
      leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/missions')),
    ),
    body: Loader(
      key: key,
      load: () => context.session.api.get('/courier/missions/${widget.id}'),
      builder: (c, d, reload) {
        final m = d['data'] as Map;
        current = m;
        _autoGuide(m);
        final active = m['active'] == true;
        final acts = ((m['actions'] as List?) ?? []).cast<String>();
        final parcel = (m['parcel'] as Map?) ?? {};
        final pay = m['payment_mode'];
        final net = (m['price_xof'] as num) - ((m['commission_xof'] ?? 0) as num);
        final paid = m['payment_status'] == 'paid';
        final ev = ((m['events'] as List?) ?? []).reversed.toList();
        return PageBody(
          bottom: active && acts.isNotEmpty
              ? Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    for (final a in acts)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 6),
                        child: Btn(
                          actionLabels[a]?.$1 ?? a,
                          icon: actionLabels[a]?.$2,
                          kind: a == 'fail_attempt' ? K.o : (a == 'deliver' ? K.g : K.p),
                          loading: busy == a,
                          onPressed: busy == null ? () => run(m, a) : null,
                        ),
                      ),
                  ],
                )
              : null,
          children: [
            Padding(
              padding: const EdgeInsets.only(bottom: 10),
              child: Text(
                'Référence ${m['reference']}',
                style: const TextStyle(color: C.muted, fontWeight: FontWeight.w600),
              ),
            ),
            _hero(m, net),
            if (m['scheduled_at'] != null) Alert('Réservation : collecte prévue le ${Fmt.dt(m['scheduled_at'])}.'),
            if (pay == 'cash_pickup' && !paid) Alert('Encaissez ${Fmt.xof(m['price_xof'])} en espèces auprès de l’expéditeur à la collecte.', tone: Tone.warn),
            if (pay == 'cash_delivery' && !paid) Alert('Encaissez ${Fmt.xof(m['price_xof'])} en espèces à la livraison.', tone: Tone.warn),
            if (((m['cod_amount_xof'] ?? 0) as num) > 0) Alert('Contre-remboursement : encaissez ${Fmt.xof(m['cod_amount_xof'])} auprès du destinataire.', tone: Tone.warn),
            ProCard(
              title: 'Itinéraire',
              icon: Icons.route,
              children: [_place(true, (m['pickup'] as Map?) ?? {}, active, '${m['status']}'), const Divider(height: 28), _place(false, (m['dropoff'] as Map?) ?? {}, active, '${m['status']}')],
            ),
            ProCard(
              title: 'Colis et paiement',
              icon: Icons.inventory_2_outlined,
              children: [
                infoRows([
                  (
                    Icons.inventory_2_outlined,
                    'Colis',
                    [sizeLabels[parcel['size']] ?? parcel['size'], parcel['description'], if (parcel['fragile'] == true) 'Fragile'].where((x) => x != null).join(' · '),
                  ),
                  (Icons.sell_outlined, 'Prix convenu', Fmt.xof(m['price_xof'])),
                  (Icons.percent, 'Commission', Fmt.xof(m['commission_xof'])),
                  (
                    Icons.account_balance_wallet_outlined,
                    'Vous gagnez',
                    Text(
                      Fmt.xof(net),
                      style: const TextStyle(fontWeight: FontWeight.w800, color: C.success),
                    ),
                  ),
                  (Icons.payments_outlined, 'Paiement', payLabels[pay] ?? '${pay ?? '—'}'),
                  (Icons.verified_outlined, 'Statut', Pill(paid ? 'Encaissé' : 'À encaisser', tone: paid ? Tone.success : Tone.warn)),
                ]),
              ],
            ),
            if (ev.isNotEmpty)
              ProCard(
                title: 'Historique',
                icon: Icons.history,
                children: [
                  Timeline([
                    for (final e in ev) (statusFr(e['to_status'] ?? e['type']), [Fmt.dt(e['occurred_at']), e['note']].where((x) => x != null).join(' · ')),
                  ], finished: m['status'] == 'DELIVERED'),
                ],
              ),
          ],
        );
      },
    ),
  );
}

/// Étape de la course : seul l'itinéraire de l'étape en cours est ouvert (collecte avant, livraison après la collecte ; retour vers l'expéditeur).
bool routeOpen(String? status, bool pickup) {
  const before = ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'RETURN_PENDING', 'RETURNING'];
  const after = ['COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'FAILED_ATTEMPT', 'RESCHEDULED'];
  return pickup ? before.contains(status) : after.contains(status);
}

/// Liens de navigation vers (lat, lng), du plus direct au plus général :
/// 1. Google Maps en guidage pas à pas ; 2. itinéraire Google Maps (application ou navigateur).
List<Uri> navigationLinks(double lat, double lng) => [
  Uri.parse('google.navigation:q=$lat,$lng&mode=d'),
  Uri.https('www.google.com', '/maps/dir/', {'api': '1', 'destination': '$lat,$lng', 'travelmode': 'driving', 'dir_action': 'navigate'}),
];
