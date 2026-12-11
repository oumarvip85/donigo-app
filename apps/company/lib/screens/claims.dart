import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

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
              Wrap(
                spacing: 8,
                children: [
                  for (final e in {'active': 'À traiter', 'all': 'Toutes'}.entries)
                    ChoiceChip(
                      label: Text(e.value),
                      selected: filter == e.key,
                      selectedColor: C.primarySoft,
                      onSelected: (_) {
                        setState(() => filter = e.key);
                        reload();
                      },
                    ),
                ],
              ),
              const SizedBox(height: 8),
              if (rows.isEmpty) const Empty(title: 'Aucune réclamation', icon: Icons.gavel_outlined),
              for (final c in rows)
                Box(
                  onTap: () async {
                    await context.push('/reclamations/${c['id']}');
                    reload();
                  },
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(child: Text('${c['reference']} · ${c['reason_label']}', style: const TextStyle(fontWeight: FontWeight.w700))),
                          Pill(claimStatus[c['status']] ?? '${c['status']}', tone: claimTone('${c['status']}')),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text('Colis ${c['shipment'] ?? '—'} · ${c['owner'] ?? ''}', style: const TextStyle(color: C.muted)),
                      Text('Demandé : ${Fmt.xof(c['amount_requested_xof'])} · ${Fmt.date(c['created_at'])}', style: const TextStyle(color: C.muted)),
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
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Row(
                children: [
                  Expanded(child: Text('${c['reference']}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800))),
                  Pill(claimStatus[c['status']] ?? '${c['status']}', tone: claimTone('${c['status']}')),
                ],
              ),
              const SizedBox(height: 12),
              Box(
                child: Column(
                  children: [
                    KV('Motif', '${c['reason_label']}'),
                    KV('Colis', '${c['shipment'] ?? '—'}'),
                    KV('Client', '${c['owner'] ?? '—'}'),
                    KV('Montant demandé', Fmt.xof(c['amount_requested_xof']), bold: true),
                    if (c['amount_approved_xof'] != null) KV('Montant accepté', Fmt.xof(c['amount_approved_xof'])),
                    if (c['declared_value_xof'] != null) KV('Valeur déclarée', Fmt.xof(c['declared_value_xof'])),
                    if (c['assignee'] != null) KV('Responsable', '${c['assignee']}'),
                    if (c['due_at'] != null) KV('À traiter avant', Fmt.dt(c['due_at'])),
                    if (c['decision_reason'] != null) KV('Décision', '${c['decision_reason']}'),
                  ],
                ),
              ),
              if ((c['description'] ?? '').toString().isNotEmpty) Box(child: Text('${c['description']}')),
              if (((c['attachments'] as List?) ?? const []).isNotEmpty)
                Text('${(c['attachments'] as List).length} pièce(s) jointe(s) : consultables dans l’espace web.', style: const TextStyle(color: C.muted)),
              const SizedBox(height: 8),
              const H('Historique'),
              for (final e in events.reversed)
                ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  title: Text('${e['actor']} · ${Fmt.dt(e['at'])}'),
                  subtitle: Text('${e['body'] ?? e['type']}'),
                ),
              if (open && s.can('claims.decide')) ...[
                const SizedBox(height: 8),
                if (c['assignee'] == null) Btn('Prendre en charge', kind: K.o, onPressed: () => _do(context, 'take', reload)),
                Btn('Demander des informations', kind: K.o, onPressed: () => _do(context, 'request_info', reload, min: 10)),
                Btn('Accepter', onPressed: () => _do(context, 'approve', reload, min: 10, amount: c['amount_requested_xof'] as int?)),
                Btn('Refuser', kind: K.r, onPressed: () => _do(context, 'reject', reload, min: 10)),
                Btn('Transmettre à la plateforme', kind: K.t, onPressed: () => _do(context, 'escalate', reload, min: 10)),
              ],
            ],
          );
        },
      ),
    );
  }

  static const _titles = {'take': 'Prendre en charge', 'request_info': 'Demander des informations', 'approve': 'Accepter la réclamation', 'reject': 'Refuser la réclamation', 'escalate': 'Transmettre à la plateforme'};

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
