import 'dart:async';

import 'package:flutter/services.dart';
import 'package:geolocator/geolocator.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

const _reqStatus = {
  'searching': ('Recherche d’un livreur', Tone.warn),
  'matched': ('Livreur trouvé', Tone.success),
  'expired': ('Aucun livreur trouvé', Tone.neutral),
  'cancelled': ('Annulée', Tone.error),
};
const _shipStatus = {
  'ASSIGNED': 'Livreur attribué',
  'EN_ROUTE_PICKUP': 'Livreur en route vers vous',
  'ARRIVED_PICKUP': 'Livreur arrivé au point de collecte',
  'COLLECTED': 'Colis collecté',
  'EN_ROUTE_DROPOFF': 'En route vers le destinataire',
  'ARRIVED_DROPOFF': 'Livreur arrivé chez le destinataire',
  'DELIVERED': 'Livré',
  'FAILED_ATTEMPT': 'Tentative échouée',
  'CANCELLED': 'Annulée',
};
const _veh = {'foot': 'À pied', 'bike': 'Vélo', 'moto': 'Moto', 'car': 'Voiture', 'van': 'Camionnette'};
const _pay = {'cash_pickup': 'Espèces à la collecte', 'cash_delivery': 'Espèces à la livraison', 'prepaid': 'Payé en ligne'};

String _dist(num? m) => m == null ? '—' : (m < 1000 ? '${m.round()} m' : '${(m / 1000).toStringAsFixed(1).replaceAll('.', ',')} km');

Future<void> _open(BuildContext context, String url) async {
  if (!await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication) && context.mounted) {
    toast(context, 'Impossible d’ouvrir le lien.', error: true);
  }
}

/// Accueil expéditeur : envoyer un colis avec un livreur proche, suivre ses demandes.
class SenderHomeScreen extends StatelessWidget {
  const SenderHomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final personal = s.stage.name == 'personal';
    return Scaffold(
      appBar: AppBar(
        title: Text(personal ? 'Bonjour ${s.user['first_name'] ?? s.user['name'] ?? ''}' : 'Livreur à la demande'),
        leading: personal ? null : IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/aujourdhui')),
        actions: [
          if (personal)
            PopupMenuButton<String>(
              tooltip: 'Menu du compte',
              onSelected: (v) async {
                if (v == 'pro') context.go('/inscription');
                if (v == 'out') await s.logout();
              },
              itemBuilder: (c) => const [
                PopupMenuItem(value: 'pro', child: Text('Ouvrir un compte professionnel')),
                PopupMenuItem(value: 'out', child: Text('Se déconnecter')),
              ],
            ),
        ],
      ),
      body: Loader(
        refreshPath: '/expedier',
        load: () async {
          final r = await Future.wait([s.api.get('/sender/config'), s.api.get('/sender/requests')]);
          return {'config': (r[0] as Map)['data'], 'requests': (r[1] as Map)['data']};
        },
        builder: (c, d, reload) {
          final cfg = d['config'] as Map;
          final rows = d['requests'] as List;
          return PageBody(
            children: [
              Container(
                margin: const EdgeInsets.only(bottom: 12),
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(gradient: const LinearGradient(colors: [C.plum, C.heroEnd]), borderRadius: BorderRadius.circular(12)),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text('Envoyer un colis', style: TextStyle(color: Colors.white, fontSize: 20, fontWeight: FontWeight.w800)),
                    const SizedBox(height: 4),
                    const Text(
                      'Proposez votre prix : les livreurs disponibles les plus proches reçoivent la demande, acceptent ou proposent un autre prix.',
                      style: TextStyle(color: Colors.white),
                    ),
                    const SizedBox(height: 12),
                    if (cfg['open'] == true)
                      Btn('Nouvelle demande', icon: Icons.add, onPressed: () => context.push('/demandes/nouvelle'))
                    else
                      const Alert('Service de livreurs à la demande pas encore ouvert. Revenez bientôt.', tone: Tone.info),
                  ],
                ),
              ),
              if (personal)
                Box(
                  onTap: () => context.go('/inscription'),
                  child: const ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: Icon(Icons.storefront_outlined),
                    title: Text('Vous êtes une entreprise ?'),
                    subtitle: Text('Ouvrez un compte professionnel : envois en lot, factures, transporteurs partenaires.'),
                    trailing: Icon(Icons.chevron_right),
                  ),
                ),
              const H('Mes demandes'),
              if (rows.isEmpty) const Empty(title: 'Aucune demande', text: 'Vos envois apparaîtront ici avec leur suivi.', icon: Icons.local_shipping_outlined),
              for (final r in rows)
                Box(
                  onTap: () => context.push('/demandes/${r['id']}'),
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text('${r['route']}'.replaceAll('→', '–'), style: const TextStyle(fontWeight: FontWeight.w700)),
                            Text(
                              '${r['reference']} · ${r['scheduled_at'] != null ? 'Prévue ${Fmt.dt(r['scheduled_at'])}' : Fmt.dt(r['created_at'])}',
                              style: const TextStyle(color: C.muted, fontSize: 13),
                            ),
                            const SizedBox(height: 6),
                            r['shipment_status'] != null
                                ? Pill(_shipStatus[r['shipment_status']] ?? '${r['shipment_status']}', tone: shipmentTone('${r['shipment_status']}'))
                                : Pill(_reqStatus[r['status']]?.$1 ?? '${r['status']}', tone: _reqStatus[r['status']]?.$2 ?? Tone.neutral),
                          ],
                        ),
                      ),
                      Text(Fmt.xof(r['price_xof']), style: const TextStyle(fontWeight: FontWeight.w700)),
                      const Icon(Icons.chevron_right),
                    ],
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}

/// Nouvelle demande : collecte (position GPS), livraison, colis, moment, prix proposé, paiement.
class NewRequestScreen extends StatefulWidget {
  const NewRequestScreen({super.key});
  @override
  State<NewRequestScreen> createState() => _NewRequestScreenState();
}

class _NewRequestScreenState extends State<NewRequestScreen> {
  final c = {
    for (final k in ['pickup_label', 'pickup_commune', 'pickup_contact', 'pickup_phone', 'pickup_notes', 'dropoff_label', 'dropoff_commune', 'recipient_name', 'recipient_phone', 'dropoff_notes', 'parcel_description', 'weight', 'price'])
      k: TextEditingController(),
  };
  Map? cfg;
  Object? loadErr;
  String size = 'small', pay = 'cash_delivery';
  bool fragile = false, later = false, busy = false, locating = false;
  double? lat, lng;
  int? accuracy;
  DateTime? when;
  Map<String, String> fields = {};
  String? err;

  @override
  void initState() {
    super.initState();
    final u = context.session.user;
    c['pickup_contact']!.text = '${u['name'] ?? ''}';
    c['pickup_phone']!.text = '${u['phone'] ?? '+225'}';
    c['recipient_phone']!.text = '+225';
    load();
  }

  Future<void> load() async {
    try {
      final r = await context.session.api.get('/sender/config') as Map;
      setState(() {
        cfg = r['data'] as Map;
        loadErr = null;
      });
    } catch (e) {
      setState(() => loadErr = e);
    }
  }

  Future<void> locate() async {
    setState(() => locating = true);
    try {
      if (!await Geolocator.isLocationServiceEnabled()) throw 'Localisation désactivée : activez le GPS.';
      var p = await Geolocator.checkPermission();
      if (p == LocationPermission.denied) p = await Geolocator.requestPermission();
      if (p == LocationPermission.denied || p == LocationPermission.deniedForever) throw 'Autorisez l’accès à votre position.';
      final pos = await Geolocator.getCurrentPosition(locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 20)));
      setState(() {
        lat = pos.latitude;
        lng = pos.longitude;
        accuracy = pos.accuracy.round();
      });
    } catch (e) {
      if (mounted) toast(context, e is String ? e : 'Position introuvable : réessayez.', error: true);
    } finally {
      if (mounted) setState(() => locating = false);
    }
  }

  Future<void> pickWhen() async {
    final min = DateTime.now().add(Duration(minutes: ((cfg?['booking_min_minutes'] ?? 60) as num).toInt()));
    final d = await showDatePicker(context: context, firstDate: DateTime(min.year, min.month, min.day), lastDate: DateTime.now().add(const Duration(days: 30)), initialDate: when ?? min);
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(when ?? min));
    if (t == null) return;
    setState(() => when = DateTime(d.year, d.month, d.day, t.hour, t.minute));
  }

  Future<void> submit() async {
    if (later && when == null) return setState(() => err = 'Choisissez la date et l’heure de collecte.');
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    String? v(String k) => c[k]!.text.trim().isEmpty ? null : c[k]!.text.trim();
    try {
      final r = await context.session.api.post('/sender/requests', {
        'pickup_label': v('pickup_label'), 'pickup_commune': v('pickup_commune'), 'pickup_lat': lat, 'pickup_lng': lng,
        'pickup_contact': v('pickup_contact'), 'pickup_phone': c['pickup_phone']!.text.replaceAll(' ', ''), 'pickup_notes': v('pickup_notes'),
        'dropoff_label': v('dropoff_label'), 'dropoff_commune': v('dropoff_commune'), 'recipient_name': v('recipient_name'),
        'recipient_phone': c['recipient_phone']!.text.replaceAll(' ', ''), 'dropoff_notes': v('dropoff_notes'),
        'parcel_size': size, 'parcel_description': v('parcel_description'), 'fragile': fragile,
        'weight_g': v('weight') == null ? null : ((double.tryParse(v('weight')!.replaceAll(',', '.')) ?? 0) * 1000).round(),
        'proposed_price_xof': int.tryParse(c['price']!.text.replaceAll(RegExp(r'\D'), '')),
        'payment_mode': pay, 'scheduled_at': later ? when!.toUtc().toIso8601String() : null,
      }) as Map;
      if (mounted) context.pushReplacement('/demandes/${(r['data'] as Map)['id']}');
    } on ApiError catch (e) {
      setState(() {
        err = e.message;
        fields = e.fields;
      });
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Widget _section(String t) => Padding(padding: const EdgeInsets.only(top: 8), child: H(t));

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Nouvelle demande'),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/expedier')),
      ),
      body: cfg == null
          ? (loadErr != null ? ErrorView(loadErr!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
          : PageBody(
              bottom: Btn(later ? 'Réserver un livreur' : 'Trouver un livreur', loading: busy, onPressed: submit),
              children: [
                if (err != null) Alert(err!, tone: Tone.error),
                _section('Collecte'),
                Box(
                  color: lat != null ? C.successSoft : C.surface,
                  child: Row(
                    children: [
                      Icon(lat != null ? Icons.my_location : Icons.location_searching, color: lat != null ? C.success : C.muted),
                      const SizedBox(width: 10),
                      Expanded(
                        child: Text(lat != null
                            ? 'Position de collecte enregistrée (précision ${accuracy ?? '?'} m). Les livreurs les plus proches seront sollicités en premier.'
                            : 'Utilisez votre position actuelle si le colis est récupéré là où vous êtes : la recherche commence par les livreurs les plus proches.'),
                      ),
                    ],
                  ),
                ),
                Btn(lat != null ? 'Actualiser ma position' : 'Utiliser ma position actuelle', kind: K.o, icon: Icons.my_location, loading: locating, onPressed: locate),
                const SizedBox(height: 12),
                Field('Adresse de collecte', controller: c['pickup_label'], required: true, hint: 'Quartier, rue, repère', error: fields['pickup_label']),
                Field('Commune de collecte', controller: c['pickup_commune'], required: true, hint: 'Ex. Cocody', error: fields['pickup_commune']),
                Field('Contact à la collecte', controller: c['pickup_contact'], required: true, error: fields['pickup_contact']),
                Field('Téléphone à la collecte', controller: c['pickup_phone'], required: true, keyboard: TextInputType.phone, error: fields['pickup_phone']),
                Field('Indications pour le livreur (facultatif)', controller: c['pickup_notes'], error: fields['pickup_notes']),
                _section('Livraison'),
                Field('Adresse de livraison', controller: c['dropoff_label'], required: true, hint: 'Quartier, rue, repère', error: fields['dropoff_label']),
                Field('Commune de livraison', controller: c['dropoff_commune'], required: true, hint: 'Ex. Marcory', error: fields['dropoff_commune']),
                Field('Nom du destinataire', controller: c['recipient_name'], required: true, error: fields['recipient_name']),
                Field('Téléphone du destinataire', controller: c['recipient_phone'], required: true, keyboard: TextInputType.phone, error: fields['recipient_phone']),
                Field('Indications de livraison (facultatif)', controller: c['dropoff_notes'], error: fields['dropoff_notes']),
                _section('Colis'),
                Select<String>(
                  'Taille',
                  items: {for (final x in (cfg!['sizes'] as List)) '${x['value']}': '${x['label']}'},
                  value: size,
                  required: true,
                  error: fields['parcel_size'],
                  onChanged: (v) => setState(() => size = v ?? 'small'),
                ),
                Field('Contenu', controller: c['parcel_description'], required: true, hint: 'Ex. documents, vêtements', error: fields['parcel_description']),
                Field('Poids approximatif en kg (facultatif)', controller: c['weight'], keyboard: const TextInputType.numberWithOptions(decimal: true), error: fields['weight_g']),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  value: fragile,
                  activeThumbColor: C.primary,
                  onChanged: (v) => setState(() => fragile = v),
                  title: const Text('Colis fragile'),
                ),
                _section('Quand ?'),
                SegmentedButton<bool>(
                  segments: const [ButtonSegment(value: false, label: Text('Maintenant')), ButtonSegment(value: true, label: Text('Programmer'))],
                  selected: {later},
                  onSelectionChanged: (v) => setState(() => later = v.first),
                ),
                if (later) ...[
                  const SizedBox(height: 10),
                  Btn(when == null ? 'Choisir la date et l’heure' : 'Collecte le ${Fmt.dt(when!.toIso8601String())}', kind: K.o, icon: Icons.event, onPressed: pickWhen),
                  if (fields['scheduled_at'] != null) Text(fields['scheduled_at']!, style: const TextStyle(color: C.error)),
                  const Text('Un livreur réserve la course ; vous recevez une confirmation puis un rappel avant l’heure.', style: TextStyle(color: C.muted, fontSize: 13)),
                ],
                _section('Prix et paiement'),
                Field(
                  'Prix proposé (F CFA)',
                  controller: c['price'],
                  required: true,
                  keyboard: TextInputType.number,
                  formatters: [FilteringTextInputFormatter.digitsOnly],
                  help: cfg!['min_price_xof'] != null ? 'Minimum ${Fmt.xof(cfg!['min_price_xof'])}. Un livreur peut accepter ou proposer un autre prix.' : 'Un livreur peut accepter ou proposer un autre prix.',
                  error: fields['proposed_price_xof'],
                ),
                for (final m in (cfg!['payment_modes'] as List))
                  RadioListTile<String>(
                    contentPadding: EdgeInsets.zero,
                    value: '${m['value']}',
                    groupValue: pay,
                    activeColor: C.primary,
                    onChanged: m['available'] == true ? (v) => setState(() => pay = v!) : null,
                    title: Text('${m['label']}'),
                    subtitle: m['available'] == true ? null : const Text('Indisponible pour le moment'),
                  ),
                if (fields['payment_mode'] != null) Text(fields['payment_mode']!, style: const TextStyle(color: C.error)),
              ],
            ),
    );
  }
}

/// Suivi d'une demande : recherche, contre-offres, livreur attribué, code de collecte, étapes.
class RequestScreen extends StatefulWidget {
  const RequestScreen({super.key, required this.id});
  final String id;
  @override
  State<RequestScreen> createState() => _RequestScreenState();
}

class _RequestScreenState extends State<RequestScreen> {
  Map? d;
  Object? error;
  Timer? _poll;
  bool busy = false;

  @override
  void initState() {
    super.initState();
    load();
    _poll = Timer.periodic(const Duration(seconds: 5), (_) {
      final st = d?['status'];
      final ship = (d?['shipment'] as Map?)?['status'];
      if (st == 'searching' || (st == 'matched' && ship != 'DELIVERED' && ship != 'CANCELLED')) load();
    });
  }

  @override
  void dispose() {
    _poll?.cancel();
    super.dispose();
  }

  Future<void> load() async {
    try {
      final r = await context.session.api.get('/sender/requests/${widget.id}') as Map;
      if (mounted) setState(() {
        d = r['data'] as Map;
        error = null;
      });
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<void> post(String path, Map body, String ok) async {
    setState(() => busy = true);
    final r = await act(context, () => context.session.api.post('/sender/requests/${widget.id}$path', body), success: ok);
    if (r is Map && r['data'] is Map && mounted) setState(() => d = r['data'] as Map);
    await load();
    if (mounted) setState(() => busy = false);
  }

  Future<void> raise() async {
    final cur = (d!['proposed_price_xof'] as num).toInt();
    final ctl = TextEditingController(text: '${cur + 500}');
    final v = await showDialog<int>(
      context: context,
      builder: (x) => AlertDialog(
        title: Text(d!['status'] == 'expired' ? 'Relancer la recherche' : 'Augmenter le prix'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text('Prix actuel : ${Fmt.xof(cur)}. Un prix plus élevé attire davantage de livreurs.'),
            const SizedBox(height: 12),
            Field('Nouveau prix (F CFA)', controller: ctl, keyboard: TextInputType.number, formatters: [FilteringTextInputFormatter.digitsOnly]),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x), child: const Text('Annuler')),
          FilledButton(onPressed: () => Navigator.pop(x, int.tryParse(ctl.text)), child: const Text('Valider')),
        ],
      ),
    );
    if (v != null && mounted) await post('/raise', {'price_xof': v}, 'Nouveau prix proposé aux livreurs.');
  }

  Future<void> cancel() async {
    final ctl = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (x) => AlertDialog(
        title: const Text('Annuler la demande ?'),
        content: Field('Motif', controller: ctl, hint: 'Ex. plus besoin'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Retour')),
          FilledButton(style: FilledButton.styleFrom(backgroundColor: C.error), onPressed: () => Navigator.pop(x, true), child: const Text('Annuler la demande')),
        ],
      ),
    );
    if (ok == true && mounted) await post('/cancel', {'reason': ctl.text.trim()}, 'Demande annulée.');
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(d == null ? 'Demande' : '${d!['reference']}'),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/expedier')),
      ),
      body: d == null
          ? (error != null ? ErrorView(error!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
          : RefreshIndicator(color: C.primary, onRefresh: load, child: _body(d!)),
    );
  }

  Widget _body(Map d) {
    final st = d['status'];
    final s = d['shipment'] as Map?;
    final courier = d['courier'] as Map?;
    final search = d['search'] as Map?;
    final counters = (d['counters'] as List?) ?? [];
    final rs = _reqStatus[st];
    return PageBody(
      bottom: st == 'searching' || st == 'expired' || (st == 'matched' && ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'].contains(s?['status']))
          ? Row(
              children: [
                if (st != 'matched') Expanded(child: Btn(st == 'expired' ? 'Relancer' : 'Augmenter le prix', kind: K.p, loading: busy, onPressed: raise)),
                if (st != 'matched') const SizedBox(width: 10),
                Expanded(child: Btn('Annuler', kind: K.o, onPressed: busy ? null : cancel)),
              ],
            )
          : null,
      children: [
        if (error != null) Alert('$error', tone: Tone.warn),
        Row(
          children: [
            Expanded(child: Text('${d['pickup']['commune']} – ${d['dropoff']['commune']}', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800))),
            if (s != null) Pill(_shipStatus[s['status']] ?? '${s['status']}', tone: shipmentTone('${s['status']}')) else if (rs != null) Pill(rs.$1, tone: rs.$2),
          ],
        ),
        if (d['mode'] == 'scheduled') Padding(padding: const EdgeInsets.only(top: 6), child: Alert('Collecte programmée le ${Fmt.dt(d['scheduled_at'])}.')),
        const SizedBox(height: 10),
        if (st == 'searching') ...[
          Box(
            color: C.warnSoft,
            child: Row(
              children: [
                const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 3, color: C.warn)),
                const SizedBox(width: 12),
                Expanded(
                  child: Semantics(
                    liveRegion: true,
                    child: Text(
                      'Recherche en cours : ${search?['couriers_contacted'] ?? 0} livreur(s) contacté(s)${(search?['declined'] ?? 0) > 0 ? ', ${search!['declined']} refus' : ''}. Fin de la recherche à ${Fmt.time(search?['expires_at'])}.',
                    ),
                  ),
                ),
              ],
            ),
          ),
          if (counters.isNotEmpty) const H('Propositions de livreurs'),
          for (final o in counters)
            Box(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('${o['courier']['name']} propose ${Fmt.xof(o['price_xof'])}', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                  Text(
                    [
                      _veh[o['courier']['vehicle']] ?? o['courier']['vehicle'],
                      if (o['courier']['rating'] != null) 'note ${o['courier']['rating']}',
                      '${o['courier']['missions'] ?? 0} course(s)',
                      'à ${_dist(o['distance_m'])}',
                      'valable jusqu’à ${Fmt.time(o['expires_at'])}',
                    ].join(' · '),
                    style: const TextStyle(color: C.muted),
                  ),
                  const SizedBox(height: 8),
                  Btn(
                    'Accepter ${Fmt.xof(o['price_xof'])}',
                    kind: K.g,
                    loading: busy,
                    onPressed: () => post('/counters/${o['id']}/accept', {}, 'Proposition acceptée : le livreur arrive.'),
                  ),
                ],
              ),
            ),
        ],
        if (st == 'expired') const Alert('Aucun livreur n’a accepté à ce prix. Relancez avec un prix plus élevé ou réessayez plus tard.', tone: Tone.warn),
        if (st == 'cancelled') Alert('Demande annulée${d['cancel_reason'] != null ? ' : ${d['cancel_reason']}' : ''}.', tone: Tone.error),
        if (s != null && s['pickup_code'] != null)
          Box(
            color: C.primarySoft,
            child: Column(
              children: [
                const Text('Code de collecte à donner au livreur', style: TextStyle(color: C.plum)),
                const SizedBox(height: 6),
                Text('${s['pickup_code']}', semanticsLabel: 'Code ${'${s['pickup_code']}'.split('').join(' ')}', style: const TextStyle(fontSize: 32, fontWeight: FontWeight.w800, letterSpacing: 6)),
                const Text('Ne le communiquez qu’au livreur venu récupérer le colis.', style: TextStyle(color: C.muted, fontSize: 12)),
              ],
            ),
          ),
        if (courier != null)
          Box(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('Votre livreur', style: TextStyle(color: C.muted)),
                Text('${courier['name']}', style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w700)),
                Text([_veh[courier['vehicle']] ?? courier['vehicle'], if (courier['rating'] != null) 'note ${courier['rating']}'].where((x) => x != null).join(' · ')),
                if (courier['distance_to_pickup_m'] != null) Text('À ${_dist(courier['distance_to_pickup_m'])} du point de collecte'),
                if (courier['position'] != null) Text('Position mise à jour à ${Fmt.time(courier['position']['recorded_at'])}', style: const TextStyle(color: C.muted, fontSize: 12)),
                const SizedBox(height: 8),
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    if (courier['phone'] != null) Btn('Appeler', icon: Icons.call, full: false, small: true, onPressed: () => _open(context, 'tel:${courier['phone']}')),
                    if (courier['position'] != null)
                      Btn(
                        'Voir sur la carte',
                        icon: Icons.map_outlined,
                        kind: K.o,
                        full: false,
                        small: true,
                        onPressed: () => _open(context, 'https://www.google.com/maps/search/?api=1&query=${courier['position']['lat']},${courier['position']['lng']}'),
                      ),
                  ],
                ),
              ],
            ),
          ),
        Box(
          child: Column(
            children: [
              KV('Collecte', '${d['pickup']['label']}, ${d['pickup']['commune']}'),
              KV('Livraison', '${d['dropoff']['label']}, ${d['dropoff']['commune']}'),
              KV('Destinataire', '${d['dropoff']['recipient']} · ${d['dropoff']['phone']}'),
              KV('Colis', '${d['parcel']['description']}${d['parcel']['fragile'] == true ? ' · fragile' : ''}'),
              KV(d['agreed_price_xof'] != null ? 'Prix convenu' : 'Prix proposé', Fmt.xof(d['agreed_price_xof'] ?? d['proposed_price_xof']), bold: true),
              KV('Paiement', '${_pay[d['payment_mode']] ?? d['payment_mode']}${s?['payment_status'] == 'paid' ? ' · réglé' : ''}'),
            ],
          ),
        ),
        if (s != null) ...[
          const H('Suivi'),
          for (final e in ((s['events'] as List?) ?? []).reversed)
            ListTile(
              dense: true,
              contentPadding: EdgeInsets.zero,
              leading: const Icon(Icons.circle, size: 10, color: C.primary),
              title: Text(_shipStatus[e['to_status']] ?? '${e['to_status'] ?? e['type']}'),
              subtitle: Text(Fmt.dt(e['occurred_at'])),
            ),
        ],
      ],
    );
  }
}
