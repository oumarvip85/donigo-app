import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/api.dart';
import '../core/pro.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../core/vehicles.dart';
import '../router.dart';
import 'common.dart';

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
          if (s.can('couriers.invite') && AppConfig.on('company_invite', context))
            IconButton(tooltip: 'Ajouter un livreur', icon: const Icon(Icons.person_add_alt_1), onPressed: () => _invite(context)),
        ],
      ),
      body: Loader(
        key: key,
        refreshPath: '/livreurs',
        load: () => s.api.get(Session.t('/couriers'), {'status': filter, 'per_page': 100}),
        builder: (context, d, reload) {
          final k = d['kpis'] as Map;
          final rows = (d['data'] as List?) ?? const [];
          final inv = (d['invitations'] as List?) ?? const [];
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              HeroBanner(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text('Votre flotte', style: TextStyle(fontSize: 14, fontWeight: FontWeight.w600)),
                    Text('${k['online']} livreur${(k['online'] ?? 0) > 1 ? 's' : ''} en ligne', style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
                    const SizedBox(height: 14),
                    Row(
                      children: [
                        Expanded(child: PinkStat('Hors ligne', '${k['offline']}')),
                        const SizedBox(width: 8),
                        Expanded(child: PinkStat('Invitations', '${inv.length}')),
                        const SizedBox(width: 8),
                        Expanded(child: PinkStat('Suspendus', '${k['suspended']}')),
                      ],
                    ),
                    if (s.can('dashboard.read') && AppConfig.on('company_map', context)) ...[
                      const SizedBox(height: 14),
                      SizedBox(
                        width: double.infinity,
                        child: TextButton.icon(
                          style: TextButton.styleFrom(
                            backgroundColor: Colors.white,
                            foregroundColor: C.primary,
                            minimumSize: const Size(0, 46),
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                          ),
                          onPressed: () => context.push('/carte'),
                          icon: const Icon(Icons.map_outlined),
                          label: const Text('Voir sur la carte', style: TextStyle(fontWeight: FontWeight.w800)),
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              PillTabs(
                tabs: const {'approved': 'Actifs', 'suspended': 'Suspendus'},
                value: filter,
                onChanged: (v) {
                  setState(() => filter = v);
                  reload();
                },
              ),
              const SizedBox(height: 12),
              for (final i in inv)
                ProCard(
                  color: C.primarySoft,
                  padding: const EdgeInsets.all(14),
                  children: [
                    Row(
                      children: [
                        const Icon(Icons.mark_email_unread_outlined, color: C.primary),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${i['name']}', style: const TextStyle(fontWeight: FontWeight.w800)),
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
                  ],
                ),
              if (rows.isEmpty)
                ProCard(
                  children: [
                    Empty(
                      title: filter == 'suspended' ? 'Aucun livreur suspendu' : 'Aucun livreur',
                      text: filter == 'suspended' ? null : 'Ajoutez un livreur avec son e-mail ou son numéro. Il doit être inscrit dans l’application DoniGo Livreur et approuvé par la plateforme ; il accepte ensuite votre invitation.',
                      icon: Icons.groups_outlined,
                    ),
                    if (filter == 'approved' && s.can('couriers.invite') && AppConfig.on('company_invite', context))
                      Btn('Ajouter un livreur', cfg: 'company_invite', icon: Icons.person_add_alt_1, onPressed: () => _invite(context)),
                  ],
                ),
              for (final c in rows)
                ProCard(
                  padding: const EdgeInsets.all(14),
                  onTap: () async {
                    await context.push('/livreurs/${c['id']}');
                    reload();
                  },
                  children: [
                    Row(
                      children: [
                        Avatar('${c['name']}', online: c['status'] == 'approved' ? c['online'] == true : null),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${c['name']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                              const SizedBox(height: 2),
                              Text(
                                joinDot([c['vehicle'] == null ? null : VehicleCatalog.name(c['vehicle']), c['zone'], if (c['rating'] != null) '★ ${c['rating']}']),
                                style: const TextStyle(color: C.muted, fontSize: 13),
                              ),
                              const SizedBox(height: 4),
                              c['status'] == 'approved'
                                  ? Text(
                                      c['online'] == true ? 'En ligne' : (c['last_seen'] != null ? 'Vu ${Fmt.dt(c['last_seen'])}' : 'Hors ligne'),
                                      style: TextStyle(color: c['online'] == true ? C.success : C.muted, fontWeight: FontWeight.w700, fontSize: 12.5),
                                    )
                                  : Pill(courierStatus[c['status']] ?? '${c['status']}', tone: c['status'] == 'suspended' ? Tone.error : Tone.warn),
                            ],
                          ),
                        ),
                        const Icon(Icons.chevron_right, color: C.muted),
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
          final ok = c['status'] == 'approved';
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              HeroBanner(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Avatar('${c['name']}', size: 58, onPink: true),
                        const SizedBox(width: 14),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${c['name']}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                              Text(fmtPhone(c['phone'] ?? '—'), style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w500)),
                            ],
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    Wrap(
                      spacing: 8,
                      runSpacing: 6,
                      children: [
                        PinkTag(courierStatus[c['status']] ?? '${c['status']}', icon: ok ? Icons.verified : Icons.block),
                        if (ok) PinkTag(c['online'] == true ? 'En ligne' : 'Hors ligne', icon: Icons.circle),
                        PinkTag(VehicleCatalog.name(c['vehicle']), icon: Icons.delivery_dining),
                      ],
                    ),
                    const SizedBox(height: 14),
                    Row(
                      children: [
                        Expanded(child: PinkStat('Livraisons', '${k['delivered'] ?? c['missions'] ?? 0}')),
                        const SizedBox(width: 8),
                        Expanded(child: PinkStat('Ponctualité', k['punctuality'] == null ? '—' : '${k['punctuality']} %')),
                        const SizedBox(width: 8),
                        Expanded(child: PinkStat('Note', c['rating'] == null ? '—' : '★ ${c['rating']}')),
                      ],
                    ),
                  ],
                ),
              ),
              if (c['status'] == 'suspended')
                const Padding(
                  padding: EdgeInsets.only(bottom: 12),
                  child: Alert('Suspendu par la plateforme : aucune nouvelle mission.', tone: Tone.error),
                ),
              ProCard(
                title: 'Informations',
                icon: Icons.badge_outlined,
                children: [
                  infoRows([
                    (Icons.wifi_tethering, 'Disponibilité', c['online'] == true ? 'En ligne' : 'Hors ligne'),
                    if (c['last_seen'] != null) (Icons.my_location, 'Dernière position', Fmt.dt(c['last_seen'])),
                    if (c['zone'] != null) (Icons.map_outlined, 'Zone', '${c['zone']}'),
                    (Icons.star_outline, 'Avis', c['rating'] == null ? '—' : '★ ${c['rating']} · ${k['reviews'] ?? 0} avis'),
                    if (c['suspension_reason'] != null) (Icons.block, 'Motif de suspension', '${c['suspension_reason']}'),
                  ]),
                ],
              ),
              ProCard(
                title: 'Colis des particuliers',
                icon: Icons.storefront_outlined,
                trailing: Switch(
                  value: c['marketplace'] == true,
                  onChanged: s.can('couriers.verify') && (ok || c['marketplace'] == true)
                      ? (v) async {
                          final r = await act(context, () => s.api.post(Session.t('/couriers/$id/marketplace'), {'allowed': v}), success: v ? 'Autorisé.' : 'Désactivé.');
                          if (r != null) reload();
                        }
                      : null,
                ),
                children: [
                  Text(
                    c['marketplace_opt_in'] == true ? 'Accord du livreur : activé dans son application.' : 'Accord du livreur : pas encore activé dans son application.',
                    style: const TextStyle(color: C.muted, fontSize: 13),
                  ),
                ],
              ),
              Padding(
                padding: const EdgeInsets.only(top: 4, bottom: 8),
                child: Text('Missions en cours (${missions.length})', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 17)),
              ),
              if (missions.isEmpty)
                const ProCard(
                  children: [Text('Aucune mission en cours.', style: TextStyle(color: C.muted))],
                ),
              for (final m in missions) MissionTile(m as Map, onReturn: reload),
              const SizedBox(height: 8),
              if (s.can('couriers.suspend')) Btn('Retirer de la flotte', kind: K.o, icon: Icons.person_remove_outlined, onPressed: () => _release(context)),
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
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: C.error, backgroundBuilder: plainBackground),
            onPressed: () => Navigator.pop(d, c.text.trim()),
            child: const Text('Retirer'),
          ),
        ],
      ),
    );
    if (why == null || why.isEmpty || !context.mounted) return;
    final r = await act(context, () => context.session.api.post(Session.t('/couriers/$id/release'), {'reason': why}), success: 'Livreur retiré de la flotte.');
    if (r != null && context.mounted) context.go('/livreurs');
  }
}
