import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'home.dart';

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

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Missions')),
    body: Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
          child: SegmentedButton<String>(
            segments: const [
              ButtonSegment(value: 'active', label: Text('En cours et réservées')),
              ButtonSegment(value: 'history', label: Text('Historique')),
            ],
            selected: {scope},
            onSelectionChanged: (v) => setState(() {
              scope = v.first;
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
                  children: [
                    Empty(
                      title: scope == 'active' ? 'Aucune mission en cours' : 'Aucune mission terminée',
                      text: scope == 'active' ? 'Passez en ligne depuis l’accueil pour recevoir des demandes.' : null,
                      icon: Icons.route_outlined,
                    ),
                  ],
                );
              }
              return PageBody(
                children: [
                  for (final m in rows)
                    Box(
                      onTap: () => context.push('/missions/${m['id']}'),
                      child: Row(
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text('${m['pickup_commune'] ?? '—'} – ${m['dropoff_commune'] ?? '—'}', style: const TextStyle(fontWeight: FontWeight.w700)),
                                const SizedBox(height: 4),
                                Text(
                                  '${m['reference']} · ${m['scheduled_at'] != null ? 'Réservée ${Fmt.dt(m['scheduled_at'])}' : Fmt.dt(m['updated_at'])}',
                                  style: const TextStyle(color: C.muted, fontSize: 13),
                                ),
                                const SizedBox(height: 6),
                                Pill(statusFr(m['status']), tone: shipmentTone('${m['status']}')),
                              ],
                            ),
                          ),
                          Text(Fmt.xof(m['price_xof']), style: const TextStyle(fontWeight: FontWeight.w700)),
                          const Icon(Icons.chevron_right),
                        ],
                      ),
                    ),
                  if ((meta['last_page'] ?? 1) > 1)
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Btn('Précédent', kind: K.o, full: false, small: true, onPressed: page > 1 ? () => setState(() { page--; k = UniqueKey(); }) : null),
                        Text('Page $page / ${meta['last_page']}'),
                        Btn('Suivant', kind: K.o, full: false, small: true, onPressed: page < (meta['last_page'] as int) ? () => setState(() { page++; k = UniqueKey(); }) : null),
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
  'start_pickup': ('Je pars vers la collecte', Icons.directions_bike),
  'arrive_pickup': ('Je suis au point de collecte', Icons.place),
  'collect': ('Colis récupéré (code)', Icons.inventory_2),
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

  Future<void> run(Map m, String a) async {
    final api = context.session.api;
    Map<String, String> extra = {};
    XFile? photo;
    if (a == 'collect') {
      final code = await _ask('Code de collecte', 'Demandez à l’expéditeur le code à 6 chiffres affiché dans son application.', 'Code', number: true);
      if (code == null) return;
      extra['code'] = code;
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
                const ListTile(title: Text('Photo de remise obligatoire', style: TextStyle(fontWeight: FontWeight.w700))),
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
      final ok = await confirm(context, title: 'Paiement de la course', body: 'Confirmez avoir reçu ${Fmt.xof(m['price_xof'])} en espèces ${a == 'collect' ? 'de l’expéditeur' : 'à la livraison'}.', ok: 'Montant reçu', danger: false);
      if (!ok) return;
    }
    if (!mounted) return;
    setState(() => busy = a);
    final r = await act(
      context,
      () async {
        final ph = photo;
        if (ph != null) {
          final bytes = await ph.readAsBytes();
          final name = ph.name.toLowerCase().endsWith('.png') ? 'remise.png' : 'remise.jpg';
          return api.multipart('/courier/missions/${widget.id}/actions', {'action': a, ...extra}, [UploadFile('photo', name, bytes)]);
        }
        return api.post('/courier/missions/${widget.id}/actions', {'action': a, ...extra});
      },
      success: a == 'deliver' ? 'Livraison confirmée. Bravo !' : 'Étape enregistrée.',
    );
    if (mounted) setState(() => busy = null);
    if (r != null) {
      key.currentState?.reload();
      if (mounted) context.session.reload().catchError((_) {});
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

  Widget _place(String title, Map p, bool active) => Box(
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(title, style: const TextStyle(color: C.muted, fontSize: 13)),
        const SizedBox(height: 4),
        Text('${p['label'] ?? '—'}', style: const TextStyle(fontWeight: FontWeight.w700)),
        Text('${p['commune'] ?? ''}', style: const TextStyle(color: C.muted)),
        if (p['notes'] != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text('Indications : ${p['notes']}')),
        if (p['contact'] != null || p['phone'] != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text([p['contact'], p['phone']].whereType<Object>().join(' · '))),
        if (active) ...[
          const SizedBox(height: 10),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              Btn('Itinéraire', icon: Icons.navigation, full: false, small: true, onPressed: () => open('${p['navigation_url']}')),
              if (p['phone'] != null) Btn('Appeler', icon: Icons.call, kind: K.o, full: false, small: true, onPressed: () => open('tel:${p['phone']}')),
            ],
          ),
        ],
      ],
    ),
  );

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Mission'),
      leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/missions')),
    ),
    body: Loader(
      key: key,
      load: () => context.session.api.get('/courier/missions/${widget.id}'),
      builder: (c, d, reload) {
        final m = d['data'] as Map;
        final active = m['active'] == true;
        final acts = ((m['actions'] as List?) ?? []).cast<String>();
        final parcel = (m['parcel'] as Map?) ?? {};
        final pay = m['payment_mode'];
        final net = (m['price_xof'] as num) - ((m['commission_xof'] ?? 0) as num);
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
            Row(
              children: [
                Expanded(child: Text('${m['reference']}', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800))),
                Pill(statusFr(m['status']), tone: shipmentTone('${m['status']}')),
              ],
            ),
            if (m['scheduled_at'] != null) Padding(padding: const EdgeInsets.only(top: 6), child: Alert('Réservation : collecte prévue le ${Fmt.dt(m['scheduled_at'])}.')),
            const SizedBox(height: 12),
            if (pay == 'cash_pickup' && m['payment_status'] != 'paid')
              Alert('Encaissez ${Fmt.xof(m['price_xof'])} en espèces auprès de l’expéditeur à la collecte.', tone: Tone.warn),
            if (pay == 'cash_delivery' && m['payment_status'] != 'paid')
              Alert('Encaissez ${Fmt.xof(m['price_xof'])} en espèces à la livraison.', tone: Tone.warn),
            _place('Collecte', (m['pickup'] as Map?) ?? {}, active),
            _place('Livraison', (m['dropoff'] as Map?) ?? {}, active),
            Box(
              child: Column(
                children: [
                  KV('Colis', [sizeLabels[parcel['size']] ?? parcel['size'], parcel['description'], if (parcel['fragile'] == true) 'Fragile'].where((x) => x != null).join(' · ')),
                  KV('Prix convenu', Fmt.xof(m['price_xof']), bold: true),
                  KV('Commission', Fmt.xof(m['commission_xof'])),
                  KV('Vous gagnez', Fmt.xof(net), bold: true),
                  KV('Paiement', '${payLabels[pay] ?? pay ?? '—'}${m['payment_status'] == 'paid' ? ' · encaissé' : ''}'),
                ],
              ),
            ),
            const H('Suivi'),
            for (final e in ((m['events'] as List?) ?? []).reversed)
              ListTile(
                dense: true,
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.circle, size: 10, color: C.primary),
                title: Text(statusFr(e['to_status'] ?? e['type'])),
                subtitle: Text([Fmt.dt(e['occurred_at']), e['note']].where((x) => x != null).join(' · ')),
              ),
          ],
        );
      },
    ),
  );
}
