import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'finance.dart';

const codLabel = {
  'expected': 'À encaisser',
  'collected': 'Encaissé, à rapprocher',
  'remitted': 'Remis, à rapprocher',
  'discrepancy': 'Écart en analyse',
  'reconciled': 'Disponible',
  'settled': 'Reversé',
};
Tone codTone(String s) => switch (s) {
  'reconciled' => Tone.success,
  'settled' => Tone.primary,
  'discrepancy' => Tone.error,
  'expected' => Tone.neutral,
  _ => Tone.warn,
};

// ---------- B22 ----------
class CodScreen extends StatefulWidget {
  const CodScreen({super.key});
  @override
  State<CodScreen> createState() => _CodScreenState();
}

class _CodScreenState extends State<CodScreen> {
  String tab = '', q = '';
  final search = TextEditingController();

  Future<void> detail(Map x) async {
    final s = context.session;
    await showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (c) => SizedBox(
        height: MediaQuery.of(c).size.height * .7,
        child: Loader(
          load: () => s.api.get('/merchant/cod/${x['id']}'),
          builder: (c2, d, r) {
            final v = d['data'] as Map;
            return PageBody(
              children: [
                Text(
                  'Colis ${v['reference']}',
                  style: const TextStyle(
                    fontSize: 18,
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 8),
                Pill(
                  codLabel[v['status']] ?? '${v['status']}',
                  tone: codTone('${v['status']}'),
                ),
                const SizedBox(height: 12),
                KV('Attendu', Fmt.xof(v['expected_xof'])),
                KV(
                  'Encaissé',
                  v['collected_xof'] == null
                      ? '—'
                      : Fmt.xof(v['collected_xof']),
                ),
                KV('Frais', Fmt.xof(v['fee_xof'])),
                KV('Net', Fmt.xof(v['net_xof']), bold: true),
                if (v['gap_xof'] != null && v['gap_xof'] != 0)
                  KV('Écart encaissé / remis', Fmt.xof(v['gap_xof'])),
                if (v['discrepancy'] != null)
                  Alert('${v['discrepancy']}', tone: Tone.warn),
                const H('Chronologie'),
                for (final e in (v['timeline'] as List))
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: const Icon(
                      Icons.check_circle_outline,
                      color: C.success,
                    ),
                    title: Text('${e['label']}'),
                    subtitle: Text(
                      '${Fmt.dt(e['at'])}${e['amount_xof'] != null ? ' · ${Fmt.xof(e['amount_xof'])}' : ''}',
                    ),
                  ),
                Btn(
                  'Voir le colis',
                  kind: K.o,
                  onPressed: () {
                    Navigator.pop(c);
                    context.push('/colis/${v['shipment']}');
                  },
                ),
              ],
            );
          },
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: const Text('Encaissements'),
        actions: [
          IconButton(
            tooltip: 'Exporter',
            icon: const Icon(Icons.file_download_outlined),
            onPressed: () => dl(context, '/merchant/cod/export'),
          ),
          IconButton(
            tooltip: 'Accueil',
            icon: const Icon(Icons.home_outlined),
            onPressed: () => context.go('/aujourdhui'),
          ),
        ],
      ),
      body: Loader(
        key: ValueKey('$tab|$q'),
        load: () =>
            s.api.get('/merchant/cod', {'tab': tab, 'q': q, 'per_page': 50}),
        builder: (c, d, reload) {
          final k = d['kpis'] as Map;
          final rows = (d['data'] as List).cast<Map>();
          return PageBody(
            bottom: s.can('payouts.read')
                ? Btn(
                    'Mes reversements',
                    onPressed: () => c.push('/reversements'),
                  )
                : null,
            children: [
              KpiGrid([
                Kpi('À encaisser', Fmt.xof(k['expected_xof'])),
                Kpi('Encaissé non rapproché', Fmt.xof(k['to_reconcile_xof'])),
                Kpi('Disponible', Fmt.xof(k['available_xof'])),
                Kpi('Reversé', Fmt.xof(k['paid_xof'])),
              ]),
              Chips<String>(
                items: const {
                  '': 'Tous',
                  'expected': 'À encaisser',
                  'to_reconcile': 'À rapprocher',
                  'available': 'Disponibles',
                  'paid': 'Versés',
                },
                value: tab,
                onChanged: (v) => setState(() => tab = v),
              ),
              TextField(
                controller: search,
                decoration: const InputDecoration(
                  hintText: 'Référence du colis',
                  prefixIcon: Icon(Icons.search),
                ),
                onSubmitted: (v) => setState(() => q = v.trim()),
              ),
              const SizedBox(height: 12),
              if (rows.isEmpty)
                const Empty(
                  title: 'Aucun encaissement',
                  text: 'Les montants à encaisser apparaissent dès qu’un colis avec COD est confirmé.',
                  icon: Icons.payments_outlined,
                ),
              for (final x in rows)
                Box(
                  onTap: () => detail(x),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(
                              '${x['reference']} · ${x['recipient'] ?? ''}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                          ),
                          Pill(
                            codLabel[x['status']] ?? '',
                            tone: codTone('${x['status']}'),
                          ),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text(
                        'Attendu ${Fmt.xof(x['expected_xof'])} · reçu ${x['collected_xof'] == null ? '—' : Fmt.xof(x['collected_xof'])} · frais ${Fmt.xof(x['fee_xof'])} · net ${Fmt.xof(x['net_xof'])}',
                        style: const TextStyle(color: C.muted, fontSize: 12),
                      ),
                      Text(
                        '${x['carrier']} · ${Fmt.date(x['created_at'])}',
                        style: const TextStyle(color: C.muted, fontSize: 12),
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

// ---------- B23 ----------
class PayoutsScreen extends StatefulWidget {
  const PayoutsScreen({super.key});
  @override
  State<PayoutsScreen> createState() => _PayoutsScreenState();
}

class _PayoutsScreenState extends State<PayoutsScreen> {
  final key = GlobalKey<LoaderState>();
  static const ps = {
    'prepared': 'Demandé',
    'approved': 'Approuvé',
    'paid': 'Versé',
    'rejected': 'Refusé',
  };
  static const methods = {
    'orange_money': 'Orange Money',
    'mtn_momo': 'MTN MoMo',
    'moov_money': 'Moov Money',
    'wave': 'Wave',
    'bank': 'Virement bancaire',
  };

  Future<void> request(Map carrier) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: Text('Reversement · ${carrier['name']}'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            KV('Montant rapproché', Fmt.xof(carrier['requestable_xof'])),
            KV('Frais', Fmt.xof(carrier['fee_xof'])),
            KV('Net versé', Fmt.xof(carrier['net_xof']), bold: true),
            const SizedBox(height: 8),
            const Text(
              'Le transporteur vérifie puis approuve et verse ; le reçu sera disponible après confirmation du paiement.',
              style: TextStyle(color: C.muted, fontSize: 12),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(c, false),
            child: const Text('Annuler'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: C.success),
            onPressed: () => Navigator.pop(c, true),
            child: const Text('Confirmer'),
          ),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    await act(
      context,
      () => context.session.api.post('/merchant/payouts', {
        'carrier': carrier['id'],
        'confirm': true,
      }),
      success: 'Demande de reversement transmise au transporteur.',
    );
    key.currentState?.reload();
  }

  Future<void> editAccount() async {
    final api = context.session.api;
    final sent = await act(
      context,
      () => api.post('/merchant/payout-account/code'),
    );
    if (sent == null || !mounted) return;
    final saved = await showDialog<bool>(
      context: context,
      builder: (c) => AccountDialog(dest: '${sent['code']['destination']}'),
    );
    if (saved == true) key.currentState?.reload();
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final fin = s.can('payouts.request');
    return Scaffold(
      appBar: AppBar(title: const Text('Fonds et reversements')),
      body: Loader(
        key: key,
        load: () => s.api.get('/merchant/payouts'),
        builder: (c, d, reload) {
          final k = d['kpis'] as Map;
          final acc = d['account'] as Map?;
          return PageBody(
            children: [
              Container(
                padding: const EdgeInsets.all(16),
                margin: const EdgeInsets.only(bottom: 12),
                decoration: BoxDecoration(
                  color: C.plum,
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Disponible',
                      style: TextStyle(color: Colors.white70),
                    ),
                    Text(
                      Fmt.xof(k['available_xof']),
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 26,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                  ],
                ),
              ),
              KpiGrid([
                Kpi('En attente', Fmt.xof(k['pending_xof'])),
                Kpi('Réservé', Fmt.xof(k['reserved_xof'])),
                Kpi('Versé', Fmt.xof(k['paid_xof'])),
              ]),
              const H('Compte bénéficiaire'),
              Box(
                child: Row(
                  children: [
                    const Icon(
                      Icons.account_balance_wallet_outlined,
                      color: C.muted,
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: acc == null
                          ? const Text('Aucun compte enregistré.')
                          : Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  '${methods[acc['method']] ?? acc['method']} · ${acc['masked']}',
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                                Pill(
                                  acc['verified'] == true
                                      ? 'Vérifié par le transporteur'
                                      : 'En attente de vérification',
                                  tone: acc['verified'] == true
                                      ? Tone.success
                                      : Tone.warn,
                                ),
                              ],
                            ),
                    ),
                    if (s.can('payout_account.manage'))
                      TextButton(
                        onPressed: editAccount,
                        child: Text(
                          acc == null ? 'Ajouter' : 'Modifier le compte',
                        ),
                      ),
                  ],
                ),
              ),
              const H('Par transporteur'),
              for (final x in (d['carriers'] as List))
                Box(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        '${x['name']}',
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                      KV('Disponible', Fmt.xof(x['available_xof'])),
                      KV('Demandable', Fmt.xof(x['requestable_xof'])),
                      if (x['payout_frequency'] != null)
                        KV(
                          'Fréquence contractuelle',
                          {
                                'weekly': 'Hebdomadaire',
                                'biweekly': 'Bimensuelle',
                                'monthly': 'Mensuelle',
                              }[x['payout_frequency']] ??
                              '',
                        ),
                      if (fin)
                        Btn(
                          'Demander un reversement',
                          onPressed: x['can_request'] == true && acc != null
                              ? () => request(x)
                              : null,
                        ),
                      if (fin && x['can_request'] == true && acc == null)
                        const Text(
                          'Ajoutez un compte bénéficiaire pour demander un reversement.',
                          style: TextStyle(color: C.warn, fontSize: 12),
                        ),
                    ],
                  ),
                ),
              const H('Historique'),
              if ((d['data'] as List).isEmpty)
                const Empty(title: 'Aucun reversement', icon: Icons.history),
              for (final p in (d['data'] as List))
                Box(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(
                              '${p['reference']} · ${p['carrier']}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                          ),
                          Pill(
                            ps[p['status']] ?? '',
                            tone: p['status'] == 'paid'
                                ? Tone.success
                                : p['status'] == 'rejected'
                                ? Tone.error
                                : Tone.warn,
                          ),
                        ],
                      ),
                      Text(
                        '${Fmt.date(p['created_at'])} · brut ${Fmt.xof(p['gross_xof'])} · frais ${Fmt.xof(p['fees_xof'])} · net ${Fmt.xof(p['net_xof'])}',
                        style: const TextStyle(color: C.muted, fontSize: 12),
                      ),
                      if (p['reason'] != null)
                        Text(
                          'Motif : ${p['reason']}',
                          style: const TextStyle(color: C.error, fontSize: 12),
                        ),
                      if (p['status'] == 'paid')
                        Btn(
                          'Télécharger le reçu',
                          kind: K.o,
                          small: true,
                          full: false,
                          onPressed: () =>
                              dl(c, '/merchant/payouts/${p['id']}/receipt'),
                        ),
                    ],
                  ),
                ),
              Btn(
                'Voir les encaissements',
                kind: K.t,
                onPressed: () => c.push('/encaissements'),
              ),
            ],
          );
        },
      ),
    );
  }
}

class AccountDialog extends StatefulWidget {
  const AccountDialog({super.key, required this.dest});
  final String dest;
  @override
  State<AccountDialog> createState() => _AccountDialogState();
}

class _AccountDialogState extends State<AccountDialog> {
  String method = 'orange_money';
  final holder = TextEditingController(),
      account = TextEditingController(),
      code = TextEditingController();
  Map<String, String> fields = {};
  bool busy = false;

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('Compte bénéficiaire'),
    content: SingleChildScrollView(
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Alert(
            'Un code de vérification a été envoyé à ${widget.dest}. Le nouveau compte remplace l’ancien et sera vérifié par le transporteur avant tout versement.',
            tone: Tone.info,
          ),
          Select<String>(
            'Opérateur ou banque',
            items: _PayoutsScreenState.methods,
            value: method,
            onChanged: (v) => setState(() => method = v ?? method),
          ),
          Field(
            'Titulaire',
            controller: holder,
            error: fields['holder'],
            required: true,
          ),
          Field(
            method == 'bank' ? 'RIB / IBAN' : 'Numéro',
            controller: account,
            hint: method == 'bank' ? 'CI00 0000 …' : '+225XXXXXXXXXX',
            error: fields['account'],
            required: true,
          ),
          Field(
            'Code reçu',
            controller: code,
            keyboard: TextInputType.number,
            error: fields['code'],
            required: true,
          ),
        ],
      ),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context, false),
        child: const Text('Annuler'),
      ),
      FilledButton(
        onPressed: busy
            ? null
            : () async {
                setState(() => busy = true);
                final r = await act(
                  context,
                  () => context.session.api.put('/merchant/payout-account', {
                    'method': method,
                    'holder': holder.text.trim(),
                    'account': account.text.trim(),
                    'code': code.text.trim(),
                  }),
                  success: 'Compte enregistré, en attente de vérification.',
                  onError: (e) => setState(() => fields = e.fields),
                );
                setState(() => busy = false);
                if (r != null && context.mounted) Navigator.pop(context, true);
              },
        child: const Text('Enregistrer'),
      ),
    ],
  );
}
