import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/pro.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'common.dart';

const claimStatus = {'open': 'Nouvelle', 'awaiting_info': 'En attente d’informations', 'approved': 'Acceptée', 'rejected': 'Refusée', 'escalated': 'Transmise à la plateforme', 'closed': 'Clôturée'};
Tone claimTone(String? s) => switch (s) {
  'approved' => Tone.success,
  'rejected' => Tone.error,
  'open' => Tone.warn,
  _ => Tone.info,
};

class ClaimsScreen extends StatefulWidget {
  const ClaimsScreen({super.key});
  @override
  State<ClaimsScreen> createState() => _ClaimsScreenState();
}

class _ClaimsScreenState extends State<ClaimsScreen> {
  String filter = 'active';

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/accueil')),
        title: const Text('Réclamations'),
      ),
      body: Loader(
        load: () => s.api.get(Session.t('/claims'), {
          'per_page': 50,
          ...(filter == 'active' ? {'status[0]': 'open', 'status[1]': 'awaiting_info'} : {}),
        }),
        builder: (context, d, reload) {
          final rows = (d['data'] as List?) ?? const [];
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              PillTabs(
                tabs: const {'active': 'À traiter', 'all': 'Toutes'},
                value: filter,
                onChanged: (v) {
                  setState(() => filter = v);
                  reload();
                },
              ),
              const SizedBox(height: 12),
              if (rows.isEmpty)
                ProCard(
                  children: [Empty(title: filter == 'active' ? 'Rien à traiter' : 'Aucune réclamation', icon: Icons.gavel_outlined)],
                ),
              for (final c in rows)
                ProCard(
                  padding: const EdgeInsets.all(14),
                  onTap: () async {
                    await context.push('/reclamations/${c['id']}');
                    reload();
                  },
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: Text('${c['reference']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                        ),
                        Pill(claimStatus[c['status']] ?? '${c['status']}', tone: claimTone('${c['status']}')),
                      ],
                    ),
                    const SizedBox(height: 4),
                    Text('${c['reason_label']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                    const SizedBox(height: 8),
                    const Divider(height: 1),
                    const SizedBox(height: 8),
                    Row(
                      children: [
                        const Icon(Icons.inventory_2_outlined, size: 16, color: C.muted),
                        const SizedBox(width: 4),
                        Expanded(
                          child: Text(
                            joinDot([c['shipment'] ?? '—', c['owner'], Fmt.date(c['created_at'])]),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(color: C.muted, fontSize: 13),
                          ),
                        ),
                        Text(Fmt.xof(c['amount_requested_xof']), style: const TextStyle(fontWeight: FontWeight.w800)),
                      ],
                    ),
                  ],
                ),
            ],
          );
        },
      ),
    );
  }
}

class ClaimScreen extends StatelessWidget {
  const ClaimScreen({super.key, required this.id});
  final String id;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/reclamations')),
        title: const Text('Réclamation'),
      ),
      body: Loader(
        load: () => s.api.get(Session.t('/claims/$id')),
        builder: (context, r, reload) {
          final c = r['data'] as Map;
          final open = c['status'] == 'open' || c['status'] == 'awaiting_info';
          final events = (c['events'] as List?) ?? const [];
          final atts = (c['attachments'] as List?) ?? const [];
          final decide = open && s.can('claims.decide');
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
                                child: Text('${c['reference']}', style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600)),
                              ),
                              PinkTag(claimStatus[c['status']] ?? '${c['status']}', icon: Icons.gavel_outlined),
                            ],
                          ),
                          const SizedBox(height: 4),
                          Text('${c['reason_label']}', style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
                          const SizedBox(height: 14),
                          Row(
                            children: [
                              Expanded(child: PinkStat('Demandé', Fmt.xof(c['amount_requested_xof']))),
                              const SizedBox(width: 8),
                              Expanded(child: PinkStat('Accepté', c['amount_approved_xof'] == null ? '—' : Fmt.xof(c['amount_approved_xof']))),
                            ],
                          ),
                        ],
                      ),
                    ),
                    ProCard(
                      title: 'Dossier',
                      icon: Icons.folder_open_outlined,
                      children: [
                        infoRows([
                          (Icons.inventory_2_outlined, 'Colis', '${c['shipment'] ?? '—'}'),
                          (Icons.person_outline, 'Client', '${c['owner'] ?? '—'}'),
                          if (c['declared_value_xof'] != null) (Icons.shield_outlined, 'Valeur déclarée', Fmt.xof(c['declared_value_xof'])),
                          if (c['assignee'] != null) (Icons.support_agent, 'Responsable', '${c['assignee']}'),
                          if (c['due_at'] != null) (Icons.schedule, 'À traiter avant', Fmt.dt(c['due_at'])),
                          if (c['decision_reason'] != null) (Icons.rule, 'Décision', '${c['decision_reason']}'),
                        ]),
                      ],
                    ),
                    if ((c['description'] ?? '').toString().isNotEmpty) ProCard(title: 'Description du client', icon: Icons.notes, children: [Text('${c['description']}')]),
                    if (atts.isNotEmpty)
                      ProCard(
                        title: 'Pièces jointes (${atts.length})',
                        icon: Icons.attach_file,
                        children: [
                          Wrap(spacing: 10, runSpacing: 10, children: [for (final a in atts) AuthImage(Session.t('/claims/$id/attachments/${a['index']}'), caption: '${a['name']}')]),
                        ],
                      ),
                    if (events.isNotEmpty)
                      ProCard(
                        title: 'Historique',
                        icon: Icons.history,
                        children: [
                          Timeline([for (final e in events.reversed) ('${e['body'] ?? e['type']}', '${e['actor']} · ${Fmt.dt(e['at'])}')], finished: !open),
                        ],
                      ),
                    if (decide) ...[
                      if (c['assignee'] == null) Btn('Prendre en charge', kind: K.o, icon: Icons.front_hand_outlined, onPressed: () => _do(context, 'take', reload)),
                      const SizedBox(height: 8),
                      Btn('Demander des informations', kind: K.o, icon: Icons.help_outline, onPressed: () => _do(context, 'request_info', reload, min: 10)),
                      const SizedBox(height: 8),
                      Btn('Transmettre à la plateforme', kind: K.t, icon: Icons.forward_outlined, onPressed: () => _do(context, 'escalate', reload, min: 10)),
                    ],
                  ],
                ),
              ),
              if (decide)
                BottomActions([
                  Btn('Refuser', kind: K.r, onPressed: () => _do(context, 'reject', reload, min: 10)),
                  Btn(
                    'Accepter',
                    kind: K.g,
                    onPressed: () => _do(context, 'approve', reload, min: 10, amount: c['amount_requested_xof'] as int?),
                  ),
                ]),
            ],
          );
        },
      ),
    );
  }

  static const _titles = {
    'take': 'Prendre en charge',
    'request_info': 'Demander des informations',
    'approve': 'Accepter la réclamation',
    'reject': 'Refuser la réclamation',
    'escalate': 'Transmettre à la plateforme',
  };

  Future<void> _do(BuildContext context, String action, Future<void> Function() reload, {int min = 0, int? amount}) async {
    Map<String, dynamic> body = {'action': action};
    if (min > 0 || amount != null) {
      final txt = TextEditingController();
      final amt = TextEditingController(text: amount?.toString() ?? '');
      final ok = await showDialog<bool>(
        context: context,
        builder: (d) => AlertDialog(
          title: Text(_titles[action]!),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (amount != null) Field('Montant accepté (F CFA)', controller: amt, keyboard: TextInputType.number, help: 'Au plus ${Fmt.xof(amount)}'),
              Field(action == 'request_info' ? 'Message au client' : 'Motif', controller: txt, lines: 3, help: '$min caractères minimum'),
            ],
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('Retour')),
            FilledButton(onPressed: () => Navigator.pop(d, true), child: const Text('Valider')),
          ],
        ),
      );
      if (ok != true) return;
      body['body'] = txt.text.trim();
      if (amount != null) body['amount_xof'] = int.tryParse(amt.text.replaceAll(RegExp(r'\D'), ''));
    }
    if (!context.mounted) return;
    final r = await act(context, () => context.session.api.post(Session.t('/claims/$id/actions'), body), success: 'Réclamation mise à jour.');
    if (r != null) reload();
  }
}
