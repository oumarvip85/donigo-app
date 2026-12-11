import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

const batchStatus = {
  'draft': 'Brouillon',
  'quoted': 'Devis prêt',
  'confirmed': 'Réservé',
  'cancelled': 'Annulé',
};
Tone batchTone(String s) => switch (s) {
  'confirmed' => Tone.success,
  'quoted' => Tone.primary,
  'cancelled' => Tone.error,
  _ => Tone.neutral,
};

String batchRoute(Map b) =>
    b['status'] == 'confirmed' || b['status'] == 'cancelled'
    ? '/lots/${b['id']}'
    : b['status'] == 'quoted'
    ? '/lots/${b['id']}/devis'
    : '/lots/${b['id']}/verification';

class BatchTile extends StatelessWidget {
  const BatchTile(this.b, {super.key});
  final Map b;
  @override
  Widget build(BuildContext context) {
    final p = b['progress'] as Map?;
    return Box(
      onTap: () => context.push(batchRoute(b)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  '${b['name']}',
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
              Pill(
                batchStatus[b['status']] ?? '${b['status']}',
                tone: batchTone('${b['status']}'),
              ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            '${b['reference']} · ${b['carrier']} · ${b['lines']} colis${(b['invalid'] ?? 0) > 0 ? ' · ${b['invalid']} à corriger' : ''}',
            style: const TextStyle(color: C.muted, fontSize: 13),
          ),
          if (b['slot'] != null)
            Text(
              'Collecte ${Fmt.date(b['slot']['date'])} ${b['slot']['start']}–${b['slot']['end']}',
              style: const TextStyle(color: C.muted, fontSize: 13),
            ),
          if (p != null && (p['total'] ?? 0) > 0) ...[
            const SizedBox(height: 8),
            Progress(p),
          ],
        ],
      ),
    );
  }
}

/// Barre de progression multicolore avec légende (statut toujours écrit, pas seulement la couleur).
class Progress extends StatelessWidget {
  const Progress(this.p, {super.key});
  final Map p;
  @override
  Widget build(BuildContext context) {
    final total = (p['total'] as num).toDouble();
    final parts = [
      ('Livrés', p['delivered'] as num, C.success),
      ('En route', p['in_transit'] as num, C.info),
      ('En attente', p['waiting'] as num, C.switchOff),
      ('Incidents', p['incidents'] as num, C.warn),
      ('Annulés', p['cancelled'] as num, C.error),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        ClipRRect(
          borderRadius: BorderRadius.circular(4),
          child: Row(
            children: [
              for (final x in parts)
                if (x.$2 > 0)
                  Expanded(
                    flex: (x.$2 * 1000 ~/ total).clamp(1, 1000),
                    child: Container(
                      height: 8,
                      margin: const EdgeInsets.only(right: 2),
                      color: x.$3,
                    ),
                  ),
            ],
          ),
        ),
        const SizedBox(height: 6),
        Wrap(
          spacing: 12,
          runSpacing: 4,
          children: [
            for (final x in parts)
              if (x.$2 > 0)
                Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Container(
                      width: 8,
                      height: 8,
                      decoration: BoxDecoration(
                        color: x.$3,
                        shape: BoxShape.circle,
                      ),
                    ),
                    const SizedBox(width: 4),
                    Text(
                      '${x.$1} ${x.$2}',
                      style: const TextStyle(fontSize: 12),
                    ),
                  ],
                ),
          ],
        ),
      ],
    );
  }
}

class ShipmentTile extends StatelessWidget {
  const ShipmentTile(this.s, {super.key, this.warn = false});
  final Map s;
  final bool warn;
  @override
  Widget build(BuildContext context) => Box(
    onTap: () => context.push('/colis/${s['id']}'),
    padding: const EdgeInsets.all(12),
    child: Row(
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                '${s['reference']} · ${s['recipient']}',
                style: const TextStyle(fontWeight: FontWeight.w600),
                overflow: TextOverflow.ellipsis,
              ),
              Text(
                '${s['commune'] ?? s['destination'] ?? ''} · ${Fmt.dt(s['created_at'])}${(s['cod_xof'] ?? 0) > 0 ? ' · COD ${Fmt.xof(s['cod_xof'])}' : ''}',
                style: const TextStyle(color: C.muted, fontSize: 12),
              ),
            ],
          ),
        ),
        const SizedBox(width: 8),
        Pill(
          s['incident'] == true ? 'Incident' : '${s['status_label']}',
          tone: s['incident'] == true || warn
              ? Tone.warn
              : shipmentTone('${s['status']}'),
        ),
      ],
    ),
  );
}

// ---------- B09 ----------
class BatchesScreen extends StatefulWidget {
  const BatchesScreen({super.key});
  @override
  State<BatchesScreen> createState() => _BatchesScreenState();
}

class _BatchesScreenState extends State<BatchesScreen> {
  String view = 'batches', status = '', q = '';
  final key = GlobalKey<LoaderState>();
  final search = TextEditingController();

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: const Text('Lots et colis'),
        actions: [
          IconButton(
            tooltip: 'Étiquettes',
            icon: const Icon(Icons.qr_code_2),
            onPressed: s.can('labels.print')
                ? () => context.push('/etiquettes')
                : null,
          ),
        ],
      ),
      floatingActionButton: s.can('shipments.create')
          ? FloatingActionButton.extended(
              backgroundColor: C.primary,
              foregroundColor: Colors.white,
              onPressed: () => context.push('/lots/nouveau'),
              icon: const Icon(Icons.add),
              label: const Text('Nouveau lot'),
            )
          : null,
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
            child: Column(
              children: [
                TextField(
                  controller: search,
                  decoration: InputDecoration(
                    hintText: 'Rechercher (référence, nom, destinataire)',
                    prefixIcon: const Icon(Icons.search),
                    suffixIcon: q.isEmpty
                        ? null
                        : IconButton(
                            tooltip: 'Effacer',
                            icon: const Icon(Icons.close),
                            onPressed: () => setState(() {
                              q = '';
                              search.clear();
                            }),
                          ),
                  ),
                  onSubmitted: (v) => setState(() => q = v.trim()),
                ),
                const SizedBox(height: 8),
                Chips<String>(
                  items: const {'batches': 'Lots', 'shipments': 'Colis'},
                  value: view,
                  onChanged: (v) => setState(() {
                    view = v;
                    status = '';
                  }),
                ),
                Chips<String>(
                  items: view == 'batches'
                      ? const {
                          '': 'Actifs',
                          'draft': 'Brouillons',
                          'quoted': 'Devis',
                          'confirmed': 'Réservés',
                          'cancelled': 'Annulés',
                        }
                      : const {
                          '': 'Tous',
                          'waiting': 'En attente',
                          'in_transit': 'En route',
                          'delivered': 'Livrés',
                          'incident': 'Incidents',
                          'cancelled': 'Annulés / retournés',
                        },
                  value: status,
                  onChanged: (v) => setState(() => status = v),
                ),
              ],
            ),
          ),
          Expanded(
            child: Loader(
              key: ValueKey('$view|$status|$q'),
              refreshPath: '/lots',
              load: () => s.api.get(
                view == 'batches' ? '/merchant/batches' : '/merchant/shipments',
                {'status': status, 'q': q, 'per_page': 50},
              ),
              builder: (c, d, reload) {
                final rows = d['data'] as List;
                if (rows.isEmpty) {
                  return ListView(
                    children: [
                      Empty(
                        title: q.isNotEmpty || status.isNotEmpty
                            ? 'Aucun résultat'
                            : view == 'batches'
                            ? 'Aucun lot'
                            : 'Aucun colis',
                        text: q.isNotEmpty || status.isNotEmpty
                            ? 'Modifiez la recherche ou les filtres.'
                            : null,
                        action: q.isNotEmpty || status.isNotEmpty
                            ? Btn(
                                'Réinitialiser',
                                kind: K.t,
                                full: false,
                                onPressed: () => setState(() {
                                  q = '';
                                  status = '';
                                  search.clear();
                                }),
                              )
                            : null,
                      ),
                    ],
                  );
                }
                return PageBody(
                  children: [
                    Text(
                      '${d['meta']['total']} résultat(s)',
                      style: const TextStyle(color: C.muted),
                    ),
                    const SizedBox(height: 8),
                    for (final r in rows)
                      view == 'batches' ? BatchTile(r) : ShipmentTile(r),
                    const SizedBox(height: 72),
                  ],
                );
              },
            ),
          ),
        ],
      ),
    );
  }
}

// ---------- B09 détail d'un lot réservé ----------
class BatchScreen extends StatefulWidget {
  const BatchScreen({super.key, required this.id});
  final String id;
  @override
  State<BatchScreen> createState() => _BatchScreenState();
}

class _BatchScreenState extends State<BatchScreen> {
  String status = '';
  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Suivi du lot')),
      body: Loader(
        key: ValueKey(status),
        load: () async => [
          await s.api.get('/merchant/batches/${widget.id}'),
          await s.api.get('/merchant/shipments', {
            'batch': widget.id,
            'status': status,
            'per_page': 100,
          }),
        ],
        builder: (c, d, reload) {
          final b = d[0]['data'] as Map;
          final rows = d[1]['data'] as List;
          final p = b['progress'] as Map?;
          return PageBody(
            children: [
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            '${b['name']}',
                            style: const TextStyle(
                              fontSize: 18,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ),
                        Pill(
                          batchStatus[b['status']] ?? '',
                          tone: batchTone('${b['status']}'),
                        ),
                      ],
                    ),
                    Text(
                      '${b['reference']} · ${b['carrier']}',
                      style: const TextStyle(color: C.muted),
                    ),
                    if (b['slot'] != null)
                      Text(
                        'Collecte ${Fmt.date(b['slot']['date'])} ${b['slot']['start']}–${b['slot']['end']} · ${b['pickup_label']}',
                        style: const TextStyle(color: C.muted),
                      ),
                    if (b['total_xof'] != null)
                      KV('Montant', Fmt.xof(b['total_xof']), bold: true),
                  ],
                ),
              ),
              if (p != null) ...[
                KpiGrid([
                  Kpi('Total', '${p['total']}'),
                  Kpi('En route', '${p['in_transit']}'),
                  Kpi('Livrés', '${p['delivered']}'),
                  Kpi('Incidents', '${p['incidents']}'),
                ]),
                Box(child: Progress(p)),
              ],
              if (b['status'] == 'confirmed' && s.can('labels.print'))
                Btn(
                  'Voir les étiquettes',
                  kind: K.o,
                  icon: Icons.qr_code_2,
                  onPressed: () => c.push('/etiquettes?lot=${b['id']}'),
                ),
              const SizedBox(height: 8),
              Chips<String>(
                items: const {
                  '': 'Tous',
                  'waiting': 'En attente',
                  'in_transit': 'En route',
                  'delivered': 'Livrés',
                  'incident': 'Incidents',
                },
                value: status,
                onChanged: (v) => setState(() => status = v),
              ),
              if (rows.isEmpty)
                const Empty(title: 'Aucun colis pour ce filtre')
              else
                for (final r in rows) ShipmentTile(r),
            ],
          );
        },
      ),
    );
  }
}
