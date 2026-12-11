import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// Gains : jour, semaine, mois (brut, commission, net) et commission due à la plateforme.
class EarningsScreen extends StatelessWidget {
  const EarningsScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Gains')),
    body: Loader(
      refreshPath: '/gains',
      load: () => context.session.api.get('/courier/earnings'),
      builder: (c, d, reload) {
        final g = d['data'] as Map;
        Widget period(String label, Map p) => Kpi(label, Fmt.xof(p['net_xof']), hint: '${p['missions']} course(s) · brut ${Fmt.xof(p['gross_xof'])}');
        final recent = (g['recent'] as List?) ?? [];
        return PageBody(
          children: [
            KpiGrid([period('Aujourd’hui', g['today'] as Map), period('Cette semaine', g['week'] as Map), period('Ce mois', g['month'] as Map),
              Kpi('Commission due', Fmt.xof(g['commission_due_xof']), hint: 'À reverser à la plateforme')]),
            if (((g['commission_due_xof'] ?? 0) as num) > 0)
              const Alert('Commission due sur les courses encaissées en espèces : le mode de reversement vous est communiqué par la plateforme.', tone: Tone.info),
            const H('Dernières courses livrées'),
            if (recent.isEmpty) const Empty(title: 'Aucune course livrée', icon: Icons.payments_outlined),
            for (final r in recent)
              Box(
                onTap: () => context.push('/missions/${r['id']}'),
                child: Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('${r['route']}'.replaceAll('→', '–'), style: const TextStyle(fontWeight: FontWeight.w600)),
                          Text('${r['reference']} · ${Fmt.dt(r['delivered_at'])}', style: const TextStyle(color: C.muted, fontSize: 13)),
                        ],
                      ),
                    ),
                    Column(
                      crossAxisAlignment: CrossAxisAlignment.end,
                      children: [
                        Text(Fmt.xof((r['price_xof'] as num) - (r['commission_xof'] as num)), style: const TextStyle(fontWeight: FontWeight.w700)),
                        Text('sur ${Fmt.xof(r['price_xof'])}', style: const TextStyle(color: C.muted, fontSize: 12)),
                      ],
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
