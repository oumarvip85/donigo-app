import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/pro.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'common.dart';

/// Accueil : bannière du jour (indicateurs), carte en direct, à traiter, missions actives.
class HomeScreen extends StatelessWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final first = '${s.user['name'] ?? ''}'.trim().split(' ').first;
    return Scaffold(
      appBar: AppBar(
        titleSpacing: 16,
        title: Row(
          children: [
            Container(
              width: 36,
              height: 36,
              decoration: BoxDecoration(
                gradient: const LinearGradient(colors: [C.plum, C.heroEnd]),
                borderRadius: BorderRadius.circular(10),
              ),
              child: const Icon(Icons.apartment, color: Colors.white, size: 20),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('${s.company['name'] ?? 'Entreprise'}', maxLines: 1, overflow: TextOverflow.ellipsis),
                  Text(
                    AppConfig.text('company_home_subtitle', 'Espace entreprise', context),
                    style: const TextStyle(fontSize: 12, color: C.muted, fontWeight: FontWeight.w500),
                  ),
                ],
              ),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'Notifications',
            icon: Badge(isLabelVisible: s.unread > 0, label: Text('${s.unread}'), child: const Icon(Icons.notifications_outlined)),
            onPressed: () async {
              await context.push('/notifications');
              s.refreshUnread();
            },
          ),
          const SizedBox(width: 4),
        ],
      ),
      body: Loader(
        refreshPath: '/accueil',
        load: () {
          s.refreshUnread();
          return s.api.get(Session.t('/dashboard'));
        },
        builder: (context, d, reload) {
          final k = d['kpis'] as Map;
          final todo = d['todo'] as Map;
          final active = (d['active'] as List?) ?? const [];
          final punct = k['punctuality'];
          int n(dynamic v) => (v as num?)?.toInt() ?? 0;
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              const AppBanner(padding: EdgeInsets.only(bottom: 12)),
              if (s.company['status'] == 'suspended')
                const Padding(
                  padding: EdgeInsets.only(bottom: 12),
                  child: Alert('Entreprise suspendue : seules les missions en cours peuvent être poursuivies.', tone: Tone.warn),
                ),
              HeroBanner(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(first.isEmpty ? 'Bonjour' : 'Bonjour $first', style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600)),
                    const SizedBox(height: 2),
                    Text("${k['missions_today']} mission${n(k['missions_today']) > 1 ? 's' : ''} aujourd'hui", style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
                    Text('Hier : ${k['yesterday']}', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w500)),
                    const SizedBox(height: 14),
                    Row(
                      children: [
                        Expanded(child: PinkStat('Livreurs en ligne', '${k['couriers_online']} / ${k['couriers_total']}')),
                        const SizedBox(width: 8),
                        Expanded(child: PinkStat('Ponctualité', punct == null ? '—' : '$punct %')),
                        const SizedBox(width: 8),
                        Expanded(child: PinkStat('Réclamations', '${k['claims_open']}')),
                      ],
                    ),
                    if (punct == null) ...[const SizedBox(height: 8), const Text('Ponctualité : pas encore de livraison avec échéance.', style: TextStyle(fontSize: 12, fontWeight: FontWeight.w500))],
                  ],
                ),
              ),
              if (AppConfig.on('company_map', context))
                ProCard(
                  onTap: () => context.push('/carte'),
                  children: [
                    Row(
                      children: [
                        Container(
                          width: 48,
                          height: 48,
                          decoration: BoxDecoration(color: C.primarySoft, borderRadius: BorderRadius.circular(14)),
                          child: const Icon(Icons.map_outlined, color: C.primary, size: 26),
                        ),
                        const SizedBox(width: 12),
                        const Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('Carte en direct', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                              Text('Positions des livreurs et missions en cours', style: TextStyle(color: C.muted, fontSize: 13)),
                            ],
                          ),
                        ),
                        const Icon(Icons.chevron_right, color: C.muted),
                      ],
                    ),
                  ],
                ),
              ProCard(
                title: 'À traiter',
                icon: Icons.checklist,
                padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
                children: [
                  if (s.can('missions.read')) ...[
                    MenuTile(
                      Icons.assignment_late_outlined,
                      'Missions à attribuer',
                      subtitle: _count(todo['unassigned']),
                      badge: n(todo['unassigned']),
                      onTap: () => context.go('/missions?onglet=unassigned'),
                    ),
                    const Divider(height: 1),
                    MenuTile(
                      Icons.report_problem_outlined,
                      'Incidents ouverts',
                      subtitle: _count(todo['incidents']),
                      badge: n(todo['incidents']),
                      onTap: () => context.go('/missions?onglet=incidents'),
                    ),
                  ],
                  if (s.can('claims.read') && AppConfig.on('company_claims', context)) ...[
                    const Divider(height: 1),
                    MenuTile(Icons.gavel_outlined, 'Réclamations nouvelles', subtitle: _count(todo['claims']), badge: n(todo['claims']), onTap: () => context.push('/reclamations')),
                  ],
                  if (s.can('couriers.read')) ...[
                    const Divider(height: 1),
                    MenuTile(Icons.badge_outlined, 'Livreurs à valider', subtitle: _count(todo['validations']), badge: n(todo['validations']), onTap: () => context.go('/livreurs')),
                  ],
                ],
              ),
              const SizedBox(height: 4),
              Row(
                children: [
                  const Expanded(
                    child: Text('Missions en cours', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 17)),
                  ),
                  if (s.can('missions.read')) TextButton(onPressed: () => context.go('/missions?onglet=in_progress'), child: const Text('Tout voir')),
                ],
              ),
              const SizedBox(height: 6),
              if (active.isEmpty)
                const ProCard(
                  children: [Empty(title: 'Aucune mission active', text: 'Les missions en cours apparaîtront ici.', icon: Icons.inventory_2_outlined)],
                )
              else
                for (final m in active) MissionTile(m as Map, onReturn: reload),
            ],
          );
        },
      ),
    );
  }

  static String _count(dynamic n) => (n ?? 0) == 0 ? 'Rien en attente' : '$n en attente';
}
