import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'common.dart';

const _tabs = {'unassigned': 'À attribuer', 'in_progress': 'En cours', 'incidents': 'Incidents', 'delivered': 'Livrées', '': 'Toutes'};

/// Liste des missions par onglet, recherche par référence ou nom.
class MissionsScreen extends StatefulWidget {
  const MissionsScreen({super.key, this.tab});
  final String? tab;
  @override
  State<MissionsScreen> createState() => _MissionsScreenState();
}

class _MissionsScreenState extends State<MissionsScreen> {
  late String tab = _tabs.containsKey(widget.tab) ? widget.tab! : 'unassigned';
  final q = TextEditingController();
  final key = GlobalKey<LoaderState>();
  int page = 1;

  @override
  void didUpdateWidget(MissionsScreen old) {
    super.didUpdateWidget(old);
    if (widget.tab != old.tab && _tabs.containsKey(widget.tab)) {
      tab = widget.tab!;
      page = 1;
      key.currentState?.reload();
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Missions')),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
            child: TextField(
              controller: q,
              textInputAction: TextInputAction.search,
              decoration: InputDecoration(
                hintText: 'Référence, expéditeur ou destinataire',
                prefixIcon: const Icon(Icons.search),
                suffixIcon: q.text.isEmpty
                    ? null
                    : IconButton(
                        tooltip: 'Effacer',
                        icon: const Icon(Icons.close),
                        onPressed: () {
                          q.clear();
                          page = 1;
                          key.currentState?.reload();
                        },
                      ),
              ),
              onSubmitted: (_) {
                page = 1;
                key.currentState?.reload();
              },
            ),
          ),
          SizedBox(
            height: 52,
            child: ListView(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
              children: [
                for (final e in _tabs.entries)
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 4),
                    child: ChoiceChip(
                      label: Text(e.value),
                      selected: tab == e.key,
                      selectedColor: C.primarySoft,
                      onSelected: (_) {
                        setState(() {
                          tab = e.key;
                          page = 1;
                        });
                        key.currentState?.reload();
                      },
                    ),
                  ),
              ],
            ),
          ),
          Expanded(
            child: Loader(
              key: key,
              refreshPath: '/missions',
              load: () => s.api.get(Session.t('/missions'), {'tab': tab, 'q': q.text.trim(), 'page': page, 'per_page': 20, 'sort': tab == 'unassigned' ? 'due_at' : 'created_at', 'dir': tab == 'unassigned' ? 'asc' : 'desc'}),
              builder: (context, d, reload) {
                final rows = (d['data'] as List?) ?? const [];
                final meta = (d['meta'] as Map?) ?? const {};
                final last = (meta['last_page'] as int?) ?? 1;
                if (rows.isEmpty) {
                  return ListView(children: [Empty(title: 'Aucune mission', text: q.text.isEmpty ? 'Rien dans « ${_tabs[tab]} ».' : 'Aucun résultat pour « ${q.text} ».', icon: Icons.local_shipping_outlined)]);
                }
                return ListView(
                  padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                  children: [
                    Text('${meta['total'] ?? rows.length} mission(s)', style: const TextStyle(color: C.muted)),
                    const SizedBox(height: 8),
                    for (final m in rows) MissionTile(m as Map),
                    if (last > 1)
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          TextButton(onPressed: page > 1 ? () { page--; reload(); } : null, child: const Text('Précédent')),
                          Text('Page $page / $last'),
                          TextButton(onPressed: page < last ? () { page++; reload(); } : null, child: const Text('Suivant')),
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
}

const _proofStage = {'pickup': 'Collecte', 'delivery': 'Livraison', 'attempt': 'Tentative', 'return': 'Retour'};

/// Fiche mission : état, trajet, livreur, chronologie, preuves, actions (attribuer, annuler, incident).
class MissionScreen extends StatelessWidget {
  const MissionScreen({super.key, required this.id});
  final String id;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/missions')),
        title: const Text('Mission'),
      ),
      body: Loader(
        refreshPath: '/missions/$id',
        load: () => s.api.get(Session.t('/missions/$id')),
        builder: (context, r, reload) {
          final m = r['data'] as Map;
          final tl = (m['timeline'] as List?) ?? const [];
          final proofs = (m['proofs'] as List?) ?? const [];
          final incidents = (m['incidents'] as List?) ?? const [];
          final pay = (m['payment'] as Map?) ?? const {};
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Row(
                children: [
                  Expanded(child: Text('${m['reference']}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800))),
                  Pill('${m['status_label']}', tone: shipmentTone('${m['status']}')),
                ],
              ),
              if (m['late'] == true) const Padding(padding: EdgeInsets.only(top: 8), child: Alert('Échéance dépassée.', tone: Tone.error)),
              if (m['incident_open'] == true) const Padding(padding: EdgeInsets.only(top: 8), child: Alert('Incident ouvert sur cette mission.', tone: Tone.warn)),
              const SizedBox(height: 12),
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const H('Trajet'),
                    KV('Collecte', '${m['origin_label'] ?? m['origin'] ?? '—'}'),
                    KV('Expéditeur', joinDot([m['sender'] ?? '—', m['sender_phone']])),
                    KV('Livraison', '${m['destination_label'] ?? m['destination'] ?? '—'}'),
                    KV('Destinataire', joinDot([m['recipient'] ?? '—', m['recipient_phone']])),
                    if (m['due_at'] != null) KV('Échéance', Fmt.dt(m['due_at'])),
                    if (m['weight_g'] != null) KV('Poids', '${((m['weight_g'] as num) / 1000).toStringAsFixed(1)} kg'),
                    if (m['service'] != null) KV('Service', '${m['service']}'),
                    KV('Prix', Fmt.xof(m['price_xof'])),
                    if ((m['cod_xof'] ?? 0) > 0) KV('À encaisser (COD)', Fmt.xof(m['cod_xof']), bold: true),
                    if (pay['status'] != null) KV('Paiement', paymentStatus[pay['status']] ?? '${pay['status']}'),
                    if ((m['attempts'] ?? 0) > 0) KV('Tentatives', '${m['attempts']}'),
                    if (m['cancel_reason'] != null) KV('Motif d’annulation', '${m['cancel_reason']}'),
                    if (m['return_reason'] != null) KV('Motif du retour', '${m['return_reason']}'),
                  ],
                ),
              ),
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const H('Livreur'),
                    if (m['courier'] == null)
                      const Text('Aucun livreur attribué.', style: TextStyle(color: C.muted))
                    else ...[
                      KV('Nom', '${m['courier']}'),
                      if (m['courier_vehicle'] != null) KV('Véhicule', '${m['courier_vehicle']}'),
                      if (m['courier_phone'] != null) KV('Téléphone', '${m['courier_phone']}'),
                    ],
                    if (m['can_assign'] == true && s.can('missions.assign')) ...[
                      const SizedBox(height: 8),
                      Btn(m['courier'] == null ? 'Attribuer un livreur' : 'Réattribuer', icon: Icons.person_add_alt, onPressed: () async {
                        await context.push('/missions/$id/attribuer');
                        reload();
                      }),
                    ],
                  ],
                ),
              ),
              if (proofs.isNotEmpty)
                Box(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const H('Preuves'),
                      for (final p in proofs) KV(_proofStage[p['stage']] ?? '${p['stage']}', '${p['type']} · ${Fmt.dt(p['at'])}'),
                      const Text('Les photos se consultent dans l’espace web.', style: TextStyle(color: C.muted, fontSize: 12)),
                    ],
                  ),
                ),
              if (incidents.isNotEmpty)
                Box(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const H('Incidents'),
                      for (final i in incidents) KV('${i['reference']}', '${i['type']} · ${i['status']}'),
                    ],
                  ),
                ),
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const H('Chronologie'),
                    for (final e in tl.reversed)
                      ListTile(
                        dense: true,
                        contentPadding: EdgeInsets.zero,
                        leading: const Icon(Icons.circle, size: 10, color: C.primary),
                        title: Text('${e['label']}'),
                        subtitle: Text('${Fmt.dt(e['at'])} · ${e['actor']}${e['note'] != null ? '\n${e['note']}' : ''}'),
                      ),
                  ],
                ),
              ),
              if (s.can('incidents.manage') && m['status'] != 'DELIVERED' && m['status'] != 'CANCELLED')
                Btn('Signaler un incident', kind: K.o, icon: Icons.report_problem_outlined, onPressed: () => _incident(context, m, reload)),
              if (m['can_cancel'] == true && s.can('missions.cancel'))
                Btn('Annuler la mission', kind: K.r, icon: Icons.cancel_outlined, onPressed: () => _cancel(context, m, reload)),
            ],
          );
        },
      ),
    );
  }

  Future<String?> _reason(BuildContext context, String title, String label, String ok) async {
    final c = TextEditingController();
    final r = await showDialog<String>(
      context: context,
      builder: (d) => AlertDialog(
        title: Text(title),
        content: Field(label, controller: c, lines: 3, help: '5 caractères minimum'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d), child: const Text('Retour')),
          FilledButton(onPressed: () => Navigator.pop(d, c.text.trim()), child: Text(ok)),
        ],
      ),
    );
    return r == null || r.isEmpty ? null : r;
  }

  Future<void> _cancel(BuildContext context, Map m, Future<void> Function() reload) async {
    final why = await _reason(context, 'Annuler la mission', 'Motif d’annulation', 'Annuler la mission');
    if (why == null || !context.mounted) return;
    final r = await act(context, () => context.session.api.post(Session.t('/missions/$id/actions'), {'action': 'cancel', 'reason': why, 'version': m['version']}), success: 'Mission annulée.');
    if (r != null) reload();
  }

  Future<void> _incident(BuildContext context, Map m, Future<void> Function() reload) async {
    final why = await _reason(context, 'Signaler un incident', 'Description', 'Signaler');
    if (why == null || !context.mounted) return;
    final r = await act(context, () => context.session.api.post(Session.t('/missions/$id/actions'), {'action': 'incident', 'reason': why, 'type': 'other', 'priority': 'normal'}), success: 'Incident ouvert.');
    if (r != null) reload();
  }
}

const _vehicles = {'foot': 'À pied', 'bike': 'Vélo', 'moto': 'Moto', 'car': 'Voiture', 'van': 'Camionnette'};

/// Attribution : livreurs éligibles triés par distance et charge.
class AssignScreen extends StatefulWidget {
  const AssignScreen({super.key, required this.id});
  final String id;
  @override
  State<AssignScreen> createState() => _AssignScreenState();
}

class _AssignScreenState extends State<AssignScreen> {
  String? busy;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/missions/${widget.id}')),
        title: const Text('Attribuer un livreur'),
      ),
      body: Loader(
        load: () => s.api.get(Session.t('/missions/${widget.id}/candidates')),
        builder: (context, d, reload) {
          final m = d['mission'] as Map;
          final list = (d['data'] as List?) ?? const [];
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Text('${m['reference']} · ${m['origin']} – ${m['destination']}', style: const TextStyle(fontWeight: FontWeight.w700)),
              const SizedBox(height: 8),
              if (d['assignable'] != true) const Alert('Cette mission ne peut plus être attribuée.', tone: Tone.warn),
              if (list.isEmpty) const Empty(title: 'Aucun livreur', text: 'Aucun livreur approuvé dans votre flotte.', icon: Icons.groups_outlined),
              for (final c in list)
                Box(
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text('${c['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                            Text(
                              [
                                _vehicles[c['vehicle']] ?? '${c['vehicle'] ?? ''}',
                                if (c['distance_m'] != null) '${((c['distance_m'] as num) / 1000).toStringAsFixed(1)} km',
                                '${c['load']} mission(s) en cours',
                                if (c['rating'] != null) '★ ${c['rating']}',
                                if (c['gps_stale'] == true) 'position ancienne',
                              ].join(' · '),
                              style: const TextStyle(color: C.muted),
                            ),
                            if (c['eligible'] != true) Text((c['reasons'] as List).join(' · '), style: const TextStyle(color: C.error, fontSize: 12)),
                          ],
                        ),
                      ),
                      const SizedBox(width: 8),
                      Btn(
                        'Choisir',
                        full: false,
                        small: true,
                        loading: busy == '${c['id']}',
                        onPressed: c['eligible'] == true && d['assignable'] == true && busy == null
                            ? () async {
                                setState(() => busy = '${c['id']}');
                                final r = await act(context, () => s.api.post(Session.t('/missions/${widget.id}/assign'), {'courier': c['id'], 'version': m['version']}), success: 'Mission attribuée à ${c['name']}.');
                                if (!context.mounted) return;
                                setState(() => busy = null);
                                if (r != null) back(context, '/missions/${widget.id}');
                              }
                            : null,
                      ),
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
