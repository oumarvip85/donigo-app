import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/files.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

const ticketStatus = {
  'open': 'Ouvert',
  'pending': 'Réponse reçue',
  'resolved': 'Fermé',
};
const ticketCategory = {
  'shipment': 'Colis',
  'billing': 'Facturation',
  'cod': 'Encaissement',
  'account': 'Compte',
  'other': 'Autre',
};
Tone ticketTone(String? s) => switch (s) {
  'pending' => Tone.primary,
  'resolved' => Tone.neutral,
  _ => Tone.info,
};

// ---------- B24 liste ----------
class SupportScreen extends StatefulWidget {
  const SupportScreen({super.key});
  @override
  State<SupportScreen> createState() => _SupportScreenState();
}

class _SupportScreenState extends State<SupportScreen> {
  String status = '';
  final key = GlobalKey<LoaderState>();

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Assistance')),
      body: Loader(
        key: key,
        refreshPath: '/assistance',
        load: () =>
            s.api.get('/merchant/tickets', {'status': status, 'per_page': 50}),
        builder: (c, d, reload) {
          final rows = (d['data'] as List).cast<Map>();
          return PageBody(
            bottom: Btn(
              'Nouveau ticket',
              icon: Icons.add,
              onPressed: () async {
                final id = await c.push<String>('/assistance/nouveau');
                key.currentState?.reload();
                if (id != null && c.mounted) {
                  await c.push('/assistance/$id');
                  key.currentState?.reload();
                }
              },
            ),
            children: [
              const H('Questions fréquentes'),
              Box(
                padding: EdgeInsets.zero,
                child: Column(
                  children: [
                    for (final f in (d['faq'] as List))
                      ExpansionTile(
                        title: Text(
                          '${f['q']}',
                          style: const TextStyle(
                            fontWeight: FontWeight.w600,
                            fontSize: 14,
                          ),
                        ),
                        childrenPadding: const EdgeInsets.fromLTRB(
                          16,
                          0,
                          16,
                          14,
                        ),
                        expandedAlignment: Alignment.centerLeft,
                        children: [Text('${f['a']}')],
                      ),
                  ],
                ),
              ),
              const H('Mes tickets'),
              Chips<String>(
                items: const {
                  '': 'Tous',
                  'open': 'Ouverts',
                  'pending': 'Réponse reçue',
                  'resolved': 'Fermés',
                },
                value: status,
                onChanged: (v) {
                  setState(() => status = v);
                  key.currentState?.reload();
                },
              ),
              const SizedBox(height: 8),
              if (rows.isEmpty)
                const Empty(
                  title: 'Aucun ticket',
                  text: 'Un problème sur un colis, une facture ou un encaissement ? Ouvrez un ticket : le transporteur concerné vous répond ici.',
                  icon: Icons.support_agent,
                ),
              for (final t in rows)
                Box(
                  onTap: () async {
                    await c.push('/assistance/${t['id']}');
                    key.currentState?.reload();
                  },
                  child: Row(
                    children: [
                      if (t['unread'] == true)
                        Container(
                          width: 8,
                          height: 8,
                          margin: const EdgeInsets.only(right: 10),
                          decoration: const BoxDecoration(
                            color: C.primary,
                            shape: BoxShape.circle,
                          ),
                        ),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${t['subject']}',
                              style: TextStyle(
                                fontWeight: t['unread'] == true
                                    ? FontWeight.w700
                                    : FontWeight.w600,
                              ),
                            ),
                            Text(
                              '${t['reference']} · ${ticketCategory[t['category']] ?? t['category']} · ${Fmt.dt(t['updated_at'])}',
                              style: const TextStyle(
                                color: C.muted,
                                fontSize: 12,
                              ),
                            ),
                          ],
                        ),
                      ),
                      Pill(
                        ticketStatus[t['status']] ?? '${t['status']}',
                        tone: ticketTone(t['status']),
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

Widget attachList(List<Picked> files, void Function(int) remove) => Wrap(
  spacing: 6,
  runSpacing: 6,
  children: [
    for (var i = 0; i < files.length; i++)
      InputChip(
        label: Text(files[i].name, overflow: TextOverflow.ellipsis),
        onDeleted: () => remove(i),
      ),
  ],
);

Future<Picked?> pickAttachment(BuildContext c, List<Picked> current) async {
  if (current.length >= 3) {
    toast(c, '3 pièces jointes maximum.', error: true);
    return null;
  }
  final p = await pickFile(const ['pdf', 'jpg', 'jpeg', 'png']);
  if (p != null && p.bytes.length > 5 * 1024 * 1024) {
    if (c.mounted) toast(c, 'Fichier trop lourd (5 Mo maximum).', error: true);
    return null;
  }
  return p;
}

// ---------- B24 création ----------
class NewTicketScreen extends StatefulWidget {
  const NewTicketScreen({super.key, this.shipment});
  final String? shipment;
  @override
  State<NewTicketScreen> createState() => _NewTicketScreenState();
}

class _NewTicketScreenState extends State<NewTicketScreen> {
  String category = 'shipment';
  String? carrier;
  final subject = TextEditingController(),
      body = TextEditingController(),
      ship = TextEditingController();
  final files = <Picked>[];
  Map<String, String> fields = {};
  bool busy = false;

  @override
  void initState() {
    super.initState();
    if (widget.shipment != null) category = 'shipment';
  }

  Future<void> submit() async {
    setState(() {
      busy = true;
      fields = {};
    });
    final api = context.session.api;
    final r = await act(
      context,
      () => api.multipart(
        '/merchant/tickets',
        {
          'category': category,
          if (widget.shipment != null) 'shipment': widget.shipment!,
          if (widget.shipment == null && carrier != null) 'carrier': carrier!,
          'subject': subject.text.trim(),
          'body': body.text.trim(),
        },
        [for (final f in files) UploadFile('files[]', f.name, f.bytes)],
      ),
      success: 'Ticket envoyé au transporteur.',
      onError: (e) => setState(() => fields = e.fields),
    );
    if (!mounted) return;
    setState(() => busy = false);
    if (r == null) return;
    final id = '${r['data']['id']}';
    // depuis la liste : retour avec l'identifiant (la liste ouvre le ticket) ; depuis un colis : ouverture directe
    widget.shipment == null ? context.pop(id) : context.pushReplacement('/assistance/$id');
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final carriers = {for (final c in s.carriers) '${c['id']}': '${c['name']}'};
    carrier ??= carriers.length == 1 ? carriers.keys.first : null;
    return Scaffold(
      appBar: AppBar(title: const Text('Nouveau ticket')),
      body: PageBody(
        bottom: Btn('Envoyer', loading: busy, onPressed: busy ? null : submit),
        children: [
          if (widget.shipment != null)
            const Alert(
              'Ticket rattaché au colis : le transporteur qui le prend en charge est destinataire.',
              tone: Tone.info,
            ),
          Select<String>(
            'Catégorie',
            items: ticketCategory,
            value: category,
            onChanged: (v) => setState(() => category = v ?? category),
            required: true,
            error: fields['category'],
          ),
          if (widget.shipment == null)
            Select<String>(
              'Transporteur concerné',
              items: carriers,
              value: carrier,
              onChanged: (v) => setState(() => carrier = v),
              required: true,
              error: fields['carrier'] ?? fields['shipment'],
              hint: 'Choisir',
            ),
          Field(
            'Objet',
            controller: subject,
            required: true,
            error: fields['subject'],
          ),
          Field(
            'Message',
            controller: body,
            lines: 6,
            required: true,
            error: fields['body'],
            help:
                'Décrivez le problème : référence, date, ce que vous attendez.',
          ),
          const SizedBox(height: 6),
          attachList(files, (i) => setState(() => files.removeAt(i))),
          if (fields.keys.any((k) => k.startsWith('files')))
            Text(
              fields.entries.firstWhere((e) => e.key.startsWith('files')).value,
              style: const TextStyle(color: C.error, fontSize: 12),
            ),
          Align(
            alignment: Alignment.centerLeft,
            child: Btn(
              'Joindre un fichier (PDF, JPG, PNG)',
              kind: K.t,
              icon: Icons.attach_file,
              full: false,
              onPressed: () async {
                final p = await pickAttachment(context, files);
                if (p != null) setState(() => files.add(p));
              },
            ),
          ),
        ],
      ),
    );
  }
}

// ---------- B24 conversation ----------
class TicketScreen extends StatefulWidget {
  const TicketScreen({super.key, required this.id});
  final String id;
  @override
  State<TicketScreen> createState() => _TicketScreenState();
}

class _TicketScreenState extends State<TicketScreen> {
  final key = GlobalKey<LoaderState>();
  final reply = TextEditingController();
  final files = <Picked>[];
  bool busy = false;

  Future<void> send() async {
    if (reply.text.trim().isEmpty) return;
    setState(() => busy = true);
    final api = context.session.api;
    final r = await act(
      context,
      () => api.multipart(
        '/merchant/tickets/${widget.id}/messages',
        {'body': reply.text.trim()},
        [for (final f in files) UploadFile('files[]', f.name, f.bytes)],
      ),
    );
    if (!mounted) return;
    setState(() => busy = false);
    if (r != null) {
      reply.clear();
      files.clear();
      key.currentState?.reload();
    }
  }

  Future<void> close() async {
    if (!await confirm(
      context,
      title: 'Fermer le ticket ?',
      body: 'Vous ne pourrez plus y répondre ; ouvrez un nouveau ticket si besoin.',
      ok: 'Fermer',
      danger: false,
    ))
      return;
    if (!mounted) return;
    await act(
      context,
      () => context.session.api.post('/merchant/tickets/${widget.id}/close', {
        'confirm': true,
      }),
      success: 'Ticket fermé.',
    );
    key.currentState?.reload();
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Ticket')),
      body: Loader(
        key: key,
        load: () => s.api.get('/merchant/tickets/${widget.id}'),
        builder: (c, d, reload) {
          final t = d['data'] as Map;
          final closed = t['status'] == 'resolved';
          return PageBody(
            bottom: closed
                ? const Alert('Ticket fermé.', tone: Tone.neutral)
                : Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      attachList(
                        files,
                        (i) => setState(() => files.removeAt(i)),
                      ),
                      Row(
                        children: [
                          IconButton(
                            tooltip: 'Joindre un fichier',
                            icon: const Icon(Icons.attach_file),
                            onPressed: () async {
                              final p = await pickAttachment(c, files);
                              if (p != null) setState(() => files.add(p));
                            },
                          ),
                          Expanded(
                            child: TextField(
                              controller: reply,
                              minLines: 1,
                              maxLines: 4,
                              decoration: const InputDecoration(
                                hintText: 'Votre réponse',
                              ),
                            ),
                          ),
                          IconButton(
                            tooltip: 'Envoyer',
                            icon: busy
                                ? const SizedBox(
                                    width: 20,
                                    height: 20,
                                    child: CircularProgressIndicator(
                                      strokeWidth: 2,
                                    ),
                                  )
                                : const Icon(Icons.send, color: C.primary),
                            onPressed: busy ? null : send,
                          ),
                        ],
                      ),
                    ],
                  ),
            children: [
              Text(
                '${t['subject']}',
                style: const TextStyle(
                  fontSize: 18,
                  fontWeight: FontWeight.w700,
                ),
              ),
              const SizedBox(height: 6),
              Wrap(
                spacing: 6,
                runSpacing: 6,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  Pill(
                    ticketStatus[t['status']] ?? '',
                    tone: ticketTone(t['status']),
                  ),
                  Text(
                    '${t['reference']} · ${ticketCategory[t['category']] ?? ''} · ${t['carrier'] ?? ''}',
                    style: const TextStyle(color: C.muted, fontSize: 12),
                  ),
                ],
              ),
              if (t['shipment'] != null)
                TextButton.icon(
                  onPressed: () => c.push('/colis/${t['shipment']['id']}'),
                  icon: const Icon(Icons.inventory_2_outlined),
                  label: Text('Colis ${t['shipment']['reference']}'),
                ),
              const SizedBox(height: 12),
              for (final m in (t['messages'] as List))
                _Bubble(m: m as Map, ticket: widget.id),
              if (!closed)
                Align(
                  alignment: Alignment.centerRight,
                  child: TextButton(
                    onPressed: close,
                    child: const Text('Fermer le ticket'),
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}

class _Bubble extends StatelessWidget {
  const _Bubble({required this.m, required this.ticket});
  final Map m;
  final String ticket;

  @override
  Widget build(BuildContext context) {
    final side = '${m['side']}';
    if (side == 'system') {
      return Padding(
        padding: const EdgeInsets.symmetric(vertical: 8),
        child: Center(
          child: Text(
            '${m['body']} · ${Fmt.dt(m['at'])}',
            style: const TextStyle(color: C.muted, fontSize: 12),
          ),
        ),
      );
    }
    final me = side == 'me';
    return Align(
      alignment: me ? Alignment.centerRight : Alignment.centerLeft,
      child: Container(
        constraints: const BoxConstraints(maxWidth: 520),
        margin: const EdgeInsets.only(bottom: 10),
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: me ? C.primarySoft : C.surface,
          border: Border.all(color: C.border),
          borderRadius: BorderRadius.circular(12),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '${m['author']} · ${Fmt.dt(m['at'])}',
              style: const TextStyle(color: C.muted, fontSize: 12),
            ),
            const SizedBox(height: 4),
            Text('${m['body']}'),
            for (final a in (m['attachments'] as List))
              TextButton.icon(
                style: TextButton.styleFrom(padding: EdgeInsets.zero),
                icon: const Icon(Icons.attach_file, size: 16),
                label: Text('${a['name']}'),
                onPressed: () => act(
                  context,
                  () async => openDownload(
                    await context.session.api.download(
                      '/merchant/tickets/$ticket/messages/${m['id']}/attachments/${a['index']}',
                    ),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}
