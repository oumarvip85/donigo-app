import 'dart:math' as math;

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/files.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

const invStatus = {
  'issued': 'À payer',
  'overdue': 'En retard',
  'paid': 'Payée',
  'cancelled': 'Annulée',
};
Tone invTone(String s) => switch (s) {
  'paid' => Tone.success,
  'overdue' => Tone.error,
  'cancelled' => Tone.neutral,
  _ => Tone.warn,
};

Future<void> dl(BuildContext c, String path, [Map<String, dynamic>? q]) async {
  final f = await act(c, () => c.session.api.download(path, query: q));
  if (f != null) await openDownload(f);
}

// ---------- B13 ----------
class InvoicesScreen extends StatefulWidget {
  const InvoicesScreen({super.key});
  @override
  State<InvoicesScreen> createState() => _InvoicesScreenState();
}

class _InvoicesScreenState extends State<InvoicesScreen> {
  String tab = '', month = '';
  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final now = DateTime.now();
    final months = {
      '': 'Tous les mois',
      for (var i = 0; i < 12; i++)
        Fmt.ymd(DateTime(now.year, now.month - i, 1)).substring(
          0,
          7,
        ): '${['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'][DateTime(now.year, now.month - i, 1).month - 1]} ${DateTime(now.year, now.month - i, 1).year}',
    };
    return Scaffold(
      appBar: AppBar(
        title: const Text('Factures'),
        actions: [
          IconButton(
            tooltip: 'Exporter',
            icon: const Icon(Icons.file_download_outlined),
            onPressed: () => dl(context, '/merchant/invoices/export'),
          ),
        ],
      ),
      body: !s.can('invoices.read')
          ? const Empty(
              title: 'Accès non autorisé',
              text: 'Votre rôle ne permet pas de consulter les factures.',
              icon: Icons.lock_outline,
            )
          : Loader(
              key: ValueKey('$tab|$month'),
              refreshPath: '/factures',
              load: () => s.api.get('/merchant/invoices', {
                'status': tab,
                'month': month,
                'per_page': 50,
              }),
              builder: (c, d, reload) {
                final rows = (d['data'] as List).cast<Map>();
                return PageBody(
                  children: [
                    KpiGrid([
                      Kpi('Solde dû', Fmt.xof(d['balance_due_xof'])),
                      Kpi('En retard', '${d['overdue']}'),
                    ]),
                    Chips<String>(
                      items: const {
                        '': 'Toutes',
                        'due': 'À payer',
                        'paid': 'Payées',
                      },
                      value: tab,
                      onChanged: (v) => setState(() => tab = v),
                    ),
                    Select<String>(
                      'Mois',
                      items: months,
                      value: month,
                      onChanged: (v) => setState(() => month = v ?? ''),
                    ),
                    if (rows.isEmpty)
                      const Empty(
                        title: 'Aucune facture',
                        text: 'Les envois sur facture sont regroupés dans une facture émise le 1er du mois suivant.',
                        icon: Icons.receipt_long_outlined,
                      ),
                    for (final i in rows)
                      Box(
                        onTap: () => c.push('/factures/${i['id']}'),
                        child: Row(
                          children: [
                            Expanded(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    '${i['number']}',
                                    style: const TextStyle(
                                      fontWeight: FontWeight.w700,
                                    ),
                                  ),
                                  Text(
                                    '${Fmt.date(i['period_start'])} au ${Fmt.date(i['period_end'])} · ${i['carrier']}',
                                    style: const TextStyle(
                                      color: C.muted,
                                      fontSize: 12,
                                    ),
                                  ),
                                  Text(
                                    'Échéance ${Fmt.date(i['due_on'])}',
                                    style: const TextStyle(
                                      color: C.muted,
                                      fontSize: 12,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                            Column(
                              crossAxisAlignment: CrossAxisAlignment.end,
                              children: [
                                Text(
                                  Fmt.xof(i['amount_xof']),
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                                const SizedBox(height: 4),
                                Pill(
                                  invStatus[i['status']] ?? '',
                                  tone: invTone('${i['status']}'),
                                ),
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
}

// ---------- B14 ----------
class InvoiceScreen extends StatelessWidget {
  const InvoiceScreen({super.key, required this.id});
  final String id;
  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Facture')),
      body: Loader(
        load: () => s.api.get('/merchant/invoices/$id'),
        builder: (c, d, reload) {
          final i = d['data'] as Map;
          final iss = (i['issuer'] as Map?) ?? {};
          final bil = (i['billing'] as Map?) ?? {};
          final due = i['status'] == 'issued' || i['status'] == 'overdue';
          return PageBody(
            bottom: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                if (i['status'] == 'paid')
                  Btn(
                    'Voir le reçu',
                    onPressed: () => dl(c, '/merchant/invoices/$id/receipt'),
                  ),
                if (due && s.can('billing.manage'))
                  Btn(
                    'Régler la facture',
                    onPressed: (i['payment_methods'] as List).isEmpty
                        ? null
                        : () => act(
                            c,
                            () => s.api.post('/merchant/invoices/$id/pay'),
                          ),
                  ),
                const SizedBox(height: 8),
                Btn(
                  'Télécharger',
                  kind: K.o,
                  icon: Icons.download,
                  onPressed: () => dl(c, '/merchant/invoices/$id/pdf'),
                ),
              ],
            ),
            children: [
              Container(
                padding: const EdgeInsets.all(16),
                margin: const EdgeInsets.only(bottom: 12),
                decoration: BoxDecoration(
                  color: C.plum,
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            '${i['number']}',
                            style: const TextStyle(color: Colors.white70),
                          ),
                          Text(
                            Fmt.xof(i['amount_xof']),
                            style: const TextStyle(
                              color: Colors.white,
                              fontSize: 24,
                              fontWeight: FontWeight.w800,
                            ),
                          ),
                          Text(
                            'Échéance ${Fmt.date(i['due_on'])}',
                            style: const TextStyle(color: Colors.white70),
                          ),
                        ],
                      ),
                    ),
                    Pill(
                      invStatus[i['status']] ?? '',
                      tone: invTone('${i['status']}'),
                    ),
                  ],
                ),
              ),
              if (due && i['payment_note'] != null)
                Alert('${i['payment_note']}', tone: Tone.info),
              if (i['status'] == 'paid')
                Alert(
                  'Réglée le ${Fmt.date(i['paid_at'])} · référence ${i['payment_reference'] ?? '—'}',
                  tone: Tone.success,
                ),
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text('Émetteur', style: TextStyle(color: C.muted)),
                    Text(
                      '${iss['name'] ?? i['carrier']}',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                    Text(
                      [
                        iss['city'],
                        iss['registration_number'] != null
                            ? 'RCCM ${iss['registration_number']}'
                            : null,
                        iss['tax_id'] != null ? 'IF ${iss['tax_id']}' : null,
                      ].whereType<String>().join(' · '),
                    ),
                    if (iss['email'] != null) Text('${iss['email']}'),
                    const Divider(height: 20),
                    const Text('Client', style: TextStyle(color: C.muted)),
                    Text(
                      '${bil['name'] ?? ''}',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                    if (bil['address'] != null) Text('${bil['address']}'),
                    if (bil['tax_id'] != null) Text('IF : ${bil['tax_id']}'),
                    if (bil['email'] != null) Text('${bil['email']}'),
                  ],
                ),
              ),
              const H('Détail'),
              Box(
                child: Column(
                  children: [
                    for (final l in (i['lines'] as List? ?? []))
                      KV(
                        '${l['label']}${l['count'] != null ? ' (${l['count']} colis)' : ''}',
                        Fmt.xof(l['amount_xof']),
                      ),
                    const Divider(height: 20),
                    KV('Total', Fmt.xof(i['amount_xof']), bold: true),
                    KV(
                      'Période',
                      '${Fmt.date(i['period_start'])} au ${Fmt.date(i['period_end'])}',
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

// ---------- B15 ----------
class ExpensesScreen extends StatefulWidget {
  const ExpensesScreen({super.key});
  @override
  State<ExpensesScreen> createState() => _ExpensesScreenState();
}

class _ExpensesScreenState extends State<ExpensesScreen> {
  int days = 30;
  Map<String, dynamic> get q => {
    'from': Fmt.ymd(DateTime.now().subtract(Duration(days: days - 1))),
    'to': Fmt.ymd(DateTime.now()),
  };

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Dépenses')),
      body: Loader(
        key: ValueKey(days),
        load: () => s.api.get('/merchant/expenses', q),
        builder: (c, d, reload) {
          final daily = (d['daily'] as List).cast<Map>();
          final bySvc = (d['by_service'] as List).cast<Map>();
          final byMem = (d['by_member'] as List).cast<Map>();
          final tx = (d['transactions'] as List).cast<Map>();
          return PageBody(
            bottom: Btn(
              'Exporter le rapport',
              kind: K.o,
              icon: Icons.download,
              onPressed: () => dl(c, '/merchant/expenses/export', q),
            ),
            children: [
              Chips<int>(
                items: const {
                  7: '7 jours',
                  30: '30 jours',
                  90: '90 jours',
                  365: '12 mois',
                },
                value: days,
                onChanged: (v) => setState(() => days = v),
              ),
              Box(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Total transport',
                      style: TextStyle(color: C.muted),
                    ),
                    Text(
                      Fmt.xof(d['total_xof']),
                      style: const TextStyle(
                        fontSize: 24,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    Text(
                      '${d['count']} colis · ${Fmt.date(d['period']['from'])} au ${Fmt.date(d['period']['to'])}',
                      style: const TextStyle(color: C.muted, fontSize: 12),
                    ),
                    const SizedBox(height: 12),
                    if (d['count'] == 0)
                      const Text(
                        'Aucune dépense sur la période.',
                        style: TextStyle(color: C.muted),
                      )
                    else
                      LineChart(daily),
                  ],
                ),
              ),
              if ((d['cod']['expected_xof'] ?? 0) > 0)
                Alert(
                  'Encaissements COD (distincts des dépenses) : attendu ${Fmt.xof(d['cod']['expected_xof'])}, encaissé ${Fmt.xof(d['cod']['collected_xof'])}.',
                  tone: Tone.info,
                ),
              if (bySvc.isNotEmpty) ...[
                const H('Par service'),
                Box(
                  child: Bars([
                    for (final x in bySvc)
                      (
                        '${x['service'] ?? '—'}',
                        (x['amount_xof'] as num).toInt(),
                        '${x['count']} colis',
                      ),
                  ]),
                ),
              ],
              if (byMem.isNotEmpty) ...[
                const H('Par membre de l’équipe'),
                Box(
                  child: Bars([
                    for (final x in byMem)
                      (
                        '${x['member']}',
                        (x['amount_xof'] as num).toInt(),
                        '${x['count']} colis',
                      ),
                  ]),
                ),
              ],
              const H('Transactions'),
              for (final t in tx)
                Box(
                  padding: const EdgeInsets.all(12),
                  onTap: t['invoice'] != null
                      ? () => c.push('/factures/${t['invoice']}')
                      : () => c.push('/colis/${t['shipment']}'),
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${t['reference']} · ${t['service'] ?? ''}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                            Text(
                              '${Fmt.dt(t['at'])}${t['invoice_number'] != null
                                  ? ' · ${t['invoice_number']}'
                                  : t['billing_mode'] == 'invoice'
                                  ? ' · à facturer'
                                  : ''}',
                              style: const TextStyle(
                                color: C.muted,
                                fontSize: 12,
                              ),
                            ),
                          ],
                        ),
                      ),
                      Text(
                        Fmt.xof(t['amount_xof']),
                        style: const TextStyle(fontWeight: FontWeight.w700),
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

/// Courbe PRIMARY sur fond blanc, 2 px, axe unique, survol/appui : valeur du jour.
class LineChart extends StatefulWidget {
  const LineChart(this.points, {super.key});
  final List<Map> points;
  @override
  State<LineChart> createState() => _LineChartState();
}

class _LineChartState extends State<LineChart> {
  int? hover;
  @override
  Widget build(BuildContext context) {
    final p = widget.points;
    final max = p
        .map((x) => (x['amount_xof'] as num).toDouble())
        .fold<double>(0, math.max);
    return Semantics(
      label: 'Dépenses quotidiennes, maximum ${Fmt.xof(max)}',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            height: 18,
            child: hover != null
                ? Text(
                    '${Fmt.date(p[hover!]['day'])} : ${Fmt.xof(p[hover!]['amount_xof'])}',
                    style: const TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.w600,
                    ),
                  )
                : Text(
                    'Max ${Fmt.xof(max)}',
                    style: const TextStyle(fontSize: 12, color: C.muted),
                  ),
          ),
          LayoutBuilder(
            builder: (c, box) {
              void pick(Offset o) => setState(
                () => hover = p.length < 2
                    ? 0
                    : (o.dx / box.maxWidth * (p.length - 1)).round().clamp(
                        0,
                        p.length - 1,
                      ),
              );
              return GestureDetector(
                onPanDown: (e) => pick(e.localPosition),
                onPanUpdate: (e) => pick(e.localPosition),
                child: MouseRegion(
                  onHover: (e) => pick(e.localPosition),
                  onExit: (_) => setState(() => hover = null),
                  child: CustomPaint(
                    size: Size(box.maxWidth, 140),
                    painter: _LinePainter(
                      p
                          .map((x) => (x['amount_xof'] as num).toDouble())
                          .toList(),
                      max,
                      hover,
                    ),
                  ),
                ),
              );
            },
          ),
          Row(
            children: [
              Text(
                Fmt.date(p.first['day']),
                style: const TextStyle(fontSize: 11, color: C.muted),
              ),
              const Spacer(),
              Text(
                Fmt.date(p.last['day']),
                style: const TextStyle(fontSize: 11, color: C.muted),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _LinePainter extends CustomPainter {
  _LinePainter(this.v, this.max, this.hover);
  final List<double> v;
  final double max;
  final int? hover;
  @override
  void paint(Canvas canvas, Size s) {
    final grid = Paint()
      ..color = C.border
      ..strokeWidth = 1;
    for (var i = 0; i <= 2; i++) {
      canvas.drawLine(
        Offset(0, s.height * i / 2),
        Offset(s.width, s.height * i / 2),
        grid,
      );
    }
    if (v.isEmpty || max <= 0) return;
    Offset at(int i) => Offset(
      v.length < 2 ? s.width / 2 : s.width * i / (v.length - 1),
      s.height - 4 - (s.height - 8) * v[i] / max,
    );
    final path = Path()..moveTo(at(0).dx, at(0).dy);
    for (var i = 1; i < v.length; i++) {
      path.lineTo(at(i).dx, at(i).dy);
    }
    canvas.drawPath(
      path,
      Paint()
        ..color = C.primary
        ..strokeWidth = 2
        ..style = PaintingStyle.stroke
        ..strokeJoin = StrokeJoin.round,
    );
    if (hover != null) {
      final o = at(hover!);
      canvas.drawLine(
        Offset(o.dx, 0),
        Offset(o.dx, s.height),
        Paint()
          ..color = C.muted
          ..strokeWidth = 1,
      );
      canvas.drawCircle(o, 6, Paint()..color = Colors.white);
      canvas.drawCircle(o, 4, Paint()..color = C.primary);
    }
  }

  @override
  bool shouldRepaint(covariant _LinePainter o) => o.v != v || o.hover != hover;
}

/// Barres horizontales fines, valeur et libellé écrits (pas de couleur seule).
class Bars extends StatelessWidget {
  const Bars(this.rows, {super.key});
  final List<(String, int, String)> rows;
  @override
  Widget build(BuildContext context) {
    final max = rows.map((r) => r.$2).fold<int>(1, math.max);
    return Column(
      children: [
        for (final r in rows)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 6),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        r.$1,
                        style: const TextStyle(fontWeight: FontWeight.w600),
                      ),
                    ),
                    Text(
                      '${Fmt.xof(r.$2)} · ${r.$3}',
                      style: const TextStyle(fontSize: 12),
                    ),
                  ],
                ),
                const SizedBox(height: 4),
                ClipRRect(
                  borderRadius: BorderRadius.circular(4),
                  child: LinearProgressIndicator(
                    value: r.$2 / max,
                    minHeight: 8,
                    color: C.primary,
                    backgroundColor: C.bg,
                  ),
                ),
              ],
            ),
          ),
      ],
    );
  }
}

// ---------- B16 ----------
class BillingScreen extends StatefulWidget {
  const BillingScreen({super.key});
  @override
  State<BillingScreen> createState() => _BillingScreenState();
}

class _BillingScreenState extends State<BillingScreen> {
  final c = {
    for (final k in [
      'billing_name',
      'billing_address',
      'tax_id',
      'billing_email',
      'billing_contact',
      'billing_phone',
    ])
      k: TextEditingController(),
  };
  int? version;
  bool busy = false;
  Map<String, String> fields = {};

  Future<void> save() async {
    setState(() {
      busy = true;
      fields = {};
    });
    final r = await act(
      context,
      () => context.session.api.put('/merchant/billing', {
        for (final e in c.entries)
          e.key: e.value.text.trim().isEmpty ? null : e.value.text.trim(),
        'version': version,
      }),
      success: 'Informations enregistrées : elles s’appliquent aux prochaines factures.',
      onError: (e) => setState(() => fields = e.fields),
    );
    setState(() => busy = false);
    if (r != null && mounted) back(context, '/compte');
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final edit = s.can('billing.manage');
    return Scaffold(
      appBar: AppBar(title: const Text('Informations de facturation')),
      body: Loader(
        load: () => s.api.get('/merchant/billing'),
        builder: (ctx, d, reload) {
          final b = d['data'] as Map;
          if (version != b['version']) {
            for (final e in c.entries) {
              e.value.text = '${b[e.key] ?? ''}';
            }
            version = b['version'];
          }
          return PageBody(
            bottom: edit
                ? Row(
                    children: [
                      Expanded(
                        child: Btn(
                          'Annuler',
                          kind: K.o,
                          onPressed: () => back(context, '/compte'),
                        ),
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        flex: 2,
                        child: Btn(
                          'Enregistrer',
                          loading: busy,
                          onPressed: save,
                        ),
                      ),
                    ],
                  )
                : null,
            children: [
              if (!edit)
                const Alert(
                  'Lecture seule : votre rôle ne permet pas de modifier la facturation.',
                  tone: Tone.neutral,
                ),
              Field(
                'Raison sociale',
                controller: c['billing_name'],
                enabled: edit,
                error: fields['billing_name'],
                required: true,
              ),
              Field(
                'Adresse de facturation',
                controller: c['billing_address'],
                enabled: edit,
                error: fields['billing_address'],
                required: true,
                lines: 2,
              ),
              Field(
                'Identifiant fiscal (facultatif)',
                controller: c['tax_id'],
                enabled: edit,
                error: fields['tax_id'],
              ),
              Field(
                'E-mail comptable',
                controller: c['billing_email'],
                enabled: edit,
                keyboard: TextInputType.emailAddress,
                error: fields['billing_email'],
                required: true,
              ),
              Field(
                'Contact',
                controller: c['billing_contact'],
                enabled: edit,
                error: fields['billing_contact'],
                required: true,
              ),
              Field(
                'Téléphone',
                controller: c['billing_phone'],
                enabled: edit,
                keyboard: TextInputType.phone,
                hint: '+225XXXXXXXXXX',
                error: fields['billing_phone'],
                required: true,
              ),
              const H('Mode de règlement'),
              for (final m in (b['modes'] as List))
                Choice(
                  title: '${m['carrier']}',
                  subtitle: m['billing_mode'] == 'invoice'
                      ? 'Sur facture mensuelle · plafond ${Fmt.xof(m['credit_limit_xof'])}'
                      : 'Prépayé à chaque envoi',
                  selected: true,
                  onTap: () {},
                ),
              Text(
                b['online_payment'] == true ? 'Paiement en ligne disponible.' : 'Mode fixé par votre contrat avec chaque transporteur. Paiement en ligne non configuré.',
                style: const TextStyle(color: C.muted, fontSize: 12),
              ),
            ],
          );
        },
      ),
    );
  }
}
