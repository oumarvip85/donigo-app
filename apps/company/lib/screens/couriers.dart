import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'common.dart';

const vehicles = {'foot': 'À pied', 'bike': 'Vélo', 'moto': 'Moto', 'car': 'Voiture', 'van': 'Camionnette'};
const courierStatus = {'approved': 'Actif', 'pending': 'À valider', 'suspended': 'Suspendu', 'rejected': 'Refusé'};

/// Flotte : en ligne / hors ligne / à valider / suspendus.
class CouriersScreen extends StatefulWidget {
  const CouriersScreen({super.key});
  @override
  State<CouriersScreen> createState() => _CouriersScreenState();
}

class _CouriersScreenState extends State<CouriersScreen> {
  String filter = 'approved';
  final key = GlobalKey<LoaderState>();

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Livreurs')),
      body: Loader(
        key: key,
        refreshPath: '/livreurs',
        load: () => s.api.get(Session.t('/couriers'), {'status': filter, 'per_page': 100}),
        builder: (context, d, reload) {
          final k = d['kpis'] as Map;
          final rows = (d['data'] as List?) ?? const [];
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              KpiGrid([
                Kpi('En ligne', '${k['online']}'),
                Kpi('Hors ligne', '${k['offline']}'),
                Kpi('À valider', '${k['pending']}', onTap: () {
                  setState(() => filter = 'pending');
                  reload();
                }),
                Kpi('Suspendus', '${k['suspended']}', onTap: () {
                  setState(() => filter = 'suspended');
                  reload();
                }),
              ]),
              const SizedBox(height: 12),
              Wrap(
                spacing: 8,
                children: [
                  for (final e in {'approved': 'Actifs', 'pending': 'À valider', 'suspended': 'Suspendus'}.entries)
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
              if (rows.isEmpty)
                const Empty(title: 'Aucun livreur', text: 'Invitez vos livreurs depuis l’espace web : ils se connectent ensuite dans l’application Livreur.', icon: Icons.groups_outlined),
              for (final c in rows)
                Box(
                  onTap: () => context.push('/livreurs/${c['id']}'),
                  child: Row(
                    children: [
                      CircleAvatar(
                        backgroundColor: c['online'] == true ? C.successSoft : C.primarySoft,
                        child: Icon(Icons.delivery_dining, color: c['online'] == true ? C.success : C.muted),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text('${c['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                            Text(
                              [
                                vehicles[c['vehicle']] ?? '${c['vehicle'] ?? ''}',
                                if (c['zone'] != null) '${c['zone']}',
                                if (c['rating'] != null) '★ ${c['rating']}',
                                c['status'] == 'approved' ? (c['online'] == true ? 'En ligne' : (c['last_seen'] != null ? 'Vu ${Fmt.dt(c['last_seen'])}' : 'Hors ligne')) : (courierStatus[c['status']] ?? '${c['status']}'),
                              ].join(' · '),
                              style: const TextStyle(color: C.muted),
                            ),
                          ],
                        ),
                      ),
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

/// Fiche livreur : état, indicateurs, missions en cours, suspension / réactivation.
class CourierScreen extends StatelessWidget {
  const CourierScreen({super.key, required this.id});
  final String id;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/livreurs')),
        title: const Text('Livreur'),
      ),
      body: Loader(
        load: () async {
          final c = await s.api.get(Session.t('/couriers/$id')) as Map;
          final m = s.can('missions.read') ? await s.api.get(Session.t('/missions'), {'courier': id, 'tab': 'in_progress', 'per_page': 20}) as Map : const {};
          return {'c': c['data'], 'm': m['data'] ?? const []};
        },
        builder: (context, d, reload) {
          final c = d['c'] as Map;
          final k = (c['kpis'] as Map?) ?? const {};
          final missions = d['m'] as List;
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Row(
                children: [
                  Expanded(child: Text('${c['name']}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800))),
                  Pill(courierStatus[c['status']] ?? '${c['status']}', tone: c['status'] == 'approved' ? Tone.success : (c['status'] == 'suspended' ? Tone.error : Tone.warn)),
                ],
              ),
              const SizedBox(height: 12),
              Box(
                child: Column(
                  children: [
                    KV('Disponibilité', c['online'] == true ? 'En ligne' : 'Hors ligne'),
                    if (c['last_seen'] != null) KV('Dernière position', Fmt.dt(c['last_seen'])),
                    KV('Véhicule', vehicles[c['vehicle']] ?? '${c['vehicle'] ?? '—'}'),
                    if (c['zone'] != null) KV('Zone', '${c['zone']}'),
                    KV('Téléphone', '${c['phone'] ?? '—'}'),
                    KV('Missions réalisées', '${k['delivered'] ?? c['missions'] ?? 0}'),
                    KV('Ponctualité', k['punctuality'] == null ? '—' : '${k['punctuality']} %'),
                    KV('Note', c['rating'] == null ? '—' : '★ ${c['rating']} (${k['reviews'] ?? 0} avis)'),
                    if (c['suspension_reason'] != null) KV('Motif de suspension', '${c['suspension_reason']}'),
                  ],
                ),
              ),
              if (c['status'] == 'pending')
                const Alert('Dossier à valider : la vérification des pièces se fait dans l’espace web des entreprises.', tone: Tone.info),
              H('Missions en cours (${missions.length})'),
              if (missions.isEmpty) const Text('Aucune mission en cours.', style: TextStyle(color: C.muted)),
              for (final m in missions) MissionTile(m as Map),
              const SizedBox(height: 12),
              if (s.can('couriers.suspend') && (c['status'] == 'approved' || c['status'] == 'suspended'))
                Btn(
                  c['status'] == 'approved' ? 'Suspendre le livreur' : 'Réactiver le livreur',
                  kind: c['status'] == 'approved' ? K.r : K.o,
                  onPressed: () => _suspend(context, c['status'] == 'approved' ? 'suspend' : 'reactivate', reload),
                ),
            ],
          );
        },
      ),
    );
  }

  Future<void> _suspend(BuildContext context, String action, Future<void> Function() reload) async {
    final c = TextEditingController();
    final why = await showDialog<String>(
      context: context,
      builder: (d) => AlertDialog(
        title: Text(action == 'suspend' ? 'Suspendre le livreur' : 'Réactiver le livreur'),
        content: Field('Motif', controller: c, lines: 3, help: '10 caractères minimum'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d), child: const Text('Retour')),
          FilledButton(onPressed: () => Navigator.pop(d, c.text.trim()), child: const Text('Confirmer')),
        ],
      ),
    );
    if (why == null || why.isEmpty || !context.mounted) return;
    final r = await act(context, () => context.session.api.post(Session.t('/couriers/$id/suspension'), {'action': action, 'reason': why}),
        success: action == 'suspend' ? 'Livreur suspendu.' : 'Livreur réactivé.');
    if (r != null) reload();
  }
}
