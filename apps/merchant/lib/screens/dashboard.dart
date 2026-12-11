import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'batches.dart';

/// Cloche avec compteur non lus → B17.
class Bell extends StatelessWidget {
  const Bell({super.key});
  @override
  Widget build(BuildContext context) {
    final n = SessionScope.of(context).unread;
    return IconButton(
      tooltip: n > 0 ? 'Notifications, $n non lue(s)' : 'Notifications',
      onPressed: () => context.push('/notifications'),
      icon: Badge(
        isLabelVisible: n > 0,
        backgroundColor: C.primary,
        label: Text('$n'),
        child: const Icon(Icons.notifications_none),
      ),
    );
  }
}

// ---------- B02 ----------
class DashboardScreen extends StatelessWidget {
  const DashboardScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final initials = '${s.user['name'] ?? '?'}'
        .trim()
        .split(RegExp(r'\s+'))
        .take(2)
        .map((w) => w.isEmpty ? '' : w[0].toUpperCase())
        .join();
    return Scaffold(
      appBar: AppBar(
        titleSpacing: 16,
        title: Row(
          children: [
            CircleAvatar(
              radius: 18,
              backgroundColor: C.primarySoft,
              child: Text(
                initials,
                style: const TextStyle(
                  color: C.plum,
                  fontWeight: FontWeight.w700,
                  fontSize: 13,
                ),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    '${s.org['name'] ?? ''}',
                    overflow: TextOverflow.ellipsis,
                  ),
                  Text(
                    "Aujourd'hui",
                    style: const TextStyle(
                      fontSize: 12,
                      color: C.muted,
                      fontWeight: FontWeight.w400,
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
        actions: const [Bell()],
      ),
      body: Loader(
        refreshPath: '/aujourdhui',
        load: () async {
          final d = await s.api.get('/merchant/dashboard') as Map;
          s.reload();
          return d;
        },
        builder: (c, d, reload) {
          final k = d['kpis'] as Map;
          final batches = d['batches'] as List;
          final exc = d['exceptions'] as List;
          return PageBody(
            children: [
              if (s.org['status'] == 'suspended')
                const Alert(
                  'Compte suspendu par le transporteur : consultation et assistance uniquement.',
                  tone: Tone.error,
                ),
              for (final x in s.carriers.where(
                (x) => x['usable'] != true && x['status'] != 'approved',
              ))
                Alert(
                  'Relation avec ${x['name']} : ${x['status'] == 'suspended' ? 'suspendue' : 'non active'}${x['reason'] != null ? ' (${x['reason']})' : ''}.',
                  tone: Tone.warn,
                ),
              KpiGrid([
                Kpi('Colis du jour', Fmt.int_(k['today'])),
                Kpi(
                  'En transit',
                  Fmt.int_(k['in_transit']),
                  onTap: () => c.go('/lots'),
                ),
                Kpi('Livrés aujourd’hui', Fmt.int_(k['delivered_today'])),
                Kpi(
                  'Dépenses du mois',
                  Fmt.xof(k['spend_month_xof']),
                  onTap: s.can('invoices.read')
                      ? () => c.push('/depenses')
                      : null,
                ),
              ]),
              if (s.can('shipments.create'))
                Box(
                  onTap: () => c.push('/expedier'),
                  child: const ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: Icon(Icons.delivery_dining, color: C.primary),
                    title: Text('Livreur à la demande'),
                    subtitle: Text('Proposez votre prix : un livreur proche accepte et vient chercher le colis.'),
                    trailing: Icon(Icons.chevron_right),
                  ),
                ),
              Container(
                margin: const EdgeInsets.only(bottom: 12),
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  gradient: const LinearGradient(colors: [C.plum, C.heroEnd]),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Expédiez en lot',
                      style: TextStyle(
                        color: Colors.white,
                        fontSize: 18,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: 4),
                    const Text(
                      'Importez un fichier CSV ou saisissez vos colis, obtenez un devis et réservez la collecte.',
                      style: TextStyle(color: Colors.white),
                    ),
                    const SizedBox(height: 12),
                    if (s.can('shipments.create'))
                      Row(
                        children: [
                          Expanded(
                            child: Btn(
                              'Nouveau lot',
                              icon: Icons.add,
                              onPressed: () => c.push('/lots/nouveau'),
                            ),
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Btn(
                              'Envoyer un colis',
                              kind: K.o,
                              onPressed: () => c.push('/envoyer'),
                            ),
                          ),
                        ],
                      ),
                  ],
                ),
              ),
              Row(
                children: [
                  if (s.can('cod.read'))
                    Expanded(
                      child: Btn(
                        'Encaissements${(k['cod_expected_xof'] ?? 0) > 0 ? ' · ${Fmt.xof(k['cod_expected_xof'])}' : ''}',
                        kind: K.t,
                        onPressed: () => c.push('/encaissements'),
                      ),
                    ),
                  Expanded(
                    child: Btn(
                      'Voir les lots',
                      kind: K.o,
                      onPressed: () => c.go('/lots'),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              if (exc.isNotEmpty) ...[
                const H('Exceptions à traiter'),
                for (final x in exc) ShipmentTile(x, warn: true),
              ],
              H(
                'Lots actifs',
                trailing: TextButton(
                  onPressed: () => c.go('/lots'),
                  child: const Text('Tout voir'),
                ),
              ),
              if (batches.isEmpty)
                Empty(
                  title: 'Aucun lot actif',
                  text: 'Créez votre premier lot pour expédier plusieurs colis en une collecte.',
                  icon: Icons.inventory_2_outlined,
                  action: s.can('shipments.create')
                      ? Btn(
                          'Nouveau lot',
                          full: false,
                          onPressed: () => c.push('/lots/nouveau'),
                        )
                      : null,
                )
              else
                for (final b in batches) BatchTile(b),
            ],
          );
        },
      ),
    );
  }
}
