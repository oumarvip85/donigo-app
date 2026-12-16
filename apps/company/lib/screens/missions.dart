import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/pro.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../core/vehicles.dart';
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
  Map<String, int> counts = const {};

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
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 10),
            child: TextField(
              controller: q,
              textInputAction: TextInputAction.search,
              decoration: InputDecoration(
                hintText: 'Référence, expéditeur ou destinataire',
                prefixIcon: const Icon(Icons.search, color: C.primary),
                border: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(14),
                  borderSide: const BorderSide(color: C.border),
                ),
                enabledBorder: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(14),
                  borderSide: const BorderSide(color: C.border),
                ),
                suffixIcon: q.text.isEmpty
                    ? null
                    : IconButton(
                        tooltip: 'Effacer',
                        icon: const Icon(Icons.close),
                        onPressed: () {
                          setState(q.clear);
                          page = 1;
                          key.currentState?.reload();
                        },
                      ),
              ),
              onChanged: (_) => setState(() {}),
              onSubmitted: (_) {
                page = 1;
                key.currentState?.reload();
              },
            ),
          ),
          ScrollPills(
            tabs: _tabs,
            value: tab,
            counts: counts,
            onChanged: (v) {
              setState(() {
                tab = v;
                page = 1;
              });
              key.currentState?.reload();
            },
          ),
          const SizedBox(height: 10),
          Expanded(
            child: Loader(
              key: key,
              refreshPath: '/missions',
              load: () => s.api.get(Session.t('/missions'), {
                'tab': tab,
                'q': q.text.trim(),
                'page': page,
                'per_page': 20,
                'sort': tab == 'unassigned' ? 'due_at' : 'created_at',
                'dir': tab == 'unassigned' ? 'asc' : 'desc',
              }),
              builder: (context, d, reload) {
                final rows = (d['data'] as List?) ?? const [];
                final meta = (d['meta'] as Map?) ?? const {};
                final k = (d['kpis'] as Map?) ?? const {};
                final c = {'unassigned': k['unassigned'], 'in_progress': k['in_progress'], 'incidents': k['incidents'], '': k['total']}.map((a, b) => MapEntry(a, (b as num?)?.toInt() ?? 0));
                if (c.toString() != counts.toString()) WidgetsBinding.instance.addPostFrameCallback((_) => mounted ? setState(() => counts = c) : null);
                final last = (meta['last_page'] as int?) ?? 1;
                if (rows.isEmpty) {
                  return ListView(
                    padding: const EdgeInsets.symmetric(horizontal: 16),
                    children: [Empty(title: 'Aucune mission', text: q.text.isEmpty ? 'Rien dans « ${_tabs[tab]} ».' : 'Aucun résultat pour « ${q.text} ».', icon: Icons.local_shipping_outlined)],
                  );
                }
                return ListView(
                  padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                  children: [
                    Text('${meta['total'] ?? rows.length} mission(s)', style: const TextStyle(color: C.muted)),
                    const SizedBox(height: 8),
                    for (final m in rows) MissionTile(m as Map, onReturn: reload),
                    if (last > 1)
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          TextButton(
                            onPressed: page > 1
                                ? () {
                                    page--;
                                    reload();
                                  }
                                : null,
                            child: const Text('Précédent'),
                          ),
                          Text('Page $page / $last'),
                          TextButton(
                            onPressed: page < last
                                ? () {
                                    page++;
                                    reload();
                                  }
                                : null,
                            child: const Text('Suivant'),
                          ),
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
const _proofType = {'photo': 'Photo', 'signature': 'Signature', 'otp': 'Code', 'id': 'Pièce', 'gps': 'Position'};

/// Fiche mission : bannière d'état, trajet, livreur, colis et paiement, preuves (photos dans l'application), incidents, historique, actions.
class MissionScreen extends StatelessWidget {
  const MissionScreen({super.key, required this.id});
  final String id;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/missions')),
        title: const Text('Détails de la mission'),
      ),
      body: Loader(
        refreshPath: '/missions/$id',
        load: () => s.api.get(Session.t('/missions/$id')),
        builder: (context, r, reload) {
          final m = r['data'] as Map;
          final st = '${m['status']}';
          final tl = (m['timeline'] as List?) ?? const [];
          final proofs = (m['proofs'] as List?) ?? const [];
          final incidents = (m['incidents'] as List?) ?? const [];
          final pay = (m['payment'] as Map?) ?? const {};
          final step = stepOf(st);
          final done = st == 'DELIVERED';
          final over = done || st == 'CANCELLED' || st == 'RETURNED';
          final cod = (m['cod_xof'] ?? 0) as num;
          final canIncident = s.can('incidents.manage') && !over;
          final canCancel = m['can_cancel'] == true && s.can('missions.cancel');
          return Column(
            children: [
              Expanded(
                child: ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    HeroBanner(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            children: [
                              Expanded(
                                child: Text('${m['reference']}', style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600)),
                              ),
                              PinkTag(m['service'] != null ? '${m['service']}' : 'Mission', icon: Icons.inventory_2_outlined),
                            ],
                          ),
                          const SizedBox(height: 4),
                          Text(done ? 'Livraison terminée' : '${m['status_label']}', style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
                          if (m['due_at'] != null && !over)
                            Text('${m['late'] == true ? 'En retard · échéance ' : 'Échéance '}${Fmt.dt(m['due_at'])}', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w500)),
                          if (step != null) ...[const SizedBox(height: 16), StepBar(step, onPink: true)],
                          const SizedBox(height: 14),
                          Row(
                            children: [
                              Expanded(child: PinkStat('Prix', Fmt.xof(m['price_xof']))),
                              const SizedBox(width: 8),
                              Expanded(child: PinkStat(cod > 0 ? 'À encaisser' : 'Tentatives', cod > 0 ? Fmt.xof(cod) : '${m['attempts'] ?? 0}')),
                            ],
                          ),
                        ],
                      ),
                    ),
                    if (m['late'] == true && !over)
                      const Padding(
                        padding: EdgeInsets.only(bottom: 12),
                        child: Alert('Échéance dépassée.', tone: Tone.error),
                      ),
                    if (m['incident_open'] == true)
                      const Padding(
                        padding: EdgeInsets.only(bottom: 12),
                        child: Alert('Incident ouvert sur cette mission.', tone: Tone.warn),
                      ),
                    ProCard(
                      title: 'Itinéraire',
                      icon: Icons.route,
                      children: [
                        RouteStops(
                          from: '${m['origin_label'] ?? m['origin'] ?? '—'}',
                          to: '${m['destination_label'] ?? m['destination'] ?? '—'}',
                          fromCaption: 'Collecte · ${joinDot([m['sender'] ?? 'Expéditeur', fmtPhone(m['sender_phone'])])}',
                          toCaption: 'Livraison · ${joinDot([m['recipient'] ?? 'Destinataire', fmtPhone(m['recipient_phone'])])}',
                        ),
                        if (m['return_address'] != null && (st.startsWith('RETURN'))) ...[
                          const SizedBox(height: 10),
                          infoRows([(Icons.keyboard_return, 'Adresse de retour', '${m['return_address']}')]),
                        ],
                      ],
                    ),
                    ProCard(
                      title: 'Livreur',
                      icon: Icons.delivery_dining,
                      children: [
                        if (m['courier'] == null)
                          const Row(
                            children: [
                              Icon(Icons.person_off_outlined, color: C.warn),
                              SizedBox(width: 8),
                              Expanded(
                                child: Text(
                                  'Aucun livreur attribué.',
                                  style: TextStyle(color: C.warn, fontWeight: FontWeight.w700),
                                ),
                              ),
                            ],
                          )
                        else
                          InkWell(
                            onTap: m['courier_id'] != null && s.can('couriers.read') ? () => context.push('/livreurs/${m['courier_id']}') : null,
                            child: Row(
                              children: [
                                Avatar('${m['courier']}'),
                                const SizedBox(width: 12),
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Text('${m['courier']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                                      Text(
                                        joinDot([m['courier_vehicle'] == null ? null : VehicleCatalog.name(m['courier_vehicle']), fmtPhone(m['courier_phone'])]),
                                        style: const TextStyle(color: C.muted, fontSize: 13),
                                      ),
                                    ],
                                  ),
                                ),
                                if (m['courier_id'] != null && s.can('couriers.read')) const Icon(Icons.chevron_right, color: C.muted),
                              ],
                            ),
                          ),
                        if (m['can_assign'] == true && s.can('missions.assign') && AppConfig.on('company_assign', context)) ...[
                          const SizedBox(height: 12),
                          Btn(
                            m['courier'] == null ? 'Attribuer un livreur' : 'Réattribuer',
                            cfg: m['courier'] == null ? 'company_assign' : null,
                            icon: Icons.person_add_alt,
                            kind: m['courier'] == null ? K.p : K.o,
                            onPressed: () async {
                              await context.push('/missions/$id/attribuer');
                              reload();
                            },
                          ),
                        ],
                      ],
                    ),
                    ProCard(
                      title: 'Colis et paiement',
                      icon: Icons.inventory_2_outlined,
                      children: [
                        infoRows([
                          if (m['service'] != null) (Icons.local_shipping_outlined, 'Service', '${m['service']}'),
                          if (m['weight_g'] != null) (Icons.scale_outlined, 'Poids', '${((m['weight_g'] as num) / 1000).toStringAsFixed(1)} kg'),
                          if (m['declared_value_xof'] != null) (Icons.shield_outlined, 'Valeur déclarée', Fmt.xof(m['declared_value_xof'])),
                          (Icons.payments_outlined, 'Prix', Fmt.xof(m['price_xof'])),
                          if (cod > 0) (Icons.account_balance_wallet_outlined, 'À encaisser (COD)', Fmt.xof(cod)),
                          if (pay['status'] != null)
                            (
                              Icons.receipt_long_outlined,
                              'Paiement',
                              Pill(paymentStatus[pay['status']] ?? '${pay['status']}', tone: pay['status'] == 'paid' || pay['status'] == 'prepaid' ? Tone.success : Tone.neutral),
                            ),
                          if ((m['attempts'] ?? 0) > 0) (Icons.replay, 'Tentatives', '${m['attempts']}'),
                          if (m['cancel_reason'] != null) (Icons.cancel_outlined, 'Motif d’annulation', '${m['cancel_reason']}'),
                          if (m['return_reason'] != null) (Icons.keyboard_return, 'Motif du retour', '${m['return_reason']}'),
                        ]),
                      ],
                    ),
                    if (proofs.isNotEmpty)
                      ProCard(
                        title: 'Preuves',
                        icon: Icons.verified_outlined,
                        children: [
                          Wrap(
                            spacing: 10,
                            runSpacing: 10,
                            children: [
                              for (final p in proofs)
                                if (p['has_file'] == true)
                                  AuthImage(Session.t('/missions/$id/proofs/${p['id']}'), caption: '${_proofStage[p['stage']] ?? p['stage']} · ${Fmt.time(p['at'])}')
                                else
                                  _proofChip(p as Map),
                            ],
                          ),
                        ],
                      ),
                    if (incidents.isNotEmpty)
                      ProCard(
                        title: 'Incidents',
                        icon: Icons.report_problem_outlined,
                        children: [
                          infoRows([
                            for (final i in incidents) (Icons.flag_outlined, '${i['reference']}', Pill('${i['type']} · ${i['status']}', tone: i['status'] == 'open' ? Tone.warn : Tone.neutral)),
                          ]),
                        ],
                      ),
                    if (tl.isNotEmpty)
                      ProCard(
                        title: 'Historique',
                        icon: Icons.history,
                        children: [
                          Timeline([for (final e in tl.reversed) ('${e['label']}', '${Fmt.dt(e['at'])} · ${e['actor']}${e['note'] != null ? '\n${e['note']}' : ''}')], finished: over),
                        ],
                      ),
                  ],
                ),
              ),
              if (canIncident || canCancel)
                BottomActions([
                  if (canIncident) Btn('Incident', kind: K.o, icon: Icons.report_problem_outlined, onPressed: () => _incident(context, m, reload)),
                  if (canCancel) Btn('Annuler', kind: K.r, icon: Icons.cancel_outlined, onPressed: () => _cancel(context, m, reload)),
                ]),
            ],
          );
        },
      ),
    );
  }

  static Widget _proofChip(Map p) => Container(
    width: 104,
    height: 104,
    padding: const EdgeInsets.all(8),
    decoration: BoxDecoration(color: C.successSoft, borderRadius: BorderRadius.circular(12)),
    child: Column(
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        const Icon(Icons.verified, color: C.success),
        const SizedBox(height: 4),
        Text(
          '${_proofType[p['type']] ?? p['type']}\n${_proofStage[p['stage']] ?? p['stage']} · ${Fmt.time(p['at'])}',
          textAlign: TextAlign.center,
          style: const TextStyle(fontSize: 11, color: C.success, fontWeight: FontWeight.w600),
        ),
      ],
    ),
  );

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
    final r = await act(
      context,
      () => context.session.api.post(Session.t('/missions/$id/actions'), {'action': 'incident', 'reason': why, 'type': 'other', 'priority': 'normal'}),
      success: 'Incident ouvert.',
    );
    if (r != null) reload();
  }
}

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
              ProCard(
                children: [
                  Text('${m['reference']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                  const SizedBox(height: 10),
                  RouteStops(from: '${m['origin'] ?? '—'}', to: '${m['destination'] ?? '—'}', dense: true),
                ],
              ),
              if (d['assignable'] != true)
                const Padding(
                  padding: EdgeInsets.only(bottom: 12),
                  child: Alert('Cette mission ne peut plus être attribuée.', tone: Tone.warn),
                ),
              Text('${list.length} livreur(s) · triés par distance et charge', style: const TextStyle(color: C.muted)),
              const SizedBox(height: 8),
              if (list.isEmpty) const Empty(title: 'Aucun livreur', text: 'Aucun livreur approuvé dans votre flotte.', icon: Icons.groups_outlined),
              for (final c in list)
                ProCard(
                  padding: const EdgeInsets.all(14),
                  children: [
                    Row(
                      children: [
                        Avatar('${c['name']}', online: c['gps_stale'] == true ? false : null),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${c['name']}', style: const TextStyle(fontWeight: FontWeight.w800)),
                              const SizedBox(height: 4),
                              Wrap(
                                spacing: 10,
                                runSpacing: 4,
                                children: [
                                  _fact(Icons.delivery_dining, VehicleCatalog.name(c['vehicle'])),
                                  if (c['distance_m'] != null) _fact(Icons.near_me_outlined, '${((c['distance_m'] as num) / 1000).toStringAsFixed(1)} km'),
                                  _fact(Icons.route, '${c['load']} en cours'),
                                  if (c['rating'] != null) _fact(Icons.star_rounded, '${c['rating']}'),
                                  if (c['gps_stale'] == true) _fact(Icons.gps_off, 'position ancienne'),
                                ],
                              ),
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
                                  final r = await act(
                                    context,
                                    () => s.api.post(Session.t('/missions/${widget.id}/assign'), {'courier': c['id'], 'version': m['version']}),
                                    success: 'Mission attribuée à ${c['name']}.',
                                  );
                                  if (!context.mounted) return;
                                  setState(() => busy = null);
                                  if (r != null) back(context, '/missions/${widget.id}');
                                }
                              : null,
                        ),
                      ],
                    ),
                    if (c['eligible'] != true) ...[const SizedBox(height: 8), Text((c['reasons'] as List).join(' · '), style: const TextStyle(color: C.error, fontSize: 12))],
                  ],
                ),
            ],
          );
        },
      ),
    );
  }

  static Widget _fact(IconData icon, String text) => Row(
    mainAxisSize: MainAxisSize.min,
    children: [
      Icon(icon, size: 15, color: C.muted),
      const SizedBox(width: 3),
      Text(text, style: const TextStyle(color: C.muted, fontSize: 13)),
    ],
  );
}
