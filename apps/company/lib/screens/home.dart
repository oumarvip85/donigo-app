import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'common.dart';

/// Tableau du jour : indicateurs, à traiter, missions actives.
class HomeScreen extends StatelessWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text("Aujourd'hui"),
            Text('${s.company['name'] ?? ''}', style: const TextStyle(fontSize: 13, color: C.muted)),
          ],
        ),
        actions: [
          IconButton(tooltip: 'Notifications', icon: const Icon(Icons.notifications_outlined), onPressed: () => context.push('/notifications')),
        ],
      ),
      body: Loader(
        refreshPath: '/accueil',
        load: () => s.api.get(Session.t('/dashboard')),
        builder: (context, d, reload) {
          final k = d['kpis'] as Map;
          final todo = d['todo'] as Map;
          final active = (d['active'] as List?) ?? const [];
          final punct = k['punctuality'];
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              if (s.company['status'] == 'suspended')
                const Alert('Entreprise suspendue : seules les missions en cours peuvent être poursuivies.', tone: Tone.warn),
              KpiGrid([
                Kpi('Missions du jour', '${k['missions_today']}', hint: 'Hier : ${k['yesterday']}', onTap: () => context.go('/missions')),
                Kpi('Livreurs en ligne', '${k['couriers_online']} / ${k['couriers_total']}', onTap: s.can('couriers.read') ? () => context.go('/livreurs') : null),
                Kpi('Ponctualité', punct == null ? '—' : '$punct %', hint: punct == null ? 'Pas encore de livraison avec échéance' : 'Sur ${k['punctuality_base']} missions'),
                Kpi('Réclamations ouvertes', '${k['claims_open']}', onTap: s.can('claims.read') ? () => context.push('/reclamations') : null),
              ]),
              const SizedBox(height: 16),
              const H('À traiter'),
              Box(
                padding: EdgeInsets.zero,
                child: Column(
                  children: [
                    _todo(context, Icons.assignment_late_outlined, 'Missions à attribuer', todo['unassigned'], () => context.go('/missions?onglet=unassigned')),
                    _todo(context, Icons.report_problem_outlined, 'Incidents ouverts', todo['incidents'], () => context.go('/missions?onglet=incidents')),
                    if (s.can('claims.read')) _todo(context, Icons.gavel_outlined, 'Réclamations nouvelles', todo['claims'], () => context.push('/reclamations')),
                    if (s.can('couriers.read')) _todo(context, Icons.badge_outlined, 'Livreurs à valider', todo['validations'], () => context.go('/livreurs')),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              H('Missions en cours', trailing: TextButton(onPressed: () => context.go('/missions?onglet=in_progress'), child: const Text('Tout voir'))),
              if (active.isEmpty)
                const Empty(title: 'Aucune mission active', text: 'Les missions en cours apparaîtront ici.', icon: Icons.local_shipping_outlined)
              else
                for (final m in active) MissionTile(m as Map),
            ],
          );
        },
      ),
    );
  }

  Widget _todo(BuildContext context, IconData icon, String label, dynamic n, VoidCallback onTap) => ListTile(
    leading: Icon(icon, color: C.primary),
    title: Text(label),
    trailing: Row(
      mainAxisSize: MainAxisSize.min,
      children: [Pill('$n', tone: (n ?? 0) > 0 ? Tone.warn : Tone.neutral), const Icon(Icons.chevron_right)],
    ),
    onTap: onTap,
  );
}
