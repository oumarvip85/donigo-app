import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'batch_flow.dart';

// ---------- B20 ----------
class SendScreen extends StatefulWidget {
  const SendScreen({super.key, this.draft});
  final String? draft;
  @override
  State<SendScreen> createState() => _SendScreenState();
}

class _SendScreenState extends State<SendScreen> {
  static const steps = [
    'Collecte',
    'Destination',
    'Gabarit et poids',
    'Contenu',
    'Service et créneau',
    'Devis',
  ];
  int step = 0;
  final c = {
    for (final k in [
      'pickup_label',
      'recipient_name',
      'recipient_phone',
      'destination_label',
      'weight_g',
      'content',
      'declared_value_xof',
    ])
      k: TextEditingController(),
  };
  String? carrier,
      pickupCommune,
      commune,
      template,
      service,
      slotDate,
      slotStart;
  int cod = 0;
  String? draftId;
  Map? quote, result;
  Map<String, String> fields = {};
  String? err;
  bool busy = false, loadedDraft = false;
  String idem = Api.idemKey();

  Map<String, dynamic> body() {
    int? n(String k) =>
        int.tryParse(c[k]!.text.trim().replaceAll(RegExp(r'\s'), ''));
    String? t(String k) => c[k]!.text.trim().isEmpty ? null : c[k]!.text.trim();
    return {
      'carrier': carrier,
      'service': service,
      'pickup_label': t('pickup_label'),
      'pickup_commune': pickupCommune,
      'recipient_name': t('recipient_name'),
      'recipient_phone': t('recipient_phone'),
      'destination_label': t('destination_label'),
      'destination_commune': commune,
      'template': template,
      'weight_g': n('weight_g'),
      'content': t('content'),
      'declared_value_xof': n('declared_value_xof'),
      'cod_amount_xof': cod > 0 ? cod : null,
    };
  }

  void applyDraft(Map d) {
    for (final k in c.keys) {
      if (d[k] != null) c[k]!.text = '${d[k]}';
    }
    carrier = d['carrier'] ?? carrier;
    pickupCommune = d['pickup_commune'];
    commune = d['destination_commune'];
    template = d['template'];
    service = d['service'];
    cod = (d['cod_amount_xof'] as num?)?.toInt() ?? 0;
  }

  Future<void> saveDraft() async {
    final api = context.session.api;
    final r = await act(
      context,
      () => draftId == null
          ? api.post('/merchant/drafts', {'data': body()})
          : api.put('/merchant/drafts/$draftId', {'data': body()}),
      success: 'Brouillon enregistré.',
    );
    if (r != null) draftId = r['data']['id'];
  }

  bool stepValid() => switch (step) {
    0 =>
      carrier != null &&
          pickupCommune != null &&
          c['pickup_label']!.text.trim().isNotEmpty,
    1 =>
      c['recipient_name']!.text.trim().isNotEmpty &&
          c['recipient_phone']!.text.trim().isNotEmpty &&
          c['destination_label']!.text.trim().isNotEmpty &&
          commune != null,
    2 => (int.tryParse(c['weight_g']!.text.trim()) ?? 0) > 0,
    3 => true,
    4 => service != null,
    _ => quote != null && quote!['billing_error'] == null,
  };

  int stepOfField(String k) => switch (k) {
    'carrier' || 'pickup_label' || 'pickup_commune' => 0,
    'recipient_name' ||
    'recipient_phone' ||
    'destination_label' ||
    'destination_commune' => 1,
    'template' || 'weight_g' => 2,
    'content' || 'declared_value_xof' => 3,
    'service' => 4,
    _ => 5,
  };

  Future<void> getQuote() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
      quote = null;
    });
    try {
      final r = await context.session.api.post(
        '/merchant/shipments/quote',
        body(),
      ) as Map;
      setState(() {
        quote = r['data'] as Map;
        idem = Api.idemKey();
      });
    } on ApiError catch (e) {
      setState(() {
        err = e.message;
        fields = e.fields;
        if (e.fields.isNotEmpty)
          step = e.fields.keys.map(stepOfField).reduce((a, b) => a < b ? a : b);
      });
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> create() async {
    setState(() {
      busy = true;
      err = null;
    });
    try {
      final r = await context.session.api.post('/merchant/shipments', {
        ...body(),
        'quote_id': quote!['quote_id'],
        'slot_date': slotStart != null ? slotDate : null,
        'slot_start': slotStart,
        'draft': draftId,
      }, idem) as Map;
      setState(() => result = r['data'] as Map);
    } on ApiError catch (e) {
      setState(() => err = e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> openCod(Map cur) async {
    final v = await Navigator.of(context).push<int>(
      MaterialPageRoute(
        fullscreenDialog: true,
        builder: (_) => CodSetupScreen(terms: cur['terms'] as Map, amount: cod),
      ),
    );
    if (v != null && v != cod) {
      setState(() => cod = v);
      if (step == 5) await getQuote();
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    if (result != null) return resultView();
    return Scaffold(
      appBar: AppBar(
        title: const Text('Envoyer un colis'),
        actions: [
          Padding(
            padding: const EdgeInsets.only(right: 12),
            child: Center(
              child: Pill('Compte professionnel', tone: Tone.primary),
            ),
          ),
        ],
      ),
      body: Loader(
        load: () async => [
          await loadOptions(context),
          await s.api.get('/merchant/drafts'),
        ],
        builder: (ctx, d, reload) {
          final opts = d[0] as Map;
          final drafts = (d[1]['data'] as List).cast<Map>();
          final carriers = (opts['carriers'] as List).cast<Map>();
          if (carriers.isEmpty)
            return ListView(
              children: const [
                Empty(
                  title: 'Aucun transporteur actif',
                  icon: Icons.local_shipping_outlined,
                ),
              ],
            );
          if (!loadedDraft && widget.draft != null) {
            final x = drafts.where((x) => x['id'] == widget.draft).firstOrNull;
            if (x != null) {
              applyDraft(x['data'] as Map);
              draftId = x['id'];
            }
          }
          loadedDraft = true;
          carrier ??= carriers.first['id'];
          final cur = carrierOf(opts, carrier) ?? carriers.first;
          final communes = (cur['communes'] as List).cast<String>();
          final services = (cur['services'] as List).cast<Map>();
          final tpls = (opts['templates'] as List).cast<Map>();
          return PageBody(
            bottom: Row(
              children: [
                if (step > 0) ...[
                  Expanded(
                    child: Btn(
                      'Précédent',
                      kind: K.o,
                      onPressed: () => setState(() => step--),
                    ),
                  ),
                  const SizedBox(width: 8),
                ],
                Expanded(
                  flex: 2,
                  child: step < 5
                      ? Btn(
                          'Continuer',
                          onPressed: stepValid()
                              ? () {
                                  setState(() => step++);
                                  if (step == 5) getQuote();
                                }
                              : null,
                        )
                      : quote == null
                      ? Btn(
                          'Confirmer le devis',
                          loading: busy,
                          onPressed: getQuote,
                        )
                      : quote!['billing_mode'] == 'invoice'
                      ? Btn(
                          'Confirmer sur facture',
                          loading: busy,
                          onPressed: create,
                        )
                      : Btn('Payer', onPressed: null),
                ),
              ],
            ),
            children: [
              LinearProgressIndicator(
                value: (step + 1) / steps.length,
                color: C.primary,
                backgroundColor: C.primarySoft,
                minHeight: 6,
                borderRadius: BorderRadius.circular(4),
              ),
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 10),
                child: Text(
                  'Étape ${step + 1} sur ${steps.length} · ${steps[step]}',
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
              if (err != null) Alert(err!, tone: Tone.error),
              ...switch (step) {
                0 => [
                  if (drafts.isNotEmpty && draftId == null)
                    ExpansionTile(
                      tilePadding: EdgeInsets.zero,
                      title: Text('Reprendre un brouillon (${drafts.length})'),
                      children: [
                        for (final x in drafts)
                          ListTile(
                            contentPadding: EdgeInsets.zero,
                            title: Text(
                              '${x['data']['recipient_name'] ?? 'Sans destinataire'} · ${x['data']['destination_commune'] ?? ''}',
                            ),
                            subtitle: Text(
                              'Modifié ${Fmt.dt(x['updated_at'])}',
                            ),
                            onTap: () => setState(() {
                              applyDraft(x['data'] as Map);
                              draftId = x['id'];
                            }),
                            trailing: IconButton(
                              tooltip: 'Supprimer le brouillon',
                              icon: const Icon(Icons.delete_outline),
                              onPressed: () async {
                                await act(
                                  ctx,
                                  () => s.api.delete(
                                    '/merchant/drafts/${x['id']}',
                                  ),
                                  success: 'Brouillon supprimé.',
                                );
                                reload();
                              },
                            ),
                          ),
                      ],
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
                        pickupCommune = null;
                        commune = null;
                        service = null;
                        quote = null;
                      }),
                      required: true,
                    ),
                  Field(
                    'Adresse de collecte',
                    controller: c['pickup_label'],
                    error: fields['pickup_label'],
                    required: true,
                    onChanged: (_) => setState(() {}),
                  ),
                  Select<String>(
                    'Commune de collecte',
                    items: {for (final x in communes) x: x},
                    value: pickupCommune,
                    onChanged: (v) => setState(() => pickupCommune = v),
                    error: fields['pickup_commune'],
                    required: true,
                  ),
                ],
                1 => [
                  Field(
                    'Nom du destinataire',
                    controller: c['recipient_name'],
                    error: fields['recipient_name'],
                    required: true,
                    onChanged: (_) => setState(() {}),
                  ),
                  Field(
                    'Téléphone',
                    controller: c['recipient_phone'],
                    keyboard: TextInputType.phone,
                    hint: '+225XXXXXXXXXX',
                    error: fields['recipient_phone'],
                    required: true,
                    onChanged: (_) => setState(() {}),
                  ),
                  Field(
                    'Adresse / repère',
                    controller: c['destination_label'],
                    error: fields['destination_label'],
                    required: true,
                    lines: 2,
                    onChanged: (_) => setState(() {}),
                  ),
                  Select<String>(
                    'Commune',
                    items: {for (final x in communes) x: x},
                    value: commune,
                    onChanged: (v) => setState(() => commune = v),
                    error: fields['destination_commune'],
                    required: true,
                  ),
                ],
                2 => [
                  Choice(
                    title: 'Sans gabarit',
                    subtitle: 'Prix selon le poids',
                    selected: template == null,
                    onTap: () => setState(() => template = null),
                  ),
                  for (final t in tpls)
                    Choice(
                      title: '${t['name']}',
                      subtitle:
                          'jusqu’à ${t['max_weight_g']} g${t['max_length_cm'] != null ? ' · ${t['max_length_cm']}×${t['max_width_cm']}×${t['max_height_cm']} cm' : ''}',
                      selected: template == t['code'],
                      onTap: () => setState(() => template = '${t['code']}'),
                    ),
                  if (fields['template'] != null)
                    Alert(fields['template']!, tone: Tone.error),
                  Field(
                    'Poids (g)',
                    controller: c['weight_g'],
                    keyboard: TextInputType.number,
                    error: fields['weight_g'],
                    required: true,
                    onChanged: (_) => setState(() {}),
                  ),
                ],
                3 => [
                  Field(
                    'Contenu',
                    controller: c['content'],
                    hint: 'ex. Vêtements',
                    error: fields['content'],
                  ),
                  Field(
                    'Valeur déclarée (F CFA)',
                    controller: c['declared_value_xof'],
                    keyboard: TextInputType.number,
                    error: fields['declared_value_xof'],
                  ),
                  const Text(
                    'Photos du colis : non requises pour un envoi professionnel.',
                    style: TextStyle(color: C.muted, fontSize: 12),
                  ),
                ],
                4 => [
                  for (final sv in services)
                    Choice(
                      title: '${sv['name']}',
                      selected: service == sv['code'],
                      onTap: () => setState(() => service = '${sv['code']}'),
                    ),
                  if (services.isEmpty)
                    const Alert(
                      'Aucun service autorisé par vos conditions.',
                      tone: Tone.warn,
                    ),
                  const H('Créneau de collecte (facultatif)'),
                  SlotPicker(
                    carrier: carrier!,
                    date: slotDate,
                    start: slotStart,
                    onChanged: (d, st) => setState(() {
                      slotDate = d;
                      slotStart = st;
                    }),
                  ),
                ],
                _ => [
                  Box(
                    child: Column(
                      children: [
                        KV(
                          'Trajet',
                          '${pickupCommune ?? ''} › ${commune ?? ''}',
                        ),
                        KV('Destinataire', c['recipient_name']!.text),
                        KV('Poids', '${c['weight_g']!.text} g'),
                        if (slotStart != null)
                          KV('Collecte', '${Fmt.date(slotDate)} $slotStart'),
                      ],
                    ),
                  ),
                  const H('Encaissement à la livraison'),
                  if (cur['terms']?['cod_enabled'] == true)
                    Box(
                      onTap: () => openCod(cur),
                      child: Row(
                        children: [
                          const Icon(Icons.payments_outlined, color: C.primary),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Text(
                              cod > 0
                                  ? 'À encaisser : ${Fmt.xof(cod)}'
                                  : 'Aucun encaissement',
                            ),
                          ),
                          Text(
                            cod > 0 ? 'Modifier' : 'Ajouter un encaissement',
                            style: const TextStyle(
                              color: C.primaryDark,
                              fontWeight: FontWeight.w600,
                            ),
                          ),
                        ],
                      ),
                    )
                  else
                    const Alert(
                      'Encaissement non autorisé par vos conditions.',
                      tone: Tone.neutral,
                    ),
                  if (busy && quote == null) const Skeleton(lines: 1),
                  if (quote != null) ...[
                    const H('Devis'),
                    Box(
                      child: Column(
                        children: [
                          for (final l
                              in ((quote!['breakdown'] as Map?)?['lines']
                                      as List? ??
                                  []))
                            KV('${l['label']}', Fmt.xof(l['amount'])),
                          const Divider(height: 20),
                          KV(
                            'Total transport',
                            Fmt.xof(quote!['total_xof']),
                            bold: true,
                          ),
                          if (quote!['cod'] != null) ...[
                            KV(
                              'À encaisser',
                              Fmt.xof(quote!['cod']['amount_xof']),
                            ),
                            KV(
                              'Frais d’encaissement',
                              Fmt.xof(quote!['cod']['fee_xof']),
                            ),
                            KV(
                              'Net estimé reversé',
                              Fmt.xof(quote!['cod']['net_xof']),
                            ),
                          ],
                          Text(
                            'Devis valable jusqu’à ${Fmt.time(quote!['expires_at'])}.',
                            style: const TextStyle(
                              color: C.muted,
                              fontSize: 12,
                            ),
                          ),
                        ],
                      ),
                    ),
                    if (quote!['billing_error'] != null)
                      Alert(
                        '${quote!['billing_error']['message']}',
                        tone: Tone.warn,
                      )
                    else if (quote!['billing_mode'] == 'invoice')
                      const Alert(
                        'Facturation sur compte : ajouté à votre prochaine facture mensuelle.',
                        tone: Tone.info,
                      ),
                  ],
                ],
              },
              const SizedBox(height: 8),
              Btn('Enregistrer le brouillon', kind: K.o, onPressed: saveDraft),
            ],
          );
        },
      ),
    );
  }

  Widget resultView() => Scaffold(
    appBar: AppBar(
      automaticallyImplyLeading: false,
      title: const Text('Colis confirmé'),
    ),
    body: PageBody(
      children: [
        const SizedBox(height: 16),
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
            '${result!['reference']}',
            style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
          ),
        ),
        Center(
          child: Text(
            '${result!['status_label']} · ${Fmt.xof(result!['price_xof'])}',
            style: const TextStyle(color: C.muted),
          ),
        ),
        const SizedBox(height: 20),
        Btn(
          'Suivre le colis',
          onPressed: () => context.pushReplacement('/colis/${result!['id']}'),
        ),
        const SizedBox(height: 8),
        if (context.session.can('labels.print'))
          Btn(
            'Télécharger l’étiquette',
            kind: K.o,
            onPressed: () =>
                context.pushReplacement('/etiquettes?colis=${result!['id']}'),
          ),
        Btn(
          "Retour à l'accueil",
          kind: K.t,
          onPressed: () => context.go('/aujourdhui'),
        ),
      ],
    ),
  );
}

class SlotPicker extends StatefulWidget {
  const SlotPicker({
    super.key,
    required this.carrier,
    required this.date,
    required this.start,
    required this.onChanged,
  });
  final String carrier;
  final String? date, start;
  final void Function(String? date, String? start) onChanged;
  @override
  State<SlotPicker> createState() => _SlotPickerState();
}

class _SlotPickerState extends State<SlotPicker> {
  late String date = widget.date ?? Fmt.ymd(DateTime.now());
  @override
  Widget build(BuildContext context) => SizedBox(
    height: 260,
    child: Loader(
      key: ValueKey(date),
      padding: EdgeInsets.zero,
      load: () => context.session.api.get('/merchant/slots', {
        'carrier': widget.carrier,
        'date': date,
      }),
      builder: (c, d, r) {
        final days = (d['days'] as List).cast<Map>();
        final slots = (d['slots'] as List).cast<Map>();
        return ListView(
          children: [
            Chips<String>(
              items: {
                for (final x in days.where((x) => x['available'] == true))
                  '${x['date']}': Fmt.date(x['date']),
              },
              value: date,
              onChanged: (v) => setState(() {
                date = v;
                widget.onChanged(null, null);
              }),
            ),
            Choice(
              title: 'Sans créneau',
              subtitle: 'Le transporteur planifie la collecte',
              selected: widget.start == null,
              onTap: () => widget.onChanged(null, null),
            ),
            for (final x in slots)
              Choice(
                title: '${x['start']} – ${x['end']}',
                subtitle: x['available'] == true
                    ? '${x['remaining']} place(s)'
                    : 'Complet',
                enabled: x['available'] == true,
                selected: widget.start == x['start'] && widget.date == date,
                onTap: () => widget.onChanged(date, '${x['start']}'),
              ),
          ],
        );
      },
    ),
  );
}

// ---------- B21 ----------
class CodSetupScreen extends StatefulWidget {
  const CodSetupScreen({super.key, required this.terms, required this.amount});
  final Map terms;
  final int amount;
  @override
  State<CodSetupScreen> createState() => _CodSetupScreenState();
}

class _CodSetupScreenState extends State<CodSetupScreen> {
  late bool on = widget.amount > 0;
  late final amount = TextEditingController(
    text: widget.amount > 0 ? '${widget.amount}' : '',
  );
  bool accept = false;

  @override
  Widget build(BuildContext context) {
    final limit = (widget.terms['cod_limit_xof'] as num?)?.toInt() ?? 0;
    final bps = (widget.terms['cod_fee_bps'] as num?)?.toInt() ?? 0;
    final v =
        int.tryParse(amount.text.trim().replaceAll(RegExp(r'\s'), '')) ?? 0;
    final fee = v * bps ~/ 10000;
    final over = limit > 0 && v > limit;
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Encaissement à la livraison')),
      body: PageBody(
        bottom: Row(
          children: [
            Expanded(
              child: Btn(
                'Annuler',
                kind: K.o,
                onPressed: () => Navigator.pop(context),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              flex: 2,
              child: Btn(
                'Enregistrer',
                onPressed: !on
                    ? () => Navigator.pop(context, 0)
                    : v > 0 && !over && accept
                    ? () => Navigator.pop(context, v)
                    : null,
              ),
            ),
          ],
        ),
        children: [
          Container(
            padding: const EdgeInsets.all(14),
            margin: const EdgeInsets.only(bottom: 12),
            decoration: BoxDecoration(
              color: C.primarySoft,
              borderRadius: BorderRadius.circular(12),
            ),
            child: const Text(
              'Le livreur encaisse le prix de vos marchandises auprès du destinataire. Le montant est rapproché par le transporteur puis reversé, frais déduits.',
            ),
          ),
          SwitchListTile(
            value: on,
            onChanged: (x) => setState(() => on = x),
            title: const Text('Encaisser à la livraison'),
            contentPadding: EdgeInsets.zero,
          ),
          if (on) ...[
            Field(
              'Montant des marchandises (F CFA)',
              controller: amount,
              keyboard: TextInputType.number,
              onChanged: (_) => setState(() {}),
              error: over ? 'Supérieur au plafond de ${Fmt.xof(limit)}.' : null,
            ),
            if (limit > 0)
              Alert(
                'Plafond contractuel : ${Fmt.xof(limit)} par colis.',
                tone: Tone.warn,
              ),
            const H('Payeur du transport'),
            Choice(
              title: 'Votre entreprise',
              subtitle: 'Les frais de transport ne sont pas ajoutés au montant encaissé',
              selected: true,
              onTap: () {},
            ),
            const H('Moyen d’encaissement'),
            Choice(title: 'Espèces', selected: true, onTap: () {}),
            const Choice(
              title: 'Mobile money',
              subtitle: 'Indisponible : aucun fournisseur configuré',
              selected: false,
              enabled: false,
              onTap: _noop,
            ),
            Box(
              child: Column(
                children: [
                  KV('Montant encaissé', Fmt.xof(v)),
                  KV('Frais (${bps / 100} %)', Fmt.xof(fee)),
                  KV('Net estimé', Fmt.xof(v - fee), bold: true),
                ],
              ),
            ),
            if (s.can('payouts.read'))
              const Text(
                'Bénéficiaire : compte de versement enregistré dans « Fonds et reversements » (masqué).',
                style: TextStyle(color: C.muted, fontSize: 12),
              ),
            CheckboxListTile(
              value: accept,
              onChanged: (x) => setState(() => accept = x ?? false),
              contentPadding: EdgeInsets.zero,
              controlAffinity: ListTileControlAffinity.leading,
              title: const Text(
                'J’accepte les conditions d’encaissement de mon contrat (frais, plafond, délais de reversement).',
              ),
            ),
          ],
        ],
      ),
    );
  }
}

void _noop() {}
