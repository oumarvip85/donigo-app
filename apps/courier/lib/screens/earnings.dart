import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// Gains : jour, semaine, mois (brut, commission, net) et commission due à la plateforme.
class EarningsScreen extends StatelessWidget {
  const EarningsScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Mes gains', style: TextStyle(fontWeight: FontWeight.w800)),
    ),
    body: Loader(
      refreshPath: '/gains',
      load: () => context.session.api.get('/courier/earnings'),
      builder: (c, d, reload) {
        final g = d['data'] as Map;
        final today = g['today'] as Map, week = g['week'] as Map, month = g['month'] as Map;
        final recent = (g['recent'] as List?) ?? [];
        final due = ((g['commission_due_xof'] ?? 0) as num);
        return PageBody(
          children: [
            HeroBanner(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text('Gains nets du mois', style: TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(height: 4),
                  Text(Fmt.xof(month['net_xof']), style: const TextStyle(fontSize: 32, fontWeight: FontWeight.w800)),
                  Text('${month['missions']} course(s) · brut ${Fmt.xof(month['gross_xof'])}'),
                  const SizedBox(height: 16),
                  Row(
                    children: [
                      Expanded(child: PinkStat('Aujourd’hui', Fmt.xof(today['net_xof']))),
                      const SizedBox(width: 10),
                      Expanded(child: PinkStat('Cette semaine', Fmt.xof(week['net_xof']))),
                    ],
                  ),
                ],
              ),
            ),
            ProCard(
              children: [
                Row(
                  children: [
                    Container(
                      width: 44,
                      height: 44,
                      decoration: BoxDecoration(color: due > 0 ? C.warnSoft : C.successSoft, borderRadius: BorderRadius.circular(12)),
                      child: Icon(due > 0 ? Icons.account_balance_outlined : Icons.check_circle_outline, color: due > 0 ? C.warn : C.success),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Text('Commission due à la plateforme', style: TextStyle(color: C.muted, fontSize: 13)),
                          Text(Fmt.xof(due), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                        ],
                      ),
                    ),
                  ],
                ),
                if (due > 0)
                  const Padding(
                    padding: EdgeInsets.only(top: 10),
                    child: Text('Sur les courses encaissées en espèces : le mode de reversement vous est communiqué par la plateforme.', style: TextStyle(color: C.muted, fontSize: 13)),
                  ),
              ],
            ),
            ProCard(
              title: 'Dernières courses livrées',
              icon: Icons.receipt_long_outlined,
              children: [
                if (recent.isEmpty) const Empty(title: 'Aucune course livrée', icon: Icons.payments_outlined),
                for (var i = 0; i < recent.length; i++) ...[
                  if (i > 0) const Divider(height: 1),
                  InkWell(
                    onTap: () => context.push('/missions/${recent[i]['id']}'),
                    child: Padding(
                      padding: const EdgeInsets.symmetric(vertical: 12),
                      child: Row(
                        children: [
                          Container(
                            width: 38,
                            height: 38,
                            decoration: BoxDecoration(color: C.successSoft, borderRadius: BorderRadius.circular(10)),
                            child: const Icon(Icons.check, color: C.success, size: 20),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text('${recent[i]['route']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                                Text('${recent[i]['reference']} · ${Fmt.dt(recent[i]['delivered_at'])}', style: const TextStyle(color: C.muted, fontSize: 12)),
                              ],
                            ),
                          ),
                          Column(
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              Text(
                                '+${Fmt.xof((recent[i]['price_xof'] as num) - (recent[i]['commission_xof'] as num))}',
                                style: const TextStyle(fontWeight: FontWeight.w800, color: C.success),
                              ),
                              Text('sur ${Fmt.xof(recent[i]['price_xof'])}', style: const TextStyle(color: C.muted, fontSize: 11)),
                            ],
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ],
            ),
          ],
        );
      },
    ),
  );
}
