import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'common.dart';

const vehicles = {'foot': 'À pied', 'bike': 'Vélo', 'moto': 'Moto', 'car': 'Voiture', 'van': 'Camionnette'};
const courierStatus = {'approved': 'Actif', 'pending': 'En vérification', 'suspended': 'Suspendu par la plateforme', 'rejected': 'Refusé'};

/// Flotte : livreurs approuvés par la plateforme et ajoutés avec leur accord (D43).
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
      appBar: AppBar(
        title: const Text('Livreurs'),
        actions: [
          if (s.can('couriers.invite')) IconButton(tooltip: 'Ajouter un livreur', icon: const Icon(Icons.person_add_alt_1), onPressed: () => _invite(context)),
        ],
      ),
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
                Kpi('Invitations', '${((d['invitations'] as List?) ?? const []).length}'),
                Kpi('Suspendus', '${k['suspended']}', onTap: () {
                  setState(() => filter = 'suspended');
                  reload();
                }),
              ]),
              const SizedBox(height: 12),
              Wrap(
                spacing: 8,
                children: [
                  for (final e in {'approved': 'Actifs', 'suspended': 'Suspendus'}.entries)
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
              for (final i in (d['invitations'] as List?) ?? const [])
                Box(
                  color: C.primarySoft,
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text('${i['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                            Text('Invitation en attente · expire le ${Fmt.date(i['expires_at'])}', style: const TextStyle(color: C.muted, fontSize: 12)),
                          ],
                        ),
                      ),
                      if (s.can('couriers.invite'))
                        TextButton(
                          onPressed: () async {
                            final r = await act(context, () => s.api.delete(Session.t('/couriers/invitations/${i['id']}')), success: 'Invitation annulée.');
                            if (r != null) reload();
                          },
                          child: const Text('Annuler'),
                        ),
                    ],
                  ),
                ),
              if (rows.isEmpty)
                const Empty(
                  title: 'Aucun livreur',
                  text: 'Ajoutez un livreur avec son e-mail ou son numéro. Il doit être inscrit dans l’application Donigo Livreur et approuvé par la plateforme ; il accepte ensuite votre invitation.',
                  icon: Icons.groups_outlined,
                ),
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

  Future<void> _invite(BuildContext context) async {
    final s = context.session;
    final c = TextEditingController();
    final sent = await showDialog<bool>(
      context: context,
      builder: (d) {
        String? err;
        bool busy = false;
        return StatefulBuilder(
          builder: (d, set) => AlertDialog(
            title: const Text('Ajouter un livreur'),
            content: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Field('E-mail ou numéro', controller: c, hint: '+225 07 00 00 00 00', error: err, keyboard: TextInputType.emailAddress),
                const SizedBox(height: 8),
                const Text('Le livreur doit être approuvé par la plateforme et sans autre entreprise. Il accepte dans son application.', style: TextStyle(color: C.muted, fontSize: 12)),
              ],
            ),
            actions: [
              TextButton(onPressed: () => Navigator.pop(d), child: const Text('Annuler')),
              FilledButton(
                onPressed: busy
                    ? null
                    : () async {
                        set(() {
                          busy = true;
                          err = null;
                        });
                        try {
                          await s.api.post(Session.t('/couriers/invitations'), {'contact': c.text.trim()});
                          if (d.mounted) Navigator.pop(d, true);
                        } on ApiError catch (e) {
                          set(() {
                            busy = false;
                            err = e.fields['contact'] ?? e.message;
                          });
                        }
                      },
                child: const Text('Inviter'),
              ),
            ],
          ),
        );
      },
    );
    if (sent == true && context.mounted) {
      toast(context, 'Invitation envoyée : le livreur doit l’accepter dans son application.');
      key.currentState?.reload();
    }
  }
}

/// Fiche livreur : état, indicateurs, missions en cours, colis des particuliers, retrait de la flotte.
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
              if (c['status'] == 'suspended') const Alert('Suspendu par la plateforme : aucune nouvelle mission.', tone: Tone.error),
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: const Text('Colis des particuliers'),
                      subtitle: Text(c['marketplace_opt_in'] == true ? 'Accord du livreur : activé' : 'Accord du livreur : pas encore activé dans son application'),
                      value: c['marketplace'] == true,
                      onChanged: s.can('couriers.verify') && (c['status'] == 'approved' || c['marketplace'] == true)
                          ? (v) async {
                              final r = await act(context, () => s.api.post(Session.t('/couriers/$id/marketplace'), {'allowed': v}), success: v ? 'Autorisé.' : 'Désactivé.');
                              if (r != null) reload();
                            }
                          : null,
                    ),
                  ],
                ),
              ),
              H('Missions en cours (${missions.length})'),
              if (missions.isEmpty) const Text('Aucune mission en cours.', style: TextStyle(color: C.muted)),
              for (final m in missions) MissionTile(m as Map),
              const SizedBox(height: 12),
              if (s.can('couriers.suspend')) Btn('Retirer de la flotte', kind: K.r, onPressed: () => _release(context)),
            ],
          );
        },
      ),
    );
  }

  Future<void> _release(BuildContext context) async {
    final c = TextEditingController();
    final why = await showDialog<String>(
      context: context,
      builder: (d) => AlertDialog(
        title: const Text('Retirer de la flotte'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Text('Le livreur redevient indépendant sur la plateforme ; son compte n’est pas supprimé.', style: TextStyle(color: C.muted)),
            const SizedBox(height: 8),
            Field('Motif', controller: c, lines: 3, help: '10 caractères minimum'),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d), child: const Text('Retour')),
          FilledButton(style: FilledButton.styleFrom(backgroundColor: C.error), onPressed: () => Navigator.pop(d, c.text.trim()), child: const Text('Retirer')),
        ],
      ),
    );
    if (why == null || why.isEmpty || !context.mounted) return;
    final r = await act(context, () => context.session.api.post(Session.t('/couriers/$id/release'), {'reason': why}), success: 'Livreur retiré de la flotte.');
    if (r != null && context.mounted) context.go('/livreurs');
  }
}
