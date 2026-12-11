import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/files.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

// ---------- B10 ----------
class ShipmentScreen extends StatelessWidget {
  const ShipmentScreen({super.key, required this.id});
  final String id;

  static const stages = {
    'pickup': 'Collecte',
    'delivery': 'Remise',
    'return': 'Retour',
  };
  static const codStatus = {
    'expected': 'À encaisser',
    'collected': 'Encaissé',
    'remitted': 'Remis au transporteur',
    'reconciled': 'Disponible',
    'settled': 'Reversé',
    'discrepancy': 'Écart en analyse',
  };

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Détail du colis')),
      body: Loader(
        load: () => s.api.get('/merchant/shipments/$id'),
        builder: (c, d, reload) {
          final x = d['data'] as Map;
          final tl = (x['timeline'] as List).cast<Map>();
          return PageBody(
            children: [
              Container(
                padding: const EdgeInsets.all(16),
                margin: const EdgeInsets.only(bottom: 12),
                decoration: BoxDecoration(
                  gradient: const LinearGradient(colors: [C.plum, C.heroEnd]),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      '${x['reference']}',
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 20,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: 6),
                    Text(
                      '${x['status_label']}${x['incident'] == true ? ' · incident en cours' : ''}',
                      style: const TextStyle(color: Colors.white),
                    ),
                    if (x['batch'] != null)
                      Text(
                        'Lot ${x['batch']}',
                        style: const TextStyle(
                          color: Colors.white70,
                          fontSize: 13,
                        ),
                      ),
                  ],
                ),
              ),
              Box(
                child: Column(
                  children: [
                    KV(
                      'Destinataire',
                      '${x['recipient']} · ${x['recipient_phone'] ?? ''}',
                    ),
                    KV(
                      'Adresse',
                      '${x['destination']}${x['commune'] != null ? ', ${x['commune']}' : ''}',
                    ),
                    KV('Collecte', '${x['origin'] ?? '—'}'),
                    KV(
                      'Poids',
                      x['weight_g'] != null ? '${x['weight_g']} g' : '—',
                    ),
                    if (x['content'] != null) KV('Contenu', '${x['content']}'),
                    KV(
                      'Livreur',
                      x['courier'] != null
                          ? '${x['courier']['first_name']}'
                          : 'Non attribué',
                    ),
                    if (x['position'] != null)
                      KV(
                        'Dernière position',
                        Fmt.dt(x['position']['recorded_at']),
                      ),
                    KV(
                      'Frais de transport',
                      Fmt.xof(x['price_xof']),
                      bold: true,
                    ),
                    KV(
                      'Facturation',
                      x['billing_mode'] == 'invoice'
                          ? 'Sur facture'
                          : x['payment_status'] == 'awaiting'
                          ? 'En attente de paiement'
                          : '${x['payment_status'] ?? '—'}',
                    ),
                    if (x['cod'] != null)
                      KV(
                        'Encaissement',
                        '${Fmt.xof(x['cod']['expected_xof'])} · ${codStatus[x['cod']['status']] ?? x['cod']['status']}',
                      ),
                    if ((x['attempts'] ?? 0) > 0)
                      KV('Tentatives', '${x['attempts']}'),
                  ],
                ),
              ),
              Btn(
                'Suivre sur la carte',
                icon: Icons.map_outlined,
                onPressed: null,
              ),
              const Padding(
                padding: EdgeInsets.only(top: 4, bottom: 8),
                child: Text(
                  'Carte indisponible : aucun fournisseur cartographique configuré (BLOQUÉ). Statut et dernière position horodatée affichés ci-dessus.',
                  style: TextStyle(color: C.muted, fontSize: 12),
                ),
              ),
              Row(
                children: [
                  if (s.can('support.use'))
                    Expanded(
                      child: Btn(
                        'Contacter le support',
                        kind: K.o,
                        onPressed: () => c.push(
                          x['ticket'] != null
                              ? '/assistance/${x['ticket']}'
                              : '/assistance/nouveau?colis=${x['id']}',
                        ),
                      ),
                    ),
                  if (s.can('labels.print') && x['label'] == true) ...[
                    const SizedBox(width: 8),
                    Expanded(
                      child: Btn(
                        'Étiquette',
                        kind: K.t,
                        icon: Icons.qr_code_2,
                        onPressed: () => c.push('/etiquettes?colis=${x['id']}'),
                      ),
                    ),
                  ],
                ],
              ),
              const H('Suivi'),
              Box(
                child: Column(
                  children: [
                    for (final (i, e) in tl.indexed)
                      Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Column(
                            children: [
                              Icon(
                                i == tl.length - 1
                                    ? Icons.radio_button_checked
                                    : Icons.check_circle,
                                size: 18,
                                color: i == tl.length - 1
                                    ? C.primary
                                    : C.success,
                              ),
                              if (i < tl.length - 1)
                                Container(
                                  width: 2,
                                  height: 28,
                                  color: C.border,
                                ),
                            ],
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  '${e['label']}',
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                                Text(
                                  Fmt.dt(e['at']),
                                  style: const TextStyle(
                                    color: C.muted,
                                    fontSize: 12,
                                  ),
                                ),
                                if (e['note'] != null)
                                  Text(
                                    '${e['note']}',
                                    style: const TextStyle(fontSize: 13),
                                  ),
                                const SizedBox(height: 8),
                              ],
                            ),
                          ),
                        ],
                      ),
                  ],
                ),
              ),
              if ((x['incidents'] as List).isNotEmpty) ...[
                const H('Incidents'),
                for (final i in x['incidents'] as List)
                  Box(
                    child: Row(
                      children: [
                        Expanded(
                          child: Text('${i['type']} · ${Fmt.dt(i['at'])}'),
                        ),
                        Pill(
                          i['status'] == 'resolved' ? 'Résolu' : 'Ouvert',
                          tone: i['status'] == 'resolved'
                              ? Tone.success
                              : Tone.warn,
                        ),
                      ],
                    ),
                  ),
              ],
              if ((x['proofs'] as List).isNotEmpty) ...[
                const H('Preuves'),
                for (final p in x['proofs'] as List)
                  Box(
                    onTap: () async {
                      final f = await act(
                        c,
                        () => s.api.download(
                          '/merchant/shipments/$id/proofs/${p['id']}',
                        ),
                      );
                      if (f != null) await openDownload(f);
                    },
                    child: Row(
                      children: [
                        const Icon(Icons.photo_outlined, color: C.muted),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            '${stages[p['stage']] ?? p['stage']} · ${p['type']} · ${Fmt.dt(p['at'])}',
                          ),
                        ),
                        const Icon(Icons.download, color: C.primary),
                      ],
                    ),
                  ),
              ],
              const Padding(
                padding: EdgeInsets.only(top: 8),
                child: Text(
                  'La conversation directe avec le livreur sera disponible avec l’application livreur ; utilisez le support en attendant.',
                  style: TextStyle(color: C.muted, fontSize: 12),
                ),
              ),
            ],
          );
        },
      ),
    );
  }
}

// ---------- B11 ----------
class LabelsScreen extends StatefulWidget {
  const LabelsScreen({super.key, this.batch, this.ids});
  final String? batch;
  final List<String>? ids;
  @override
  State<LabelsScreen> createState() => _LabelsScreenState();
}

class _LabelsScreenState extends State<LabelsScreen> {
  String? batch;
  final Set<String> sel = {};
  bool busy = false, init = false;

  @override
  void initState() {
    super.initState();
    batch = widget.batch;
    sel.addAll(widget.ids ?? const []);
  }

  Future<void> download() async {
    setState(() => busy = true);
    final f = await act(
      context,
      () => context.session.api.download(
        '/merchant/labels',
        postBody: {'shipments': sel.toList()},
      ),
    );
    setState(() => busy = false);
    if (f != null) await openDownload(f);
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Étiquettes')),
      body: Loader(
        key: ValueKey(batch),
        load: () async => [
          await s.api.get('/merchant/batches', {
            'status': 'confirmed',
            'per_page': 50,
          }),
          await s.api.get('/merchant/shipments', {
            'batch': batch,
            'per_page': 100,
          }),
        ],
        builder: (c, d, reload) {
          final batches = (d[0]['data'] as List).cast<Map>();
          final rows = (d[1]['data'] as List)
              .cast<Map>()
              .where(
                (x) =>
                    x['label'] == true &&
                    ![
                      'CANCELLED',
                      'DELIVERED',
                      'RETURNED',
                    ].contains(x['status']),
              )
              .toList();
          if (!init && widget.batch != null) {
            sel.addAll(rows.map((x) => '${x['id']}'));
            init = true;
          }
          final first = rows.where((x) => sel.contains(x['id'])).firstOrNull;
          return PageBody(
            bottom: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Btn(
                  'Télécharger les étiquettes (${sel.length})',
                  icon: Icons.download,
                  loading: busy,
                  onPressed: sel.isEmpty ? null : download,
                ),
                Btn(
                  'Imprimer',
                  kind: K.o,
                  icon: Icons.print_outlined,
                  onPressed: sel.isEmpty || busy ? null : download,
                ),
              ],
            ),
            children: [
              Select<String>(
                'Lot',
                items: {
                  '': 'Tous les colis récents',
                  for (final b in batches)
                    '${b['id']}': '${b['reference']} · ${b['name']}',
                },
                value: batch ?? '',
                onChanged: (v) => setState(() {
                  batch = v == '' ? null : v;
                  sel.clear();
                  init = false;
                }),
              ),
              if (first != null)
                Box(
                  child: Row(
                    children: [
                      Container(
                        width: 72,
                        height: 72,
                        decoration: BoxDecoration(
                          border: Border.all(color: C.text, width: 2),
                          borderRadius: BorderRadius.circular(4),
                        ),
                        child: const Icon(Icons.qr_code_2, size: 56),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${first['reference']}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w800,
                                fontSize: 16,
                              ),
                            ),
                            Text(
                              '${first['recipient']} · ${first['commune'] ?? ''}',
                            ),
                            Text(
                              '${first['destination'] ?? ''}',
                              style: const TextStyle(
                                color: C.muted,
                                fontSize: 12,
                              ),
                            ),
                            if ((first['cod_xof'] ?? 0) > 0)
                              Text(
                                'À encaisser : ${Fmt.xof(first['cod_xof'])}',
                                style: const TextStyle(
                                  color: C.warn,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            const Text(
                              'Aperçu : le PDF contient le QR opaque réel (code non devinable, aucune donnée privée).',
                              style: TextStyle(color: C.muted, fontSize: 11),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
              Row(
                children: [
                  Expanded(
                    child: Text(
                      '${rows.length} colis',
                      style: const TextStyle(color: C.muted),
                    ),
                  ),
                  TextButton(
                    onPressed: () => setState(
                      () => sel.length == rows.length
                          ? sel.clear()
                          : sel.addAll(rows.map((x) => '${x['id']}')),
                    ),
                    child: Text(
                      sel.length == rows.length && rows.isNotEmpty
                          ? 'Tout désélectionner'
                          : 'Tout sélectionner',
                    ),
                  ),
                ],
              ),
              if (rows.isEmpty)
                const Empty(
                  title: 'Aucune étiquette disponible',
                  text:
                      'Les étiquettes sont générées pour les colis confirmés.',
                  icon: Icons.qr_code_2,
                ),
              for (final x in rows)
                CheckboxListTile(
                  value: sel.contains(x['id']),
                  onChanged: (v) => setState(
                    () => v == true
                        ? sel.add('${x['id']}')
                        : sel.remove('${x['id']}'),
                  ),
                  controlAffinity: ListTileControlAffinity.leading,
                  title: Text('${x['reference']} · ${x['recipient']}'),
                  subtitle: Text(
                    '${x['commune'] ?? ''} · ${x['status_label']}',
                  ),
                  secondary: Pill(
                    '${x['status_label']}',
                    tone: shipmentTone('${x['status']}'),
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}
