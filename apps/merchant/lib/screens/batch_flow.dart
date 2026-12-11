import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/files.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

Future<Map> loadOptions(BuildContext c) async =>
    await c.session.api.get('/merchant/options') as Map;

Map? carrierOf(Map opts, String? id) => (opts['carriers'] as List)
    .cast<Map>()
    .where((x) => x['id'] == id)
    .firstOrNull;

// ---------- B03 ----------
class NewBatchScreen extends StatefulWidget {
  const NewBatchScreen({super.key});
  @override
  State<NewBatchScreen> createState() => _NewBatchScreenState();
}

class _NewBatchScreenState extends State<NewBatchScreen> {
  final name = TextEditingController(),
      label = TextEditingController(),
      instr = TextEditingController();
  String? carrier, commune;
  String mode = 'csv';
  Picked? file;
  bool busy = false;
  Map<String, String> fields = {};
  String? err;

  Future<void> template() async {
    final d = await act(
      context,
      () => context.session.api.download('/merchant/batches/template'),
    );
    if (d != null) await openDownload(d);
  }

  Future<void> create() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    final api = context.session.api;
    try {
      final b = await api.post('/merchant/batches', {
        'carrier': carrier,
        'name': name.text.trim(),
        'pickup_label': label.text.trim(),
        'pickup_commune': commune,
        'pickup_instructions': instr.text.trim().isEmpty
            ? null
            : instr.text.trim(),
      }) as Map;
      final id = b['data']['id'];
      if (mode == 'csv' && file != null) {
        try {
          await api.multipart('/merchant/batches/$id/import', {}, [
            UploadFile('file', file!.name, file!.bytes),
          ]);
        } on ApiError catch (e) {
          if (mounted)
            toast(
              context,
              'Lot créé, import refusé : ${e.message}',
              error: true,
            );
        }
      }
      if (mounted) context.pushReplacement('/lots/$id/verification');
    } on ApiError catch (e) {
      setState(() {
        err = e.message;
        fields = e.fields;
      });
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Nouveau lot')),
      body: Loader(
        load: () => loadOptions(context),
        builder: (c, opts, reload) {
          final carriers = (opts['carriers'] as List).cast<Map>();
          if (carriers.isEmpty)
            return ListView(
              children: const [
                Empty(
                  title: 'Aucun transporteur actif',
                  text: 'Votre relation commerciale doit être approuvée avant d’expédier.',
                  icon: Icons.local_shipping_outlined,
                ),
              ],
            );
          carrier ??= carriers.first['id'];
          final cur = carrierOf(opts, carrier)!;
          final communes = (cur['communes'] as List).cast<String>();
          return PageBody(
            bottom: Btn(
              'Vérifier le lot',
              loading: busy,
              onPressed:
                  name.text.trim().isEmpty ||
                      commune == null ||
                      label.text.trim().isEmpty ||
                      (mode == 'csv' && file == null)
                  ? null
                  : create,
            ),
            children: [
              if (err != null) Alert(err!, tone: Tone.error),
              Field(
                'Nom du lot',
                controller: name,
                hint: 'ex. Commandes du lundi',
                error: fields['name'],
                required: true,
                onChanged: (_) => setState(() {}),
              ),
              if (carriers.length > 1)
                Select<String>(
                  'Transporteur',
                  items: {
                    for (final x in carriers) '${x['id']}': '${x['name']}',
                  },
                  value: carrier,
                  onChanged: (v) => setState(() {
                    carrier = v;
                    commune = null;
                  }),
                  required: true,
                ),
              Field(
                'Adresse de collecte',
                controller: label,
                hint: 'Boutique, entrepôt, repère',
                error: fields['pickup_label'],
                required: true,
                onChanged: (_) => setState(() {}),
              ),
              Select<String>(
                'Commune de collecte',
                items: {for (final x in communes) x: x},
                value: commune,
                onChanged: (v) => setState(() => commune = v),
                error: fields['pickup_commune'],
                required: true,
                hint: communes.isEmpty ? 'Aucune commune couverte' : 'Choisir',
              ),
              Field(
                'Instructions d’accès (facultatif)',
                controller: instr,
                hint: 'Quai, étage, contact sur place',
                lines: 2,
              ),
              const H('Colis'),
              Choice(
                title: 'Importer un fichier CSV',
                subtitle:
                    'Jusqu’à ${opts['max_lines']} lignes, séparateur ; ou ,',
                selected: mode == 'csv',
                onTap: () => setState(() => mode = 'csv'),
              ),
              Choice(
                title: 'Saisie manuelle',
                subtitle: 'Ajoutez les colis un par un à l’étape suivante',
                selected: mode == 'manual',
                onTap: () => setState(() => mode = 'manual'),
              ),
              if (mode == 'csv') ...[
                InkWell(
                  onTap: () async {
                    final f = await pickFile(['csv', 'txt']);
                    if (f != null) setState(() => file = f);
                  },
                  borderRadius: BorderRadius.circular(12),
                  child: Container(
                    padding: const EdgeInsets.all(24),
                    decoration: BoxDecoration(
                      color: C.surface,
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(
                        color: C.primary,
                        style: BorderStyle.solid,
                      ),
                    ),
                    child: Column(
                      children: [
                        const Icon(
                          Icons.upload_file,
                          color: C.primary,
                          size: 32,
                        ),
                        const SizedBox(height: 6),
                        Text(
                          file == null ? 'Importer un fichier' : file!.name,
                          style: const TextStyle(fontWeight: FontWeight.w600),
                        ),
                        Text(
                          file == null
                              ? 'Colonnes : ${(opts['csv_header'] as List).join(', ')}'
                              : '${(file!.bytes.length / 1024).ceil()} Ko',
                          textAlign: TextAlign.center,
                          style: const TextStyle(color: C.muted, fontSize: 12),
                        ),
                      ],
                    ),
                  ),
                ),
                Btn(
                  'Télécharger le modèle',
                  kind: K.t,
                  icon: Icons.download,
                  onPressed: template,
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}

// ---------- B04 ----------
class BatchReviewScreen extends StatefulWidget {
  const BatchReviewScreen({super.key, required this.id});
  final String id;
  @override
  State<BatchReviewScreen> createState() => _BatchReviewScreenState();
}

class _BatchReviewScreenState extends State<BatchReviewScreen> {
  final key = GlobalKey<LoaderState>();
  bool busy = false;

  Future<void> importMore() async {
    final f = await pickFile(['csv', 'txt']);
    if (f == null || !mounted) return;
    setState(() => busy = true);
    await act(
      context,
      () => context.session.api.multipart(
        '/merchant/batches/${widget.id}/import',
        {},
        [UploadFile('file', f.name, f.bytes)],
      ),
      success: 'Lignes importées et vérifiées.',
    );
    setState(() => busy = false);
    key.currentState?.reload();
  }

  Future<void> cancel() async {
    if (!await confirm(
      context,
      title: 'Annuler le lot',
      body: 'Le lot et ses lignes ne pourront plus être confirmés.',
      ok: 'Annuler le lot',
    ))
      return;
    if (!mounted) return;
    final r = await act(
      context,
      () => context.session.api.post('/merchant/batches/${widget.id}/cancel'),
      success: 'Lot annulé.',
    );
    if (r != null && mounted) context.go('/lots');
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: const Text('Vérification du lot'),
        actions: [
          IconButton(
            tooltip: 'Annuler le lot',
            icon: const Icon(Icons.delete_outline),
            onPressed: cancel,
          ),
        ],
      ),
      body: Loader(
        key: key,
        load: () => s.api.get('/merchant/batches/${widget.id}'),
        builder: (c, d, reload) {
          final b = d['data'] as Map;
          if (b['status'] == 'confirmed') {
            WidgetsBinding.instance.addPostFrameCallback(
              (_) => c.pushReplacement('/lots/${b['id']}'),
            );
            return const SizedBox();
          }
          final items = (b['items'] as List).cast<Map>();
          final invalid = items.where((x) => x['status'] == 'invalid').toList();
          final ready = items.length - invalid.length;
          return PageBody(
            bottom: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                if (invalid.isNotEmpty)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: Btn(
                      'Corriger ${invalid.length} ligne(s)',
                      kind: K.o,
                      onPressed: () async {
                        await c.push(
                          '/lots/${b['id']}/ligne/${invalid.first['no']}',
                        );
                        reload();
                      },
                    ),
                  ),
                Btn(
                  'Continuer',
                  onPressed: invalid.isEmpty && items.isNotEmpty
                      ? () async {
                          await c.push('/lots/${b['id']}/devis');
                          reload();
                        }
                      : null,
                ),
              ],
            ),
            children: [
              Text(
                '${b['name']} · ${b['reference']}',
                style: const TextStyle(
                  fontWeight: FontWeight.w700,
                  fontSize: 16,
                ),
              ),
              Text(
                'Collecte : ${b['pickup_label']}, ${b['pickup_commune']} · ${b['carrier']}',
                style: const TextStyle(color: C.muted),
              ),
              const SizedBox(height: 12),
              KpiGrid([
                Kpi('Prêts', '$ready'),
                Kpi('À corriger', '${invalid.length}'),
              ]),
              if (invalid.isNotEmpty)
                Alert(
                  'Lignes bloquantes : ${invalid.take(6).map((x) => '#${x['no']} (${(x['errors'] as Map).values.first})').join(' · ')}${invalid.length > 6 ? '…' : ''}',
                  tone: Tone.warn,
                ),
              Row(
                children: [
                  Expanded(
                    child: Btn(
                      'Ajouter une ligne',
                      kind: K.o,
                      icon: Icons.add,
                      onPressed: () async {
                        await c.push('/lots/${b['id']}/ligne/0');
                        reload();
                      },
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Btn(
                      'Importer un CSV',
                      kind: K.o,
                      icon: Icons.upload_file,
                      loading: busy,
                      onPressed: importMore,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 12),
              if (items.isEmpty)
                const Empty(
                  title: 'Lot vide',
                  text: 'Ajoutez des colis manuellement ou importez un fichier CSV.',
                ),
              for (final x in items)
                Box(
                  onTap: () async {
                    await c.push('/lots/${b['id']}/ligne/${x['no']}');
                    reload();
                  },
                  padding: const EdgeInsets.all(12),
                  child: Row(
                    children: [
                      CircleAvatar(
                        radius: 16,
                        backgroundColor: C.bg,
                        child: Text(
                          '${x['no']}',
                          style: const TextStyle(fontSize: 12, color: C.text),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${x['data']['recipient_name'] ?? '—'}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                            Text(
                              '${x['data']['destination_commune'] ?? '—'} · ${x['data']['template'] ?? 'sans gabarit'} · ${x['data']['weight_g'] ?? '?'} g${(x['data']['cod_amount_xof'] ?? 0) > 0 ? ' · COD ${Fmt.xof(x['data']['cod_amount_xof'])}' : ''}',
                              style: const TextStyle(
                                color: C.muted,
                                fontSize: 12,
                              ),
                            ),
                            if ((x['errors'] as Map).isNotEmpty)
                              Text(
                                (x['errors'] as Map).values.join(' '),
                                style: const TextStyle(
                                  color: C.error,
                                  fontSize: 12,
                                ),
                              ),
                            if ((x['warnings'] as Map).isNotEmpty)
                              Text(
                                (x['warnings'] as Map).values.join(' '),
                                style: const TextStyle(
                                  color: C.warn,
                                  fontSize: 12,
                                ),
                              ),
                          ],
                        ),
                      ),
                      Pill(
                        x['status'] == 'ready' ? 'Prêt' : 'Incomplet',
                        tone: x['status'] == 'ready' ? Tone.success : Tone.warn,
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
}

// ---------- B05 (et ajout manuel B03) ----------
class LineEditScreen extends StatefulWidget {
  const LineEditScreen({super.key, required this.id, required this.no});
  final String id;
  final int no;
  @override
  State<LineEditScreen> createState() => _LineEditScreenState();
}

class _LineEditScreenState extends State<LineEditScreen> {
  static const keys = [
    'external_ref',
    'recipient_name',
    'recipient_phone',
    'destination_label',
    'destination_commune',
    'template',
    'weight_g',
    'content',
    'declared_value_xof',
    'cod_amount_xof',
  ];
  final c = {for (final k in keys) k: TextEditingController()};
  String? commune, template;
  int? loadedNo;
  bool busy = false;
  Map errors = {}, warnings = {};

  void fill(Map line) {
    final d = line['data'] as Map;
    for (final k in keys) {
      c[k]!.text = d[k] == null ? '' : '${d[k]}';
    }
    commune = d['destination_commune'];
    template = d['template'];
    errors = line['errors'] as Map;
    warnings = line['warnings'] as Map;
    loadedNo = line['no'];
  }

  Map<String, dynamic> body() {
    int? n(String k) => c[k]!.text.trim().isEmpty
        ? null
        : int.tryParse(c[k]!.text.trim().replaceAll(RegExp(r'\s'), ''));
    String? t(String k) => c[k]!.text.trim().isEmpty ? null : c[k]!.text.trim();
    return {
      'external_ref': t('external_ref'),
      'recipient_name': t('recipient_name'),
      'recipient_phone': t('recipient_phone'),
      'destination_label': t('destination_label'),
      'destination_commune': commune,
      'template': template,
      'weight_g': n('weight_g') ?? t('weight_g'),
      'content': t('content'),
      'declared_value_xof': n('declared_value_xof') ?? t('declared_value_xof'),
      'cod_amount_xof': n('cod_amount_xof') ?? t('cod_amount_xof'),
    };
  }

  Future<void> save(Map b) async {
    setState(() => busy = true);
    final api = context.session.api;
    final r = await act(
      context,
      () async => widget.no == 0
          ? await api.post('/merchant/batches/${widget.id}/lines', {
              'lines': [body()],
            })
          : await api.put(
              '/merchant/batches/${widget.id}/lines/${widget.no}',
              body(),
            ),
    );
    setState(() => busy = false);
    if (r == null || !mounted) return;
    final items = (r['data']['items'] as List).cast<Map>();
    final line = widget.no == 0
        ? items.last
        : items.firstWhere((x) => x['no'] == widget.no);
    if ((line['errors'] as Map).isEmpty) {
      toast(context, 'Ligne enregistrée.');
      back(context, '/lots/${widget.id}/verification');
    } else {
      setState(() => fill(line));
      toast(
        context,
        'Ligne enregistrée, champs à corriger signalés.',
        error: true,
      );
      if (widget.no == 0)
        context.pushReplacement('/lots/${widget.id}/ligne/${line['no']}');
    }
  }

  Future<void> remove() async {
    if (!await confirm(
      context,
      title: 'Supprimer la ligne ${widget.no}',
      body: 'Le colis sera retiré du lot ; le devis éventuel est invalidé.',
      ok: 'Supprimer',
    ))
      return;
    if (!mounted) return;
    final r = await act(
      context,
      () => context.session.api.delete(
        '/merchant/batches/${widget.id}/lines/${widget.no}',
      ),
      success: 'Ligne supprimée.',
    );
    if (r != null && mounted) back(context, '/lots/${widget.id}/verification');
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.no == 0 ? 'Ajouter un colis' : 'Ligne ${widget.no}'),
      ),
      body: Loader(
        load: () async {
          final o = loadOptions(context);
          return [await s.api.get('/merchant/batches/${widget.id}'), await o];
        },
        builder: (ctx, d, reload) {
          final b = d[0]['data'] as Map;
          final opts = d[1] as Map;
          final items = (b['items'] as List).cast<Map>();
          final cur = (opts['carriers'] as List)
              .cast<Map>()
              .where((x) => x['id'] == b['carrier_id'])
              .firstOrNull;
          if (widget.no != 0 && loadedNo != widget.no) {
            final line = items.where((x) => x['no'] == widget.no).firstOrNull;
            if (line == null)
              return ListView(
                children: const [Empty(title: 'Ligne introuvable')],
              );
            fill(line);
          }
          final idx = items.indexWhere((x) => x['no'] == widget.no);
          final communes = ((cur?['communes'] as List?) ?? []).cast<String>();
          final tpls = (opts['templates'] as List).cast<Map>();
          final codOk = cur?['terms']?['cod_enabled'] == true;
          String? e(String k) => errors[k] as String?;
          return PageBody(
            bottom: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Btn(
                  widget.no == 0
                      ? 'Ajouter au lot'
                      : 'Enregistrer la correction',
                  loading: busy,
                  onPressed: () => save(b),
                ),
                if (widget.no != 0)
                  Btn('Supprimer la ligne', kind: K.t, onPressed: remove),
              ],
            ),
            children: [
              if (widget.no != 0)
                Row(
                  children: [
                    IconButton(
                      tooltip: 'Ligne précédente',
                      icon: const Icon(Icons.chevron_left),
                      onPressed: idx > 0
                          ? () => ctx.pushReplacement(
                              '/lots/${widget.id}/ligne/${items[idx - 1]['no']}',
                            )
                          : null,
                    ),
                    Expanded(
                      child: Text(
                        'Ligne ${idx + 1} sur ${items.length}',
                        textAlign: TextAlign.center,
                      ),
                    ),
                    IconButton(
                      tooltip: 'Ligne suivante',
                      icon: const Icon(Icons.chevron_right),
                      onPressed: idx < items.length - 1
                          ? () => ctx.pushReplacement(
                              '/lots/${widget.id}/ligne/${items[idx + 1]['no']}',
                            )
                          : null,
                    ),
                  ],
                ),
              if (errors.isNotEmpty)
                Alert(errors.values.join(' '), tone: Tone.error),
              if (warnings.isNotEmpty)
                Alert(warnings.values.join(' '), tone: Tone.warn),
              Field(
                'Référence commande',
                controller: c['external_ref'],
                error: e('external_ref'),
              ),
              Field(
                'Destinataire',
                controller: c['recipient_name'],
                error: e('recipient_name'),
                required: true,
              ),
              Field(
                'Téléphone',
                controller: c['recipient_phone'],
                keyboard: TextInputType.phone,
                hint: '+225XXXXXXXXXX ou 0XXXXXXXXX',
                error: e('recipient_phone'),
                required: true,
              ),
              Field(
                'Adresse / repère',
                controller: c['destination_label'],
                error: e('destination_label'),
                required: true,
              ),
              Select<String>(
                'Commune',
                items: {
                  for (final x in {...communes, ?commune})
                    x: communes.contains(x) ? x : '$x (hors couverture)',
                },
                value: commune,
                onChanged: (v) => setState(() => commune = v),
                error: e('destination_commune'),
                required: true,
              ),
              Select<String>(
                'Gabarit',
                items: {
                  '': 'Sans gabarit',
                  for (final t in tpls)
                    '${t['code']}': '${t['name']} (jusqu’à ${t['max_weight_g']} g)',
                },
                value: template ?? '',
                onChanged: (v) => setState(() => template = v == '' ? null : v),
                error: e('template'),
              ),
              Field(
                'Poids (g)',
                controller: c['weight_g'],
                keyboard: TextInputType.number,
                error: e('weight_g'),
                required: true,
              ),
              Field('Contenu', controller: c['content'], error: e('content')),
              Field(
                'Valeur déclarée (F CFA)',
                controller: c['declared_value_xof'],
                keyboard: TextInputType.number,
                error: e('declared_value_xof'),
              ),
              const H('Encaissement à la livraison (COD)'),
              if (!codOk)
                const Alert(
                  'Encaissement à la livraison non autorisé par vos conditions avec ce transporteur.',
                  tone: Tone.neutral,
                )
              else ...[
                Text(
                  'Plafond ${Fmt.xof(cur!['terms']['cod_limit_xof'])} · frais ${(cur['terms']['cod_fee_bps'] as num) / 100} % · espèces uniquement · transport payé par votre entreprise.',
                  style: const TextStyle(color: C.muted, fontSize: 13),
                ),
                const SizedBox(height: 8),
                Field(
                  'Montant à encaisser (F CFA)',
                  controller: c['cod_amount_xof'],
                  keyboard: TextInputType.number,
                  error: e('cod_amount_xof'),
                  help: 'Laisser vide si aucun encaissement.',
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}

// ---------- B06 ----------
class QuoteScreen extends StatefulWidget {
  const QuoteScreen({super.key, required this.id});
  final String id;
  @override
  State<QuoteScreen> createState() => _QuoteScreenState();
}

class _QuoteScreenState extends State<QuoteScreen> {
  final key = GlobalKey<LoaderState>();
  String? service;
  bool busy = false;
  String? err;

  Future<void> quote() async {
    setState(() {
      busy = true;
      err = null;
    });
    try {
      await context.session.api.post('/merchant/batches/${widget.id}/quote', {
        'service': service,
      });
      key.currentState?.reload();
    } on ApiError catch (e) {
      setState(() => err = e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Devis du lot')),
      body: Loader(
        key: key,
        load: () async {
          final o = loadOptions(context);
          return [await s.api.get('/merchant/batches/${widget.id}'), await o];
        },
        builder: (c, d, reload) {
          final b = d[0]['data'] as Map;
          final cur = (d[1]['carriers'] as List)
              .cast<Map>()
              .where((x) => x['id'] == b['carrier_id'])
              .firstOrNull;
          final services = ((cur?['services'] as List?) ?? []).cast<Map>();
          final q = b['quote'] as Map?;
          service ??=
              q?['service']?['code'] ??
              (services.isNotEmpty ? services.first['code'] : null);
          final expired =
              b['quote_expires_at'] != null &&
              Fmt.parse(b['quote_expires_at'])!.isBefore(DateTime.now());
          final valid =
              b['status'] == 'quoted' &&
              !expired &&
              q?['service']?['code'] == service;
          return PageBody(
            bottom: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                if (valid)
                  Btn(
                    'Confirmer le devis',
                    onPressed: () => c.push('/lots/${b['id']}/creneau'),
                  )
                else
                  Btn(
                    q == null ? 'Calculer le devis' : 'Recalculer le devis',
                    loading: busy,
                    onPressed: service == null ? null : quote,
                  ),
                Btn(
                  'Modifier le lot',
                  kind: K.t,
                  onPressed: () =>
                      c.pushReplacement('/lots/${b['id']}/verification'),
                ),
              ],
            ),
            children: [
              if (err != null) Alert(err!, tone: Tone.error),
              const H('Service'),
              if (services.isEmpty)
                const Alert(
                  'Aucun service autorisé avec ce transporteur.',
                  tone: Tone.warn,
                ),
              for (final sv in services)
                Choice(
                  title: '${sv['name']}',
                  subtitle: sv['delay_minutes'] != null
                      ? 'Délai indicatif ${(sv['delay_minutes'] as num) ~/ 60} h ${(sv['delay_minutes'] as num) % 60} min'
                      : null,
                  selected: service == sv['code'],
                  onTap: () => setState(() => service = sv['code']),
                ),
              if (q != null) ...[
                if (expired)
                  const Alert(
                    'Devis expiré : recalculez-le pour continuer.',
                    tone: Tone.warn,
                  )
                else if (b['status'] == 'quoted')
                  Alert(
                    'Devis valable jusqu’à ${Fmt.time(b['quote_expires_at'])}. Toute modification du lot l’invalide.',
                    tone: Tone.info,
                  ),
                Box(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      KV('Colis', '${q['count']}'),
                      KV('Destinations', '${q['destinations']} commune(s)'),
                      KV(
                        'Répartition',
                        (q['by_template'] as Map).entries
                            .map((e) => '${e.key} × ${e.value}')
                            .join(', '),
                      ),
                      KV(
                        'Collecte',
                        '${b['pickup_label']}, ${b['pickup_commune']}',
                      ),
                      KV('Service', '${q['service']['name']}'),
                      const Divider(height: 20),
                      for (final f in (q['fees'] as List))
                        KV(
                          '${f['label']} (${f['count']})',
                          Fmt.xof(f['amount']),
                        ),
                      for (final f in (q['discounts'] as List))
                        KV('${f['label']}', '-${Fmt.xof(f['amount'])}'),
                      if (q['tax_note'] != null)
                        Text(
                          '${q['tax_note']}',
                          style: const TextStyle(color: C.muted, fontSize: 12),
                        ),
                      const Divider(height: 20),
                      KV('Total', Fmt.xof(q['total_xof']), bold: true),
                      if ((q['cod_total_xof'] ?? 0) > 0)
                        KV(
                          'À encaisser pour vous (COD)',
                          '${Fmt.xof(q['cod_total_xof'])} · frais ${(q['cod_fee_bps'] as num) / 100} %',
                        ),
                    ],
                  ),
                ),
                const H('Facturation'),
                Choice(
                  title: b['billing_mode'] == 'invoice'
                      ? 'Sur facture (compte)'
                      : 'Paiement à la confirmation',
                  subtitle: b['billing_mode'] == 'invoice'
                      ? 'Ajouté à votre facture mensuelle selon votre plafond de crédit.'
                      : 'Le lot reste en attente de paiement.',
                  selected: true,
                  onTap: () {},
                ),
                ExpansionTile(
                  tilePadding: EdgeInsets.zero,
                  title: const Text('Détail par ligne'),
                  children: [
                    for (final l in (q['lines'] as List))
                      KV('Ligne ${l['line_no']}', Fmt.xof(l['total_xof'])),
                  ],
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}

// ---------- B08 ----------
class SlotScreen extends StatefulWidget {
  const SlotScreen({super.key, required this.id});
  final String id;
  @override
  State<SlotScreen> createState() => _SlotScreenState();
}

class _SlotScreenState extends State<SlotScreen> {
  String date = Fmt.ymd(DateTime.now());
  String? start;
  bool busy = false;
  String? err;
  final idem = Api.idemKey();

  Future<void> book(Map b) async {
    setState(() {
      busy = true;
      err = null;
    });
    try {
      await context.session.api.post('/merchant/batches/${b['id']}/confirm', {
        'quote_version': b['quote_version'],
        'slot_date': date,
        'slot_start': start,
      }, idem);
      if (mounted) context.go('/lots/${b['id']}/reserve');
    } on ApiError catch (e) {
      setState(() => err = e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Créneau de collecte')),
      body: Loader(
        key: ValueKey(date),
        load: () async {
          final b =
              (await s.api.get('/merchant/batches/${widget.id}') as Map)['data']
                  as Map;
          return [
            b,
            await s.api.get('/merchant/slots', {
              'carrier': b['carrier_id'],
              'date': date,
            }),
          ];
        },
        builder: (c, d, reload) {
          final b = d[0] as Map;
          final slots = (d[1]['slots'] as List).cast<Map>();
          final days = (d[1]['days'] as List).cast<Map>();
          return PageBody(
            bottom: Btn(
              'Confirmer le créneau${b['total_xof'] != null ? ' · ${Fmt.xof(b['total_xof'])}' : ''}',
              loading: busy,
              onPressed: start == null ? null : () => book(b),
            ),
            children: [
              if (err != null) Alert(err!, tone: Tone.error),
              SizedBox(
                height: 74,
                child: ListView(
                  scrollDirection: Axis.horizontal,
                  children: [
                    for (final x in days)
                      Padding(
                        padding: const EdgeInsets.only(right: 8),
                        child: InkWell(
                          onTap: x['available'] == true
                              ? () => setState(() {
                                  date = '${x['date']}';
                                  start = null;
                                })
                              : null,
                          borderRadius: BorderRadius.circular(10),
                          child: Container(
                            width: 64,
                            decoration: BoxDecoration(
                              color: x['date'] == date
                                  ? C.primarySoft
                                  : x['available'] == true
                                  ? C.surface
                                  : C.disabled,
                              borderRadius: BorderRadius.circular(10),
                              border: Border.all(
                                color: x['date'] == date ? C.primary : C.border,
                              ),
                            ),
                            child: Column(
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                Text(
                                  [
                                    'lun',
                                    'mar',
                                    'mer',
                                    'jeu',
                                    'ven',
                                    'sam',
                                    'dim',
                                  ][DateTime.parse('${x['date']}').weekday - 1],
                                  style: const TextStyle(
                                    fontSize: 12,
                                    color: C.muted,
                                  ),
                                ),
                                Text(
                                  '${DateTime.parse('${x['date']}').day}',
                                  style: const TextStyle(
                                    fontSize: 18,
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                                Text(
                                  x['available'] == true ? 'libre' : 'complet',
                                  style: TextStyle(
                                    fontSize: 10,
                                    color: x['available'] == true
                                        ? C.success
                                        : C.muted,
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ),
                      ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
              if (slots.isEmpty)
                const Empty(
                  title: 'Aucun créneau ce jour',
                  text:
                      'Choisissez une autre date ou contactez le transporteur.',
                  icon: Icons.event_busy,
                ),
              for (final x in slots)
                Choice(
                  title: '${x['start']} – ${x['end']}',
                  subtitle: x['available'] == true
                      ? '${x['remaining']} place(s) restante(s)'
                      : 'Complet ou trop proche',
                  selected: start == x['start'],
                  enabled: x['available'] == true,
                  onTap: () => setState(() => start = '${x['start']}'),
                ),
              const H('Collecte'),
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      '${b['pickup_label']}, ${b['pickup_commune']}',
                      style: const TextStyle(fontWeight: FontWeight.w600),
                    ),
                    Text(
                      b['pickup_instructions'] ?? 'Aucune instruction d’accès.',
                      style: const TextStyle(color: C.muted),
                    ),
                    const Text(
                      'Aucun supplément de créneau.',
                      style: TextStyle(color: C.muted, fontSize: 12),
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
}

// ---------- B07 ----------
class BookedScreen extends StatelessWidget {
  const BookedScreen({super.key, required this.id});
  final String id;
  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        automaticallyImplyLeading: false,
        title: const Text('Lot réservé'),
      ),
      body: Loader(
        load: () => s.api.get('/merchant/batches/$id'),
        builder: (c, d, reload) {
          final b = d['data'] as Map;
          return PageBody(
            children: [
              const SizedBox(height: 12),
              const Center(
                child: CircleAvatar(
                  radius: 40,
                  backgroundColor: C.successSoft,
                  child: Icon(Icons.check, color: C.success, size: 44),
                ),
              ),
              const SizedBox(height: 12),
              Center(
                child: Text(
                  'Lot ${b['reference']} confirmé',
                  style: const TextStyle(
                    fontSize: 20,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
              const SizedBox(height: 16),
              Box(
                child: Column(
                  children: [
                    KV('Colis', '${b['lines']}'),
                    if (b['slot'] != null)
                      KV(
                        'Collecte',
                        '${Fmt.date(b['slot']['date'])} ${b['slot']['start']}–${b['slot']['end']}',
                      ),
                    KV('Transporteur', '${b['carrier']}'),
                    KV('Montant', Fmt.xof(b['total_xof']), bold: true),
                    KV(
                      'Facturation',
                      b['billing_mode'] == 'invoice'
                          ? 'Sur facture'
                          : 'En attente de paiement',
                    ),
                  ],
                ),
              ),
              const Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Étapes suivantes',
                      style: TextStyle(fontWeight: FontWeight.w700),
                    ),
                    SizedBox(height: 6),
                    Text(
                      '1. Imprimez et collez une étiquette sur chaque colis.',
                    ),
                    Text('2. Préparez les colis pour le créneau de collecte.'),
                    Text(
                      '3. Suivez la livraison de chaque colis depuis « Lots ».',
                    ),
                  ],
                ),
              ),
              Btn('Voir le lot', onPressed: () => c.go('/lots/${b['id']}')),
              const SizedBox(height: 8),
              if (s.can('labels.print'))
                Btn(
                  'Générer les étiquettes',
                  kind: K.o,
                  onPressed: () => c.push('/etiquettes?lot=${b['id']}'),
                ),
              Btn(
                "Retour à l'accueil",
                kind: K.t,
                onPressed: () => c.go('/aujourdhui'),
              ),
            ],
          );
        },
      ),
    );
  }
}
