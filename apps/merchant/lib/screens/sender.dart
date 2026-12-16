import 'dart:async';

import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/city.dart';
import '../core/api.dart';
import '../core/files.dart';
import '../core/contacts.dart';
import '../core/geo.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// Écrans de l'expéditeur (phase C dans l'application unique, D35) : livraisons, messagerie, preuve, avis,
/// relivraison, réclamations, carnet d'adresses, destinataires, notifications, compte, aide.

const shipStatusFr = {
  'ASSIGNED': 'Livreur attribué',
  'EN_ROUTE_PICKUP': 'Livreur en route vers vous',
  'ARRIVED_PICKUP': 'Livreur arrivé au point de collecte',
  'COLLECTED': 'Colis collecté',
  'EN_ROUTE_DROPOFF': 'En route vers le destinataire',
  'ARRIVED_DROPOFF': 'Livreur arrivé chez le destinataire',
  'DELIVERED': 'Livré',
  'FAILED_ATTEMPT': 'Tentative échouée',
  'RESCHEDULED': 'Nouvelle tentative programmée',
  'RETURN_PENDING': 'Retour demandé',
  'RETURNING': 'Retour en cours',
  'RETURNED': 'Retourné à l’expéditeur',
  'CANCELLED': 'Annulée',
};
const reqStatusFr = {
  'searching': ('Recherche d’un livreur', Tone.warn),
  'matched': ('Livreur trouvé', Tone.success),
  'expired': ('Aucun livreur trouvé', Tone.neutral),
  'cancelled': ('Annulée', Tone.error),
};
const claimStatusFr = {
  'open': ('En étude', Tone.warn),
  'awaiting_info': ('Complément demandé', Tone.info),
  'approved': ('Approuvée', Tone.success),
  'rejected': ('Refusée', Tone.error),
  'escalated': ('Transmise à la plateforme', Tone.info),
};

bool isPersonal(BuildContext c) => SessionScope.of(c).stage.name == 'personal';

/// Barre basse de l'espace expéditeur particulier (accueil, livraisons, notifications, compte).
class SenderNav extends StatelessWidget {
  const SenderNav(this.index, {super.key});
  final int index;
  static const _items = [
    ('/expedier', Icons.home_outlined, Icons.home_rounded, 'Accueil'),
    ('/livraisons', Icons.inventory_2_outlined, Icons.inventory_2, 'Livraisons'),
    ('/alertes', Icons.notifications_none, Icons.notifications, 'Notifications'),
    ('/moncompte', Icons.person_outline, Icons.person, 'Compte'),
  ];

  @override
  Widget build(BuildContext context) {
    if (!isPersonal(context)) return const SizedBox.shrink();
    final unread = SessionScope.of(context).unread;
    return Container(
      decoration: const BoxDecoration(
        color: C.surface,
        border: Border(top: BorderSide(color: C.border)),
        boxShadow: [BoxShadow(color: Color(0x0F000000), blurRadius: 10, offset: Offset(0, -2))],
      ),
      child: SafeArea(
        top: false,
        child: SizedBox(
          height: 64,
          child: Row(
            children: [
              for (var i = 0; i < _items.length; i++)
                Expanded(
                  child: Semantics(
                    selected: i == index,
                    button: true,
                    label: _items[i].$4,
                    child: InkWell(
                      onTap: i == index ? null : () => context.go(_items[i].$1),
                      child: Column(
                        children: [
                          AnimatedContainer(
                            duration: const Duration(milliseconds: 200),
                            height: 3,
                            width: i == index ? 36 : 0,
                            decoration: BoxDecoration(
                              color: C.primary,
                              borderRadius: BorderRadius.vertical(bottom: Radius.circular(3)),
                            ),
                          ),
                          const Spacer(),
                          Badge(
                            isLabelVisible: i == 2 && unread > 0,
                            smallSize: 8,
                            backgroundColor: C.primary,
                            child: Icon(i == index ? _items[i].$3 : _items[i].$2, size: 26, color: i == index ? C.primary : C.muted),
                          ),
                          const SizedBox(height: 4),
                          ExcludeSemantics(
                            child: Text(
                              _items[i].$4,
                              maxLines: 1,
                              style: TextStyle(fontSize: 12.5, fontWeight: i == index ? FontWeight.w800 : FontWeight.w500, color: i == index ? C.primary : C.muted),
                            ),
                          ),
                          const Spacer(),
                        ],
                      ),
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

AppBar senderBar(BuildContext context, String title, {String? fallback, List<Widget>? actions}) => AppBar(
  title: Text(title),
  automaticallyImplyLeading: false,
  leading: fallback == null ? null : IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, fallback)),
  actions: actions,
);

Future<String?> askText(BuildContext context, String title, String label, {String? hint, String ok = 'Valider', int lines = 3}) async {
  final ctl = TextEditingController();
  final r = await showDialog<String>(
    context: context,
    builder: (x) => AlertDialog(
      title: Text(title),
      content: Field(label, controller: ctl, hint: hint, lines: lines),
      actions: [
        TextButton(onPressed: () => Navigator.pop(x), child: const Text('Annuler')),
        FilledButton(onPressed: () => Navigator.pop(x, ctl.text.trim()), child: Text(ok)),
      ],
    ),
  );
  return r;
}

Future<bool> ask(BuildContext context, String title, String text, {String ok = 'Confirmer', bool danger = false}) async =>
    await showDialog<bool>(
      context: context,
      builder: (x) => AlertDialog(
        title: Text(title),
        content: Text(text),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Retour')),
          FilledButton(
            style: danger ? FilledButton.styleFrom(backgroundColor: C.error, backgroundBuilder: plainBackground) : null,
            onPressed: () => Navigator.pop(x, true),
            child: Text(ok),
          ),
        ],
      ),
    ) ??
    false;

/// Image privée chargée avec le jeton (preuve, pièce jointe).
class AuthImage extends StatefulWidget {
  const AuthImage(this.path, {super.key, this.height = 180, this.label = 'Photo'});
  final String path;
  final double height;
  final String label;
  @override
  State<AuthImage> createState() => _AuthImageState();
}

class _AuthImageState extends State<AuthImage> {
  Uint8List? bytes;
  bool failed = false;

  @override
  void initState() {
    super.initState();
    context.session.api
        .download(widget.path)
        .then(
          (d) {
            if (mounted) setState(() => bytes = d.bytes);
          },
          onError: (_) {
            if (mounted) setState(() => failed = true);
          },
        );
  }

  @override
  Widget build(BuildContext context) => Semantics(
    image: true,
    label: widget.label,
    child: ClipRRect(
      borderRadius: BorderRadius.circular(10),
      child: Container(
        height: widget.height,
        width: double.infinity,
        color: C.bg,
        alignment: Alignment.center,
        child: failed
            ? const Text('Image indisponible', style: TextStyle(color: C.muted))
            : bytes == null
            ? CircularProgressIndicator(color: C.primary)
            : GestureDetector(
                onTap: () => showDialog(
                  context: context,
                  builder: (x) => Dialog(child: InteractiveViewer(child: Image.memory(bytes!))),
                ),
                child: Image.memory(bytes!, fit: BoxFit.cover, width: double.infinity, height: widget.height),
              ),
      ),
    ),
  );
}

// ---------- C24 / C48 / C50 Mes livraisons ----------

/// Dernière liste reçue : consultable hors connexion, en lecture seule (C50).
final Map<String, (DateTime, List)> _offlineCache = {};

class DeliveriesScreen extends StatefulWidget {
  const DeliveriesScreen({super.key, this.q});
  final String? q;
  @override
  State<DeliveriesScreen> createState() => _DeliveriesScreenState();
}

class _DeliveriesScreenState extends State<DeliveriesScreen> {
  String tab = '';
  late final TextEditingController q = TextEditingController(text: widget.q ?? '');
  final key = GlobalKey<LoaderState>();
  Timer? _debounce;

  @override
  void dispose() {
    _debounce?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: senderBar(context, 'Mes livraisons', fallback: isPersonal(context) ? null : '/expedier'),
      bottomNavigationBar: const SenderNav(1),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 760),
              child: Column(
                children: [
                  TextField(
                    controller: q,
                    decoration: const InputDecoration(labelText: 'Rechercher (référence, destinataire, commune)', prefixIcon: Icon(Icons.search)),
                    onChanged: (_) {
                      _debounce?.cancel();
                      _debounce = Timer(const Duration(milliseconds: 400), () => key.currentState?.reload());
                    },
                  ),
                  Chips<String>(
                    items: const {'': 'Toutes', 'active': 'En cours', 'done': 'Terminées', 'cancelled': 'Annulées'},
                    value: tab,
                    onChanged: (v) {
                      setState(() => tab = v);
                      key.currentState?.reload();
                    },
                  ),
                ],
              ),
            ),
          ),
          Expanded(
            child: Loader(
              key: key,
              refreshPath: '/livraisons',
              load: () async {
                final k = '$tab|${q.text.trim()}';
                try {
                  final r = await context.session.api.get('/sender/requests', {if (tab.isNotEmpty) 'tab': tab, if (q.text.trim().isNotEmpty) 'q': q.text.trim()}) as Map;
                  final rows = r['data'] as List;
                  _offlineCache[k] = (DateTime.now(), rows);
                  return {'rows': rows, 'cached': null};
                } on ApiError catch (e) {
                  final c = _offlineCache[k];
                  if ((e.code == 'offline' || e.code == 'timeout') && c != null) return {'rows': c.$2, 'cached': c.$1};
                  rethrow;
                }
              },
              builder: (c, d, reload) {
                final rows = d['rows'] as List;
                final cached = d['cached'] as DateTime?;
                return PageBody(
                  children: [
                    if (cached != null) Alert('Hors connexion : données enregistrées à ${Fmt.time(cached.toIso8601String())}, en lecture seule. Tirez pour réessayer.', tone: Tone.warn),
                    if (rows.isEmpty)
                      q.text.trim().isNotEmpty || tab.isNotEmpty
                          ? const Empty(title: 'Aucun résultat', text: 'Modifiez la recherche ou le filtre.', icon: Icons.search_off)
                          : Empty(
                              title: 'Aucune livraison',
                              text: 'Envoyez votre premier colis : les livreurs proches reçoivent votre demande et vous suivez la course ici.',
                              icon: Icons.inventory_2_outlined,
                              action: cached != null ? null : Btn('Envoyer mon premier colis', full: false, onPressed: () => context.push('/demandes/nouvelle')),
                            ),
                    for (final r in rows) DeliveryTile(r),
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

class DeliveryTile extends StatelessWidget {
  const DeliveryTile(this.r, {super.key});
  final Map r;

  @override
  Widget build(BuildContext context) {
    final ss = r['shipment_status'];
    return Box(
      onTap: () => context.push('/demandes/${r['id']}'),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('${r['route']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                Text(
                  [
                    r['shipment_reference'] ?? r['reference'],
                    if (r['group'] is Map) 'envoi groupé ${r['group']['reference']} (${r['group']['position']}/${r['group']['count']})',
                    if (r['recipient'] != null) 'pour ${r['recipient']}',
                    r['scheduled_at'] != null ? 'prévue ${Fmt.dt(r['scheduled_at'])}' : Fmt.dt(r['created_at']),
                  ].join(' · '),
                  style: const TextStyle(color: C.muted, fontSize: 13),
                ),
                const SizedBox(height: 6),
                ss != null ? Pill(shipStatusFr[ss] ?? '$ss', tone: shipmentTone('$ss')) : Pill(reqStatusFr[r['status']]?.$1 ?? '${r['status']}', tone: reqStatusFr[r['status']]?.$2 ?? Tone.neutral),
              ],
            ),
          ),
          Text(Fmt.xof(r['price_xof']), style: const TextStyle(fontWeight: FontWeight.w700)),
          const Icon(Icons.chevron_right),
        ],
      ),
    );
  }
}

// ---------- C19 Messagerie livreur ----------

class ChatScreen extends StatefulWidget {
  const ChatScreen({super.key, required this.id});
  final String id;
  @override
  State<ChatScreen> createState() => _ChatScreenState();
}

class _ChatScreenState extends State<ChatScreen> {
  List msgs = [];
  bool writable = false, busy = false, loaded = false;
  Object? error;
  Timer? _poll;
  final ctl = TextEditingController();
  final scroll = ScrollController();

  @override
  void initState() {
    super.initState();
    load();
    _poll = Timer.periodic(const Duration(seconds: 6), (_) => load());
  }

  @override
  void dispose() {
    _poll?.cancel();
    super.dispose();
  }

  Future<void> load() async {
    try {
      final r = await context.session.api.get('/sender/requests/${widget.id}/messages') as Map;
      if (!mounted) return;
      final grew = (r['data'] as List).length != msgs.length;
      setState(() {
        msgs = r['data'] as List;
        writable = r['writable'] == true;
        loaded = true;
        error = null;
      });
      if (grew) WidgetsBinding.instance.addPostFrameCallback((_) => scroll.hasClients ? scroll.jumpTo(scroll.position.maxScrollExtent) : null);
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<void> send({String? text, Picked? photo}) async {
    final body = (text ?? ctl.text).trim();
    if (body.isEmpty && photo == null) return;
    setState(() => busy = true);
    final key = Api.idemKey();
    final ok = await act(context, () async {
      // même clé en cas de nouvel essai : le serveur ne crée pas de doublon
      if (photo != null) {
        return context.session.api.multipartWithKey('/sender/requests/${widget.id}/messages', {if (body.isNotEmpty) 'body': body}, [UploadFile('photo', photo.name, photo.bytes)], key);
      }
      return context.session.api.post('/sender/requests/${widget.id}/messages', {'body': body}, key);
    });
    if (ok != null) {
      if (text == null) ctl.clear();
      await load();
    }
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: senderBar(context, 'Messages avec le livreur', fallback: '/demandes/${widget.id}'),
      body: !loaded
          ? (error != null ? ErrorView(error!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
          : Column(
              children: [
                if (error != null) Alert('$error', tone: Tone.warn),
                Expanded(
                  child: msgs.isEmpty
                      ? const Empty(title: 'Aucun message', text: 'Précisez un repère ou votre disponibilité au livreur.', icon: Icons.chat_bubble_outline)
                      : ListView.builder(
                          controller: scroll,
                          padding: const EdgeInsets.all(16),
                          itemCount: msgs.length,
                          itemBuilder: (c, i) {
                            final m = msgs[i] as Map;
                            final mine = m['mine'] == true;
                            return Align(
                              alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
                              child: Container(
                                constraints: const BoxConstraints(maxWidth: 420),
                                margin: const EdgeInsets.only(bottom: 8),
                                padding: const EdgeInsets.all(10),
                                decoration: BoxDecoration(
                                  color: mine ? C.primarySoft : C.surface,
                                  border: Border.all(color: C.border),
                                  borderRadius: BorderRadius.circular(12),
                                ),
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    if (m['attachment'] != null)
                                      SizedBox(width: 240, child: AuthImage('/sender/requests/${widget.id}/messages/${m['id']}/attachment', height: 160, label: 'Photo envoyée')),
                                    if (m['body'] != null) Text('${m['body']}'),
                                    const SizedBox(height: 2),
                                    Text(
                                      '${mine ? 'Vous' : 'Livreur'} · ${Fmt.time(m['created_at'])}${mine && m['read_at'] != null ? ' · lu' : ''}',
                                      style: const TextStyle(color: C.muted, fontSize: 11),
                                    ),
                                  ],
                                ),
                              ),
                            );
                          },
                        ),
                ),
                if (!writable)
                  const Padding(
                    padding: EdgeInsets.all(12),
                    child: Alert('Conversation close pour cette livraison.', tone: Tone.neutral),
                  )
                else
                  SafeArea(
                    top: false,
                    child: Container(
                      decoration: const BoxDecoration(
                        color: C.surface,
                        border: Border(top: BorderSide(color: C.border)),
                      ),
                      padding: const EdgeInsets.fromLTRB(8, 6, 8, 6),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Align(
                            alignment: Alignment.centerLeft,
                            child: Wrap(
                              spacing: 6,
                              children: [
                                for (final t in ['Je suis disponible', 'Voici le repère : ', 'Merci, à tout de suite'])
                                  ActionChip(
                                    label: Text(t),
                                    onPressed: busy ? null : () => t.endsWith(': ') ? ctl.text = t : send(text: t),
                                  ),
                              ],
                            ),
                          ),
                          Row(
                            children: [
                              IconButton(
                                tooltip: 'Joindre une photo',
                                icon: const Icon(Icons.photo_camera_outlined),
                                onPressed: busy
                                    ? null
                                    : () async {
                                        final p = await pickFile(['jpg', 'jpeg', 'png']);
                                        if (p != null && mounted) await send(photo: p);
                                      },
                              ),
                              Expanded(
                                child: TextField(
                                  controller: ctl,
                                  minLines: 1,
                                  maxLines: 4,
                                  decoration: const InputDecoration(labelText: 'Votre message'),
                                ),
                              ),
                              IconButton.filled(
                                tooltip: 'Envoyer',
                                style: IconButton.styleFrom(backgroundColor: C.primary).copyWith(backgroundBuilder: gradientBackground),
                                icon: busy ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)) : const Icon(Icons.send),
                                onPressed: busy ? null : () => send(),
                              ),
                            ],
                          ),
                        ],
                      ),
                    ),
                  ),
              ],
            ),
    );
  }
}

// ---------- C22 Évaluer le livreur ----------

class ReviewScreen extends StatefulWidget {
  const ReviewScreen({super.key, required this.id});
  final String id;
  @override
  State<ReviewScreen> createState() => _ReviewScreenState();
}

class _ReviewScreenState extends State<ReviewScreen> {
  int rating = 0;
  final tags = <String>{};
  final comment = TextEditingController();
  bool busy = false;
  String? err;
  static const _tags = {'punctuality': 'Ponctualité', 'care': 'Soin du colis', 'communication': 'Communication'};

  Future<void> submit() async {
    if (rating == 0) return setState(() => err = 'Choisissez une note de 1 à 5 étoiles.');
    setState(() {
      busy = true;
      err = null;
    });
    final r = await act(
      context,
      () => context.session.api.post('/sender/requests/${widget.id}/review', {'rating': rating, 'tags': tags.toList(), 'comment': comment.text.trim().isEmpty ? null : comment.text.trim()}),
      success: 'Merci pour votre avis.',
      onError: (e) => setState(() => err = e.message),
    );
    if (mounted) setState(() => busy = false);
    if (r != null && mounted) back(context, '/demandes/${widget.id}');
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, 'Noter le livreur', fallback: '/demandes/${widget.id}'),
    body: PageBody(
      bottom: Row(
        children: [
          Expanded(
            child: Btn('Plus tard', kind: K.t, onPressed: () => context.go('/livraisons')),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Btn('Envoyer mon avis', loading: busy, onPressed: submit),
          ),
        ],
      ),
      children: [
        if (err != null) Alert(err!, tone: Tone.error),
        const Center(
          child: Text('Comment s’est passée la livraison ?', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700)),
        ),
        const SizedBox(height: 12),
        Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            for (var i = 1; i <= 5; i++)
              IconButton(
                tooltip: '$i étoile${i > 1 ? 's' : ''}',
                iconSize: 40,
                isSelected: rating >= i,
                icon: Icon(rating >= i ? Icons.star : Icons.star_border, color: rating >= i ? const Color(0xFFB88700) : C.muted),
                onPressed: () => setState(() => rating = i),
              ),
          ],
        ),
        const SizedBox(height: 8),
        Wrap(
          spacing: 8,
          children: [
            for (final e in _tags.entries)
              FilterChip(label: Text(e.value), selected: tags.contains(e.key), selectedColor: C.primarySoft, onSelected: (v) => setState(() => v ? tags.add(e.key) : tags.remove(e.key))),
          ],
        ),
        const SizedBox(height: 12),
        Field('Commentaire (facultatif)', controller: comment, lines: 3),
        const Text('Une seule note par livraison. Elle contribue à la note publique du livreur.', style: TextStyle(color: C.muted, fontSize: 12)),
      ],
    ),
  );
}

// ---------- C34–C36 Relivraison ----------

class RetryScreen extends StatefulWidget {
  const RetryScreen({super.key, required this.id});
  final String id;
  @override
  State<RetryScreen> createState() => _RetryScreenState();
}

class _RetryScreenState extends State<RetryScreen> {
  DateTime day = DateTime.now();
  int? hour;
  final note = TextEditingController();
  bool busy = false;
  String? err;

  List<int> get hours {
    final now = DateTime.now();
    return [
      for (var h = 8; h <= 19; h++)
        if (DateTime(day.year, day.month, day.day, h).isAfter(now.add(const Duration(minutes: 30)))) h,
    ];
  }

  Future<void> submit() async {
    if (hour == null) return setState(() => err = 'Choisissez un créneau.');
    setState(() {
      busy = true;
      err = null;
    });
    final slot = DateTime(day.year, day.month, day.day, hour!);
    final r = await act(
      context,
      () =>
          context.session.api.post('/sender/requests/${widget.id}/attempt', {'decision': 'retry', 'slot': slot.toUtc().toIso8601String(), 'note': note.text.trim().isEmpty ? null : note.text.trim()}),
      success: 'Nouvelle tentative programmée le ${Fmt.dt(slot.toIso8601String())}.',
      onError: (e) => setState(() => err = e.message),
    );
    if (mounted) setState(() => busy = false);
    if (r != null && mounted) back(context, '/demandes/${widget.id}');
  }

  @override
  Widget build(BuildContext context) {
    final days = [for (var i = 0; i < 7; i++) DateTime.now().add(Duration(days: i))];
    const wd = ['lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];
    return Scaffold(
      appBar: senderBar(context, 'Nouvelle tentative', fallback: '/demandes/${widget.id}'),
      body: PageBody(
        bottom: Btn(hour == null ? 'Choisissez un créneau' : 'Confirmer la nouvelle tentative', loading: busy, onPressed: hour == null ? null : submit),
        children: [
          if (err != null) Alert(err!, tone: Tone.error),
          const Text('Le même livreur repasse au créneau choisi, sans frais supplémentaires sur l’application. Convenez-en avec lui par message si besoin.'),
          const H('Jour'),
          Chips<int>(
            items: {for (var i = 0; i < days.length; i++) i: i == 0 ? 'Aujourd’hui' : '${wd[days[i].weekday - 1]} ${Fmt.two(days[i].day)}/${Fmt.two(days[i].month)}'},
            value: days.indexWhere((x) => x.day == day.day && x.month == day.month),
            onChanged: (i) => setState(() {
              day = days[i];
              hour = null;
            }),
          ),
          const H('Créneau'),
          if (hours.isEmpty) const Alert('Plus de créneau aujourd’hui : choisissez un autre jour.', tone: Tone.info),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final h in hours) ChoiceChip(label: Text('${Fmt.two(h)}:00 – ${Fmt.two(h + 1)}:00'), selected: hour == h, selectedColor: C.primarySoft, onSelected: (_) => setState(() => hour = h)),
            ],
          ),
          const SizedBox(height: 12),
          Field('Instructions pour le livreur (facultatif)', controller: note, hint: 'Ex. appeler 10 minutes avant'),
        ],
      ),
    );
  }
}

// ---------- C37 Ouvrir une réclamation ----------

class NewClaimScreen extends StatefulWidget {
  const NewClaimScreen({super.key, required this.id});
  final String id;
  @override
  State<NewClaimScreen> createState() => _NewClaimScreenState();
}

class _NewClaimScreenState extends State<NewClaimScreen> {
  String reason = 'damaged';
  final desc = TextEditingController(), amount = TextEditingController();
  final files = <Picked>[];
  bool busy = false;
  String? err;
  Map<String, String> fields = {};
  static const reasons = {'damaged': 'Endommagé', 'lost': 'Perdu', 'missing_item': 'Article manquant', 'late': 'Retard', 'wrong_delivery': 'Erreur de remise', 'other': 'Autre'};

  Future<void> submit() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    try {
      final r = await context.session.api.multipart(
        '/sender/claims',
        {'request': widget.id, 'reason': reason, 'description': desc.text.trim(), 'amount_requested_xof': amount.text.replaceAll(RegExp(r'\D'), '')},
        [for (var i = 0; i < files.length; i++) UploadFile('files[$i]', files[i].name, files[i].bytes)],
      ) as Map;
      if (mounted) {
        toast(context, 'Réclamation ${(r['data'] as Map)['reference']} envoyée.');
        context.pushReplacement('/reclamations/${(r['data'] as Map)['id']}');
      }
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
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, 'Signaler un problème', fallback: '/demandes/${widget.id}'),
    body: PageBody(
      bottom: Btn('Envoyer la réclamation', loading: busy, onPressed: submit),
      children: [
        if (err != null) Alert(err!, tone: Tone.error),
        const H('Motif'),
        Chips<String>(items: reasons, value: reason, onChanged: (v) => setState(() => reason = v)),
        const SizedBox(height: 8),
        Field('Description', controller: desc, lines: 4, required: true, hint: 'Que s’est-il passé ? (10 caractères minimum)', error: fields['description']),
        Field(
          'Montant demandé (F CFA)',
          controller: amount,
          required: true,
          keyboard: TextInputType.number,
          formatters: [FilteringTextInputFormatter.digitsOnly],
          help: 'Montant que vous estimez dû. Il est étudié par le prestataire ; aucun montant n’est acquis avant décision.',
          error: fields['amount_requested_xof'],
        ),
        const H('Photos ou justificatifs'),
        for (final f in files)
          ListTile(
            contentPadding: EdgeInsets.zero,
            leading: const Icon(Icons.attach_file),
            title: Text(f.name),
            trailing: IconButton(tooltip: 'Retirer ${f.name}', icon: const Icon(Icons.close), onPressed: () => setState(() => files.remove(f))),
          ),
        if (files.length < 5)
          Btn(
            'Ajouter un fichier',
            kind: K.o,
            icon: Icons.add_a_photo_outlined,
            onPressed: () async {
              final p = await pickFile(['jpg', 'jpeg', 'png', 'pdf']);
              if (p != null) setState(() => files.add(p));
            },
          ),
        if (fields.keys.any((k) => k.startsWith('files'))) Text(fields.entries.firstWhere((e) => e.key.startsWith('files')).value, style: const TextStyle(color: C.error)),
        const SizedBox(height: 12),
        const Alert('Conservez l’emballage et le colis jusqu’à la décision.', tone: Tone.primary),
      ],
    ),
  );
}

// ---------- C38 Suivi de réclamation ----------

class ClaimsScreen extends StatelessWidget {
  const ClaimsScreen({super.key});
  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, 'Mes réclamations', fallback: '/moncompte'),
    body: Loader(
      refreshPath: '/reclamations',
      load: () async => ((await context.session.api.get('/sender/claims')) as Map)['data'],
      builder: (c, d, reload) => PageBody(
        children: [
          if ((d as List).isEmpty) const Empty(title: 'Aucune réclamation', text: 'En cas de problème, ouvrez une réclamation depuis la fiche de la livraison.', icon: Icons.report_outlined),
          for (final x in d)
            Box(
              onTap: () => context.push('/reclamations/${x['id']}'),
              child: Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('${x['reference']} · ${x['reason_label']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                        Text('Colis ${x['shipment_reference'] ?? '—'} · ${Fmt.date(x['created_at'])}', style: const TextStyle(color: C.muted, fontSize: 13)),
                      ],
                    ),
                  ),
                  Pill(claimStatusFr[x['status']]?.$1 ?? '${x['status']}', tone: claimStatusFr[x['status']]?.$2 ?? Tone.neutral),
                ],
              ),
            ),
        ],
      ),
    ),
  );
}

class ClaimScreen extends StatelessWidget {
  const ClaimScreen({super.key, required this.id});
  final String id;

  @override
  Widget build(BuildContext context) {
    final key = GlobalKey<LoaderState>();
    const ev = {
      'opened': 'Réclamation ouverte',
      'owner_info': 'Complément envoyé',
      'take': 'Prise en charge',
      'request_info': 'Complément demandé',
      'approve': 'Approuvée',
      'reject': 'Refusée',
      'escalate': 'Transmise à la plateforme',
    };
    return Scaffold(
      appBar: senderBar(context, 'Réclamation', fallback: '/reclamations'),
      body: Loader(
        key: key,
        load: () async => ((await context.session.api.get('/sender/claims/$id')) as Map)['data'],
        builder: (c, d, reload) {
          final st = claimStatusFr[d['status']];
          return PageBody(
            bottom: d['can_add'] == true
                ? Btn(
                    'Ajouter un justificatif',
                    kind: K.o,
                    icon: Icons.attach_file,
                    onPressed: () async {
                      final p = await pickFile(['jpg', 'jpeg', 'png', 'pdf']);
                      if (!context.mounted) return;
                      final msg = await askText(context, 'Ajouter un complément', 'Message (facultatif)', ok: 'Envoyer');
                      if (msg == null || !context.mounted) return;
                      await act(
                        context,
                        () => context.session.api.multipart('/sender/claims/$id/info', {if (msg.isNotEmpty) 'body': msg}, [if (p != null) UploadFile('files[0]', p.name, p.bytes)]),
                        success: 'Complément envoyé.',
                      );
                      await reload();
                    },
                  )
                : Btn(
                    'Contacter l’assistance',
                    kind: K.t,
                    onPressed: () => context.push('/aide/nouvelle?demande=${d['request_id'] ?? ''}&sujet=${Uri.encodeComponent('Réclamation ${d['reference']}')}'),
                  ),
            children: [
              Container(
                padding: const EdgeInsets.all(16),
                margin: const EdgeInsets.only(bottom: 12),
                decoration: BoxDecoration(
                  gradient: LinearGradient(colors: [C.plum, C.heroEnd]),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: Text(
                        '${d['reference']}',
                        style: const TextStyle(color: Colors.white, fontSize: 18, fontWeight: FontWeight.w800),
                      ),
                    ),
                    Pill(st?.$1 ?? '${d['status']}', tone: st?.$2 ?? Tone.neutral),
                  ],
                ),
              ),
              Box(
                child: Column(
                  children: [
                    KV('Motif', '${d['reason_label']}'),
                    KV('Colis', '${d['shipment_reference'] ?? '—'}'),
                    KV('Montant demandé', Fmt.xof(d['amount_requested_xof'])),
                    if (d['amount_approved_xof'] != null) KV('Montant approuvé', Fmt.xof(d['amount_approved_xof']), bold: true),
                    if (d['decision_reason'] != null) KV('Décision', '${d['decision_reason']}'),
                    KV('Remboursement', d['paid'] == true ? 'Payé' : (d['status'] == 'approved' ? 'Approuvé, paiement en attente' : '—')),
                  ],
                ),
              ),
              Box(child: Text('${d['description']}')),
              if ((d['attachments'] as List).isNotEmpty) ...[
                const H('Pièces'),
                for (final a in d['attachments'] as List)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: const Icon(Icons.attach_file),
                    title: Text('${a['name']}'),
                    onTap: () async {
                      final f = await act(context, () => context.session.api.download('/sender/files/claim/$id/${a['index']}'));
                      if (f != null) await openDownload(f);
                    },
                  ),
              ],
              const H('Historique'),
              for (final e in d['events'] as List)
                ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  leading: Icon(Icons.circle, size: 10, color: C.primary),
                  title: Text(ev[e['type']] ?? '${e['type']}'),
                  subtitle: Text([Fmt.dt(e['at']), if (e['body'] != null && '${e['body']}'.isNotEmpty) '${e['body']}'].join('\n')),
                ),
            ],
          );
        },
      ),
    );
  }
}

// ---------- C26–C27 Adresses ----------

class AddressesScreen extends StatelessWidget {
  const AddressesScreen({super.key, this.pick = false});
  final bool pick;

  @override
  Widget build(BuildContext context) {
    final key = GlobalKey<LoaderState>();
    return Scaffold(
      appBar: senderBar(context, pick ? 'Choisir une adresse' : 'Adresses enregistrées', fallback: '/moncompte'),
      body: Loader(
        key: key,
        load: () async => ((await context.session.api.get('/sender/addresses')) as Map)['data'],
        builder: (c, d, reload) => PageBody(
          bottom: Btn(
            'Ajouter une adresse',
            icon: Icons.add,
            onPressed: () async {
              final r = await context.push<Map>('/adresses/nouvelle');
              if (r != null && pick && context.mounted) return context.pop(r);
              await reload();
            },
          ),
          children: [
            if ((d as List).isEmpty) const Empty(title: 'Aucune adresse', text: 'Enregistrez votre domicile ou votre bureau pour remplir vos demandes plus vite.', icon: Icons.place_outlined),
            for (final a in d)
              Box(
                onTap: pick ? () => context.pop(a as Map) : null,
                child: Row(
                  children: [
                    Icon(Icons.place_outlined, color: C.primary),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            children: [
                              Flexible(
                                child: Text('${a['label']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                              ),
                              if (a['is_default'] == true)
                                const Padding(
                                  padding: EdgeInsets.only(left: 6),
                                  child: Pill('Par défaut', tone: Tone.primary),
                                ),
                            ],
                          ),
                          Text('${a['address']}, ${a['commune']}${a['landmark'] != null ? ' · ${a['landmark']}' : ''}', style: const TextStyle(color: C.muted)),
                        ],
                      ),
                    ),
                    if (!pick)
                      PopupMenuButton<String>(
                        tooltip: 'Actions pour ${a['label']}',
                        onSelected: (v) async {
                          if (v == 'edit') {
                            await context.push('/adresses/${a['id']}', extra: a);
                          } else if (v == 'default') {
                            await act(context, () => context.session.api.put('/sender/addresses/${a['id']}', {...a as Map, 'is_default': true}), success: 'Adresse par défaut modifiée.');
                          } else if (v == 'delete' &&
                              await ask(context, 'Supprimer cette adresse ?', 'Les livraisons passées gardent leur adresse.', ok: 'Supprimer', danger: true) &&
                              context.mounted) {
                            await act(context, () => context.session.api.delete('/sender/addresses/${a['id']}'), success: 'Adresse supprimée.');
                          }
                          await reload();
                        },
                        itemBuilder: (_) => [
                          const PopupMenuItem(value: 'edit', child: Text('Modifier')),
                          if (a['is_default'] != true) const PopupMenuItem(value: 'default', child: Text('Définir par défaut')),
                          const PopupMenuItem(value: 'delete', child: Text('Supprimer')),
                        ],
                      ),
                  ],
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class AddressEditScreen extends StatefulWidget {
  const AddressEditScreen({super.key, this.initial});
  final Map? initial;
  @override
  State<AddressEditScreen> createState() => _AddressEditScreenState();
}

class _AddressEditScreenState extends State<AddressEditScreen> {
  late final c = {
    for (final k in ['label', 'commune', 'address', 'landmark', 'contact_name', 'phone', 'notes'])
      k: TextEditingController(text: widget.initial?[k] == null ? (k == 'phone' ? '+225' : '') : '${widget.initial![k]}'),
  };
  late bool def = widget.initial?['is_default'] == true;
  late double? lat = asCoord(widget.initial?['lat']), lng = asCoord(widget.initial?['lng']);
  bool busy = false;
  Map<String, String> fields = {};
  String? err;

  Future<void> pickOnMap() async {
    final hasPos = lat != null && lng != null;
    final p = await pickPlace(
      context,
      context.session.api,
      title: 'Emplacement de l’adresse',
      notes: false,
      confirm: 'Utiliser cette adresse',
      initial: hasPos ? Place(title: c['address']!.text, commune: c['commune']!.text, lat: lat!, lng: lng!) : null,
    );
    if (p == null) return;
    setState(() {
      c['address']!.text = p.label;
      c['commune']!.text = p.commune ?? c['commune']!.text;
      lat = p.hasPoint ? p.lat : null;
      lng = p.hasPoint ? p.lng : null;
    });
  }

  Future<void> save() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    String? v(String k) => c[k]!.text.trim().isEmpty || (k == 'phone' && c[k]!.text.trim() == '+225') ? null : c[k]!.text.trim();
    final body = {for (final k in c.keys) k: v(k), 'lat': lat, 'lng': lng, 'is_default': def};
    try {
      final id = widget.initial?['id'];
      final r = await (id == null ? context.session.api.post('/sender/addresses', body) : context.session.api.put('/sender/addresses/$id', body)) as Map;
      if (mounted) {
        toast(context, 'Adresse enregistrée.');
        context.pop(r['data']);
      }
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
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, widget.initial == null ? 'Nouvelle adresse' : 'Modifier l’adresse', fallback: '/adresses'),
    body: PageBody(
      bottom: Row(
        children: [
          Expanded(
            child: Btn('Annuler', kind: K.o, onPressed: () => back(context, '/adresses')),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Btn('Enregistrer', loading: busy, onPressed: save),
          ),
        ],
      ),
      children: [
        if (err != null) Alert(err!, tone: Tone.error),
        Field('Nom de l’adresse', controller: c['label'], required: true, hint: 'Domicile, Travail…', error: fields['label']),
        Box(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
          child: AddressRow(
            color: C.primary,
            caption: lat != null ? 'Adresse · position enregistrée' : 'Adresse',
            text: c['address']!.text.isEmpty ? 'Choisir sur la carte' : c['address']!.text,
            sub: c['commune']!.text,
            error: fields['address'] ?? fields['commune'] ?? fields['lat'],
            onTap: pickOnMap,
          ),
        ),
        Field('Repère (facultatif)', controller: c['landmark'], hint: 'Ex. face à la pharmacie', error: fields['landmark']),
        Field('Contact sur place (facultatif)', controller: c['contact_name'], error: fields['contact_name']),
        Field(
          'Téléphone (facultatif)',
          controller: c['phone'],
          keyboard: TextInputType.phone,
          error: fields['phone'],
          suffix: ContactButton(
            onPicked: (n, p) => setState(() {
              c['phone']!.text = '+225$p';
              if (n != null && c['contact_name']!.text.trim().isEmpty) c['contact_name']!.text = n;
            }),
          ),
        ),
        Field('Instructions (facultatif)', controller: c['notes'], error: fields['notes']),
        SwitchListTile(contentPadding: EdgeInsets.zero, value: def, onChanged: (v) => setState(() => def = v), title: const Text('Adresse par défaut')),
      ],
    ),
  );
}

// ---------- C28–C29 Destinataires ----------

class RecipientsScreen extends StatefulWidget {
  const RecipientsScreen({super.key, this.pick = false});
  final bool pick;
  @override
  State<RecipientsScreen> createState() => _RecipientsScreenState();
}

class _RecipientsScreenState extends State<RecipientsScreen> {
  final q = TextEditingController();
  final key = GlobalKey<LoaderState>();
  Timer? _d;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, widget.pick ? 'Choisir un destinataire' : 'Destinataires', fallback: '/moncompte'),
    body: Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
          child: TextField(
            controller: q,
            decoration: const InputDecoration(labelText: 'Rechercher un destinataire', prefixIcon: Icon(Icons.search)),
            onChanged: (_) {
              _d?.cancel();
              _d = Timer(const Duration(milliseconds: 350), () => key.currentState?.reload());
            },
          ),
        ),
        Expanded(
          child: Loader(
            key: key,
            load: () async => ((await context.session.api.get('/sender/recipients', {if (q.text.trim().isNotEmpty) 'q': q.text.trim()})) as Map)['data'],
            builder: (c, d, reload) => PageBody(
              bottom: Btn(
                'Ajouter un destinataire',
                icon: Icons.person_add_alt,
                onPressed: () async {
                  final r = await context.push<Map>('/destinataires/nouveau');
                  if (r != null && widget.pick && context.mounted) return context.pop(r);
                  await reload();
                },
              ),
              children: [
                if ((d as List).isEmpty) const Empty(title: 'Aucun destinataire', text: 'Enregistrez les personnes à qui vous envoyez souvent des colis.', icon: Icons.people_outline),
                for (final x in d)
                  Box(
                    onTap: widget.pick ? () => context.pop(x as Map) : null,
                    child: Row(
                      children: [
                        CircleAvatar(
                          backgroundColor: C.primarySoft,
                          child: Text(
                            '${x['first_name']}'.characters.first.toUpperCase(),
                            style: TextStyle(color: C.plum, fontWeight: FontWeight.w700),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${x['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                              Text([x['phone_masked'], if (x['commune'] != null) x['commune'], if (x['address'] != null) x['address']].join(' · '), style: const TextStyle(color: C.muted)),
                            ],
                          ),
                        ),
                        if (!widget.pick)
                          PopupMenuButton<String>(
                            tooltip: 'Actions pour ${x['name']}',
                            onSelected: (v) async {
                              if (v == 'edit') {
                                await context.push('/destinataires/${x['id']}', extra: x);
                              } else if (await ask(context, 'Supprimer ${x['name']} ?', 'Les livraisons passées ne sont pas modifiées.', ok: 'Supprimer', danger: true) && context.mounted) {
                                await act(context, () => context.session.api.delete('/sender/recipients/${x['id']}'), success: 'Destinataire supprimé.');
                              }
                              await reload();
                            },
                            itemBuilder: (_) => const [PopupMenuItem(value: 'edit', child: Text('Modifier')), PopupMenuItem(value: 'delete', child: Text('Supprimer'))],
                          ),
                      ],
                    ),
                  ),
              ],
            ),
          ),
        ),
      ],
    ),
  );
}

class RecipientEditScreen extends StatefulWidget {
  const RecipientEditScreen({super.key, this.initial});
  final Map? initial;
  @override
  State<RecipientEditScreen> createState() => _RecipientEditScreenState();
}

class _RecipientEditScreenState extends State<RecipientEditScreen> {
  late final c = {
    for (final k in ['first_name', 'last_name', 'phone', 'commune', 'address', 'landmark', 'notes'])
      k: TextEditingController(text: widget.initial?[k] == null ? (k == 'phone' ? '+225' : '') : '${widget.initial![k]}'),
  };
  late double? lat = asCoord(widget.initial?['lat']), lng = asCoord(widget.initial?['lng']);
  bool busy = false;

  Future<void> pickOnMap() async {
    final p = await pickPlace(
      context,
      context.session.api,
      title: 'Adresse du destinataire',
      notes: false,
      search: c['address']!.text.isEmpty,
      confirm: 'Utiliser cette adresse',
      initial: lat != null && lng != null ? Place(title: c['address']!.text, commune: c['commune']!.text, lat: lat!, lng: lng!) : null,
    );
    if (p == null) return;
    setState(() {
      c['address']!.text = p.label;
      c['commune']!.text = p.commune ?? c['commune']!.text;
      lat = p.hasPoint ? p.lat : null;
      lng = p.hasPoint ? p.lng : null;
    });
  }

  Map<String, String> fields = {};
  String? err;

  Future<void> save() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    final body = <String, dynamic>{for (final k in c.keys) k: c[k]!.text.trim().isEmpty ? null : c[k]!.text.trim(), 'lat': lat, 'lng': lng};
    body['phone'] = c['phone']!.text.replaceAll(' ', '');
    try {
      final id = widget.initial?['id'];
      final r = await (id == null ? context.session.api.post('/sender/recipients', body) : context.session.api.put('/sender/recipients/$id', body)) as Map;
      if (mounted) {
        toast(context, 'Destinataire enregistré.');
        context.pop(r['data']);
      }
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
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, widget.initial == null ? 'Nouveau destinataire' : 'Modifier le destinataire', fallback: '/destinataires'),
    body: PageBody(
      bottom: Row(
        children: [
          Expanded(
            child: Btn('Annuler', kind: K.o, onPressed: () => back(context, '/destinataires')),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Btn('Enregistrer', loading: busy, onPressed: save),
          ),
        ],
      ),
      children: [
        if (err != null) Alert(err!, tone: Tone.error),
        Field('Prénom', controller: c['first_name'], required: true, error: fields['first_name']),
        Field('Nom (facultatif)', controller: c['last_name'], error: fields['last_name']),
        Field(
          'Téléphone',
          controller: c['phone'],
          required: true,
          keyboard: TextInputType.phone,
          error: fields['phone'],
          suffix: ContactButton(
            onPicked: (n, p) => setState(() {
              c['phone']!.text = '+225$p';
              if (n != null && c['first_name']!.text.trim().isEmpty) {
                final parts = n.split(RegExp(r'\s+'));
                c['first_name']!.text = parts.first;
                if (parts.length > 1 && c['last_name']!.text.trim().isEmpty) c['last_name']!.text = parts.sublist(1).join(' ');
              }
            }),
          ),
        ),
        Box(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
          child: AddressRow(
            color: C.primary,
            caption: 'Adresse de livraison (facultatif)',
            text: c['address']!.text.isEmpty ? 'Choisir sur la carte' : c['address']!.text,
            sub: c['commune']!.text,
            error: fields['address'] ?? fields['commune'] ?? fields['lat'],
            onTap: pickOnMap,
            trailing: c['address']!.text.isEmpty
                ? null
                : IconButton(tooltip: 'Retirer l’adresse', icon: const Icon(Icons.close), onPressed: () => setState(() => [c['address']!.clear(), c['commune']!.clear(), lat = null, lng = null])),
          ),
        ),
        Field('Repère (facultatif)', controller: c['landmark'], error: fields['landmark']),
        Field('Instructions de remise (facultatif)', controller: c['notes'], error: fields['notes']),
      ],
    ),
  );
}

// ---------- C40 Notifications ----------

class SenderNotificationsScreen extends StatefulWidget {
  const SenderNotificationsScreen({super.key});
  @override
  State<SenderNotificationsScreen> createState() => _SenderNotificationsScreenState();
}

class _SenderNotificationsScreenState extends State<SenderNotificationsScreen> {
  String filter = '';
  final key = GlobalKey<LoaderState>();

  IconData _icon(String? t) => switch (t) {
    'message' => Icons.chat_bubble_outline,
    'incident' => Icons.report_problem_outlined,
    'claim' => Icons.gavel_outlined,
    'ticket' => Icons.support_agent,
    _ => Icons.local_shipping_outlined,
  };

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(
      context,
      'Notifications',
      fallback: isPersonal(context) ? null : '/expedier',
      actions: [
        TextButton(
          onPressed: () async {
            await act(context, () => context.session.api.post('/sender/notifications/read', {}), success: 'Tout est marqué comme lu.');
            key.currentState?.reload();
          },
          child: const Text('Tout marquer comme lu'),
        ),
      ],
    ),
    bottomNavigationBar: const SenderNav(2),
    body: Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
          child: Chips<String>(
            items: const {'': 'Toutes', 'deliveries': 'Livraisons', 'payments': 'Paiements', 'promotions': 'Promotions'},
            value: filter,
            onChanged: (v) {
              setState(() => filter = v);
              key.currentState?.reload();
            },
          ),
        ),
        Expanded(
          child: Loader(
            key: key,
            refreshPath: '/alertes',
            load: () async => await context.session.api.get('/sender/notifications', {if (filter.isNotEmpty) 'filter': filter}),
            builder: (c, d, reload) {
              final rows = d['data'] as List;
              return PageBody(
                children: [
                  if (rows.isEmpty) const Empty(title: 'Aucune notification', text: 'Les étapes de vos livraisons et les réponses de l’assistance apparaîtront ici.', icon: Icons.notifications_none),
                  for (final n in rows)
                    Box(
                      onTap: () async {
                        if (n['read_at'] == null) await context.session.api.post('/sender/notifications/read', {'id': n['id']}).catchError((_) => null);
                        if (!context.mounted) return;
                        if (n['link'] != null) {
                          await context.push('${n['link']}');
                        }
                        await reload();
                      },
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Icon(_icon(n['type']), color: C.primary),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text('${n['title']}', style: TextStyle(fontWeight: n['read_at'] == null ? FontWeight.w700 : FontWeight.w400)),
                                if (n['body'] != null)
                                  Text(
                                    '${n['body']}',
                                    maxLines: 2,
                                    overflow: TextOverflow.ellipsis,
                                    style: const TextStyle(color: C.muted),
                                  ),
                                Text(Fmt.dt(n['created_at']), style: const TextStyle(color: C.muted, fontSize: 12)),
                              ],
                            ),
                          ),
                          if (n['read_at'] == null)
                            Semantics(
                              label: 'Non lue',
                              child: CircleAvatar(radius: 5, backgroundColor: C.primary),
                            ),
                          PopupMenuButton<String>(
                            tooltip: 'Actions',
                            onSelected: (_) async {
                              await act(context, () => context.session.api.delete('/sender/notifications/${n['id']}'));
                              await reload();
                            },
                            itemBuilder: (_) => const [PopupMenuItem(value: 'del', child: Text('Supprimer'))],
                          ),
                        ],
                      ),
                    ),
                ],
              );
            },
          ),
        ),
      ],
    ),
  );
}

// ---------- C41 Compte ----------

class SenderAccountScreen extends StatelessWidget {
  const SenderAccountScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    Widget row(IconData i, String t, String path, [String? sub]) => ListTile(
      leading: Icon(i, color: C.primary),
      title: Text(t),
      subtitle: sub == null ? null : Text(sub),
      trailing: const Icon(Icons.chevron_right),
      onTap: () => context.push(path),
    );
    return Scaffold(
      appBar: senderBar(context, 'Mon compte'),
      bottomNavigationBar: const SenderNav(3),
      body: Loader(
        refreshPath: '/moncompte',
        load: () async => ((await s.api.get('/sender/profile')) as Map)['data'],
        builder: (c, d, reload) => PageBody(
          children: [
            Row(
              children: [
                CircleAvatar(
                  radius: 28,
                  backgroundColor: C.primarySoft,
                  child: Text(
                    '${d['first_name'] ?? d['name'] ?? '?'}'.characters.first.toUpperCase(),
                    style: TextStyle(color: C.plum, fontSize: 22, fontWeight: FontWeight.w700),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${d['name']}', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700)),
                      Text('${d['phone_masked'] ?? ''} · ${d['email']}', style: const TextStyle(color: C.muted)),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: 12),
            Box(
              padding: EdgeInsets.zero,
              child: Column(
                children: [
                  row(Icons.badge_outlined, 'Informations personnelles', '/moncompte/profil'),
                  if (((d['cities'] as List?) ?? const []).isNotEmpty)
                    ListTile(
                      key: const Key('account-city'),
                      leading: Icon(Icons.location_city_outlined, color: C.primary),
                      title: const Text('Ville'),
                      subtitle: Text(d['city'] ?? 'À choisir', style: TextStyle(color: d['city'] == null ? C.error : C.muted)),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () async {
                        final c = await pickCity(context, d['cities'] as List, d['city'] as String?);
                        if (c == null || c == d['city'] || !context.mounted) return;
                        await act(context, () => s.setCity(c), success: 'Ville enregistrée.');
                        reload();
                      },
                    ),
                  row(Icons.place_outlined, 'Adresses enregistrées', '/adresses', '${d['counts']['addresses']} adresse(s)'),
                  row(Icons.people_outline, 'Destinataires', '/destinataires', '${d['counts']['recipients']} destinataire(s)'),
                  row(Icons.receipt_long_outlined, 'Reçus', '/moncompte/recus'),
                  row(Icons.gavel_outlined, 'Réclamations', '/reclamations'),
                ],
              ),
            ),
            Box(
              padding: EdgeInsets.zero,
              child: Column(
                children: [
                  row(Icons.account_balance_wallet_outlined, 'Moyens de paiement', '/moncompte/paiements'),
                  row(Icons.local_offer_outlined, 'Codes promotionnels', '/moncompte/promotions'),
                  row(Icons.card_giftcard_outlined, 'Parrainage', '/moncompte/parrainage'),
                ],
              ),
            ),
            Box(
              padding: EdgeInsets.zero,
              child: Column(children: [row(Icons.settings_outlined, 'Paramètres et sécurité', '/moncompte/parametres'), row(Icons.help_outline, 'Aide et assistance', '/aide')]),
            ),
            if (isPersonal(context))
              Btn(
                'Se déconnecter',
                kind: K.o,
                icon: Icons.logout,
                onPressed: () async {
                  if (await ask(context, 'Se déconnecter ?', 'Vous devrez saisir à nouveau votre e-mail et votre mot de passe.', ok: 'Se déconnecter')) await s.logout();
                },
              ),
          ],
        ),
      ),
    );
  }
}

// ---------- C42 Informations personnelles ----------

class ProfileEditScreen extends StatefulWidget {
  const ProfileEditScreen({super.key});
  @override
  State<ProfileEditScreen> createState() => _ProfileEditScreenState();
}

class _ProfileEditScreenState extends State<ProfileEditScreen> {
  final first = TextEditingController(), last = TextEditingController(), phone = TextEditingController(), pwd = TextEditingController();
  String? email, origPhone, err;
  bool loaded = false, busy = false;
  Map<String, String> fields = {};

  @override
  void initState() {
    super.initState();
    context.session.api.get('/sender/profile').then((r) {
      final d = (r as Map)['data'] as Map;
      setState(() {
        first.text = '${d['first_name'] ?? ''}';
        last.text = '${d['last_name'] ?? ''}';
        phone.text = '${d['phone'] ?? '+225'}';
        origPhone = d['phone'];
        email = d['email'];
        loaded = true;
      });
    }, onError: (e) => setState(() => err = '$e'));
  }

  Future<void> save() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    try {
      await context.session.api.put('/sender/profile', {
        'first_name': first.text.trim(),
        'last_name': last.text.trim(),
        'phone': phone.text.replaceAll(' ', ''),
        if (pwd.text.isNotEmpty) 'current_password': pwd.text,
      });
      if (mounted) {
        toast(context, 'Informations enregistrées.');
        back(context, '/moncompte');
      }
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
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, 'Informations personnelles', fallback: '/moncompte'),
    body: !loaded
        ? (err != null
              ? Padding(
                  padding: const EdgeInsets.all(16),
                  child: Alert(err!, tone: Tone.error),
                )
              : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
        : PageBody(
            bottom: Row(
              children: [
                Expanded(
                  child: Btn('Annuler', kind: K.o, onPressed: () => back(context, '/moncompte')),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: Btn('Enregistrer', loading: busy, onPressed: save),
                ),
              ],
            ),
            children: [
              if (err != null) Alert(err!, tone: Tone.error),
              Field('Prénom', controller: first, required: true, error: fields['first_name']),
              Field('Nom', controller: last, required: true, error: fields['last_name']),
              Field('E-mail', initial: email, enabled: false, help: 'Pour changer d’adresse e-mail, contactez l’assistance.'),
              Field('Téléphone', controller: phone, required: true, keyboard: TextInputType.phone, error: fields['phone'], onChanged: (_) => setState(() {})),
              if (phone.text.replaceAll(' ', '') != origPhone)
                Field(
                  'Mot de passe actuel',
                  controller: pwd,
                  password: true,
                  required: true,
                  help: 'Confirmation exigée pour changer de numéro (la vérification par SMS n’est pas encore disponible).',
                  error: fields['current_password'],
                ),
            ],
          ),
  );
}

// ---------- C45 Paramètres ----------

class SenderSettingsScreen extends StatelessWidget {
  const SenderSettingsScreen({super.key});

  Future<void> _password(BuildContext context) async {
    final cur = TextEditingController(), p1 = TextEditingController(), p2 = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (x) => AlertDialog(
        title: const Text('Changer le mot de passe'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Field('Mot de passe actuel', controller: cur, password: true),
              Field('Nouveau mot de passe', controller: p1, password: true, help: '10 caractères minimum, lettres et chiffres.'),
              Field('Confirmation', controller: p2, password: true),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Annuler')),
          FilledButton(onPressed: () => Navigator.pop(x, true), child: const Text('Changer')),
        ],
      ),
    );
    if (ok == true && context.mounted) {
      await act(
        context,
        () => context.session.api.post('/sender/password', {'current_password': cur.text, 'password': p1.text, 'password_confirmation': p2.text}),
        success: 'Mot de passe changé. Vos autres appareils sont déconnectés.',
        onError: (e) => e.fields.isNotEmpty ? toast(context, e.fields.values.first, error: true) : null,
      );
    }
  }

  Future<void> _delete(BuildContext context) async {
    final pwd = TextEditingController(), reason = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (x) => AlertDialog(
        title: const Text('Supprimer mon compte ?'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Text('Votre demande est transmise à l’assistance. Les données personnelles sont supprimées ; l’historique des livraisons et paiements est conservé le temps exigé par la loi.'),
              const SizedBox(height: 10),
              Field('Mot de passe', controller: pwd, password: true),
              Field('Motif (facultatif)', controller: reason),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Retour')),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: C.error, backgroundBuilder: plainBackground),
            onPressed: () => Navigator.pop(x, true),
            child: const Text('Demander la suppression'),
          ),
        ],
      ),
    );
    if (ok == true && context.mounted) {
      final r = await act(
        context,
        () => context.session.api.post('/sender/account/delete', {'current_password': pwd.text, 'reason': reason.text.trim().isEmpty ? null : reason.text.trim()}),
        onError: (e) => e.fields.isNotEmpty ? toast(context, e.fields.values.first, error: true) : null,
      );
      if (r is Map && context.mounted) toast(context, 'Demande enregistrée (ticket ${(r['data'] as Map)['ticket']}). L’assistance vous répond par e-mail.');
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, 'Paramètres', fallback: '/moncompte'),
    body: Loader(
      load: () async => ((await context.session.api.get('/sender/profile')) as Map)['data'],
      builder: (c, d, reload) => PageBody(
        children: [
          const H('Langue'),
          const ListTile(contentPadding: EdgeInsets.zero, leading: Icon(Icons.language), title: Text('Français (Côte d’Ivoire)'), subtitle: Text('Seule langue disponible pour le moment.')),
          const H('Notifications'),
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            value: d['preferences']['email_updates'] == true,

            title: const Text('Recevoir aussi les confirmations par e-mail'),
            subtitle: const Text('Les notifications dans l’application restent actives. Les notifications push ne sont pas encore disponibles.'),
            onChanged: (v) async {
              await act(context, () => context.session.api.put('/sender/preferences', {'email_updates': v}), success: 'Préférence enregistrée.');
              await reload();
            },
          ),
          const H('Position'),
          const ListTile(
            contentPadding: EdgeInsets.zero,
            leading: Icon(Icons.my_location),
            title: Text('Localisation'),
            subtitle: Text('Demandée seulement quand vous touchez « Utiliser ma position ». Vous pouvez la retirer dans les réglages du téléphone ou du navigateur.'),
          ),
          const H('Sécurité'),
          ListTile(
            contentPadding: EdgeInsets.zero,
            leading: const Icon(Icons.lock_outline),
            title: const Text('Changer le mot de passe'),
            trailing: const Icon(Icons.chevron_right),
            onTap: () => _password(context),
          ),
          const H('Confidentialité'),
          ListTile(
            contentPadding: EdgeInsets.zero,
            leading: const Icon(Icons.privacy_tip_outlined),
            title: const Text('Confidentialité et conditions'),
            trailing: const Icon(Icons.chevron_right),
            onTap: () => context.push('/aide?section=legal'),
          ),
          const SizedBox(height: 16),
          Btn('Supprimer mon compte', kind: K.r, icon: Icons.delete_outline, onPressed: () => _delete(context)),
        ],
      ),
    ),
  );
}

// ---------- C30, C31, C32, C33, C43 ----------

class ReceiptsScreen extends StatelessWidget {
  const ReceiptsScreen({super.key});
  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, 'Reçus', fallback: '/moncompte'),
    body: Loader(
      load: () async => ((await context.session.api.get('/sender/requests', {'tab': 'done'})) as Map)['data'],
      builder: (c, d, reload) => PageBody(
        children: [
          const Text('Un reçu est disponible pour chaque course réglée. Ouvrez la livraison pour le télécharger.', style: TextStyle(color: C.muted)),
          if ((d as List).isEmpty) const Empty(title: 'Aucun reçu', text: 'Vos reçus apparaîtront après vos premières livraisons réglées.', icon: Icons.receipt_long_outlined),
          for (final r in d)
            Box(
              child: Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('${r['shipment_reference'] ?? r['reference']} · ${r['route']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                        Text('${Fmt.date(r['created_at'])} · ${Fmt.xof(r['price_xof'])}', style: const TextStyle(color: C.muted)),
                      ],
                    ),
                  ),
                  IconButton(
                    tooltip: 'Télécharger le reçu',
                    icon: const Icon(Icons.download),
                    onPressed: () async {
                      final f = await act(context, () => context.session.api.download('/sender/requests/${r['id']}/receipt'));
                      if (f != null) await openDownload(f);
                    },
                  ),
                ],
              ),
            ),
        ],
      ),
    ),
  );
}

class InfoScreen extends StatelessWidget {
  const InfoScreen({super.key, required this.kind});
  final String kind;

  @override
  Widget build(BuildContext context) {
    final (title, icon, text, tone) = switch (kind) {
      'paiements' => (
        'Moyens de paiement',
        Icons.account_balance_wallet_outlined,
        'Le paiement en ligne (mobile money, carte) n’est pas encore activé. Vous réglez le livreur en espèces, à la collecte ou à la livraison, selon le mode choisi dans la demande. Aucun numéro de carte ou de compte n’est enregistré.',
        Tone.info,
      ),
      'promotions' => (
        'Codes promotionnels',
        Icons.local_offer_outlined,
        'Aucune promotion n’est proposée pour le moment. Sur la place de marché, c’est vous qui proposez votre prix au livreur.',
        Tone.neutral,
      ),
      'parrainage' => (
        'Parrainage',
        Icons.card_giftcard_outlined,
        'Le programme de parrainage n’est pas encore ouvert. Aucune récompense n’est promise tant que ses conditions ne sont pas publiées.',
        Tone.neutral,
      ),
      _ => ('Page introuvable', Icons.help_outline, 'Cette page n’existe pas.', Tone.neutral),
    };
    return Scaffold(
      appBar: senderBar(context, title, fallback: '/moncompte'),
      body: PageBody(
        children: [
          const SizedBox(height: 12),
          Center(
            child: CircleAvatar(
              radius: 40,
              backgroundColor: C.primarySoft,
              child: Icon(icon, size: 38, color: C.primary),
            ),
          ),
          const SizedBox(height: 16),
          Alert(text, tone: tone),
          const SizedBox(height: 8),
          Btn('Retour', kind: K.t, onPressed: () => back(context, '/moncompte')),
        ],
      ),
    );
  }
}

// ---------- C46 Aide et FAQ, C47 Discussion avec l'assistance ----------

const _faq = [
  ('Suivi', 'Comment suivre mon colis ?', 'Ouvrez « Livraisons » puis la livraison : étape en cours, livreur, position transmise par son téléphone, et code de collecte à lui remettre.'),
  (
    'Prix',
    'Comment est fixé le prix ?',
    'Vous proposez un prix. Les livreurs proches l’acceptent ou proposent un autre montant, que vous êtes libre d’accepter. Le prix convenu ne change plus ensuite.',
  ),
  ('Paiement', 'Comment payer ?', 'En espèces au livreur, à la collecte ou à la livraison selon votre choix. Le paiement en ligne n’est pas encore disponible.'),
  ('Colis', 'Que puis-je envoyer ?', 'Documents, vêtements, petits objets… Sont interdits : armes, produits dangereux ou inflammables, drogues, animaux vivants, contrefaçons et tout objet illégal.'),
  ('Colis', 'À quoi sert le code de remise ?', 'Activé dans la demande, il est affiché chez vous seulement. Transmettez-le au destinataire : le livreur doit le saisir pour terminer la livraison.'),
  ('Incidents', 'Le destinataire était absent', 'Vous êtes prévenu. Depuis la livraison, choisissez une nouvelle tentative à un autre créneau ou le retour du colis à l’adresse de collecte.'),
  ('Incidents', 'Mon colis est abîmé ou incomplet', 'Ouvrez la livraison puis « Signaler un problème » : décrivez, joignez des photos et le montant demandé. Conservez l’emballage.'),
];

class HelpScreen extends StatefulWidget {
  const HelpScreen({super.key, this.section});
  final String? section;
  @override
  State<HelpScreen> createState() => _HelpScreenState();
}

class _HelpScreenState extends State<HelpScreen> {
  String cat = '';
  final q = TextEditingController();

  @override
  Widget build(BuildContext context) {
    final items = _faq.where((f) => (cat.isEmpty || f.$1 == cat) && (q.text.isEmpty || '${f.$2} ${f.$3}'.toLowerCase().contains(q.text.toLowerCase()))).toList();
    return Scaffold(
      appBar: senderBar(context, 'Aide', fallback: '/moncompte'),
      body: Loader(
        refreshPath: '/aide',
        load: () async => ((await context.session.api.get('/sender/tickets')) as Map)['data'],
        builder: (c, tickets, reload) => PageBody(
          bottom: AppConfig.on('support', context) ? Btn('Discuter avec l’assistance', icon: Icons.support_agent, onPressed: () => context.push('/aide/nouvelle')) : null,
          children: [
            if (widget.section == 'legal')
              const Alert(
                'Vos données (nom, téléphone, adresses) servent uniquement à réaliser vos livraisons. Le livreur voit les contacts seulement pendant la course. Vos pièces jointes sont privées. Vous pouvez demander la suppression de votre compte dans Paramètres.',
                tone: Tone.info,
              ),
            TextField(
              controller: q,
              onChanged: (_) => setState(() {}),
              decoration: const InputDecoration(labelText: 'Rechercher dans l’aide', prefixIcon: Icon(Icons.search)),
            ),
            Chips<String>(
              items: const {'': 'Tout', 'Suivi': 'Suivi', 'Prix': 'Prix', 'Paiement': 'Paiement', 'Colis': 'Colis', 'Incidents': 'Incidents'},
              value: cat,
              onChanged: (v) => setState(() => cat = v),
            ),
            // contacts du service client réglés depuis le tableau de bord
            SupportContacts(
              builder: (c, actions) => Box(
                key: const Key('support-contacts'),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text('Contacter le service client', style: TextStyle(fontWeight: FontWeight.w800)),
                    const SizedBox(height: 8),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [for (final a in actions) OutlinedButton.icon(onPressed: () => SupportContacts.open(a.$3), icon: Icon(a.$2, size: 18), label: Text(a.$1))],
                    ),
                  ],
                ),
              ),
            ),
            if (items.isEmpty) const Empty(title: 'Aucune réponse', text: 'Posez votre question à l’assistance.', icon: Icons.help_outline),
            for (final f in items)
              Box(
                padding: EdgeInsets.zero,
                child: ExpansionTile(title: Text(f.$2), childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 12), children: [Text(f.$3)]),
              ),
            if ((tickets as List).isNotEmpty) ...[
              const H('Mes discussions'),
              for (final t in tickets)
                Box(
                  onTap: () => context.push('/aide/discussions/${t['id']}'),
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text('${t['subject']}', style: TextStyle(fontWeight: t['unread'] == true ? FontWeight.w800 : FontWeight.w600)),
                            Text('${t['reference']} · ${Fmt.dt(t['last_reply_at'])}', style: const TextStyle(color: C.muted, fontSize: 13)),
                          ],
                        ),
                      ),
                      Pill(
                        t['status'] == 'resolved' ? 'Terminée' : (t['status'] == 'pending' ? 'Réponse reçue' : 'En attente'),
                        tone: t['status'] == 'resolved' ? Tone.neutral : (t['status'] == 'pending' ? Tone.success : Tone.warn),
                      ),
                    ],
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

class SenderNewTicketScreen extends StatefulWidget {
  const SenderNewTicketScreen({super.key, this.request, this.subject});
  final String? request, subject;
  @override
  State<SenderNewTicketScreen> createState() => _SenderNewTicketScreenState();
}

class _SenderNewTicketScreenState extends State<SenderNewTicketScreen> {
  late final subject = TextEditingController(text: widget.subject ?? '');
  final body = TextEditingController();
  final files = <Picked>[];
  bool busy = false;
  String? err;
  Map<String, String> fields = {};
  late final key = Api.idemKey();

  Future<void> submit() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    try {
      final r = await context.session.api.multipartWithKey(
        '/sender/tickets',
        {'subject': subject.text.trim(), 'body': body.text.trim(), if ((widget.request ?? '').isNotEmpty) 'request': widget.request!},
        [for (var i = 0; i < files.length; i++) UploadFile('files[$i]', files[i].name, files[i].bytes)],
        key,
      ) as Map;
      if (mounted) context.pushReplacement('/aide/discussions/${(r['data'] as Map)['id']}');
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
  Widget build(BuildContext context) => Scaffold(
    appBar: senderBar(context, 'Contacter l’assistance', fallback: '/aide'),
    body: PageBody(
      bottom: Btn('Envoyer', loading: busy, onPressed: submit),
      children: [
        if (err != null) Alert(err!, tone: Tone.error),
        const Alert('L’équipe DoniGo répond dans cette discussion ; vous êtes prévenu dans vos notifications.', tone: Tone.info),
        Field('Sujet', controller: subject, required: true, error: fields['subject']),
        Field('Votre message', controller: body, required: true, lines: 5, error: fields['body']),
        for (final f in files) ListTile(contentPadding: EdgeInsets.zero, leading: const Icon(Icons.attach_file), title: Text(f.name)),
        if (files.length < 3)
          Btn(
            'Joindre un fichier',
            kind: K.o,
            icon: Icons.attach_file,
            onPressed: () async {
              final p = await pickFile(['jpg', 'jpeg', 'png', 'pdf']);
              if (p != null) setState(() => files.add(p));
            },
          ),
      ],
    ),
  );
}

class SenderTicketScreen extends StatefulWidget {
  const SenderTicketScreen({super.key, required this.id});
  final String id;
  @override
  State<SenderTicketScreen> createState() => _SenderTicketScreenState();
}

class _SenderTicketScreenState extends State<SenderTicketScreen> {
  Map? d;
  Object? error;
  final ctl = TextEditingController();
  bool busy = false;
  Timer? _poll;

  @override
  void initState() {
    super.initState();
    load();
    _poll = Timer.periodic(const Duration(seconds: 15), (_) => load());
  }

  @override
  void dispose() {
    _poll?.cancel();
    super.dispose();
  }

  Future<void> load() async {
    try {
      final r = await context.session.api.get('/sender/tickets/${widget.id}') as Map;
      if (mounted) setState(() => (d = r['data'] as Map, error = null));
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<void> reply() async {
    if (ctl.text.trim().isEmpty) return;
    setState(() => busy = true);
    final r = await act(context, () => context.session.api.post('/sender/tickets/${widget.id}/reply', {'body': ctl.text.trim()}));
    if (r is Map) {
      ctl.clear();
      setState(() => d = r['data'] as Map);
    }
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) {
    final closed = d?['status'] == 'resolved';
    return Scaffold(
      appBar: senderBar(
        context,
        d == null ? 'Assistance' : '${d!['subject']}',
        fallback: '/aide',
        actions: [
          if (d != null && !closed)
            TextButton(
              onPressed: () async {
                if (await ask(context, 'Terminer la discussion ?', 'Vous pourrez en ouvrir une nouvelle à tout moment.', ok: 'Terminer') && context.mounted) {
                  final r = await act(context, () => context.session.api.post('/sender/tickets/${widget.id}/close', {}), success: 'Discussion terminée.');
                  if (r is Map) setState(() => d = r['data'] as Map);
                }
              },
              child: const Text('Terminer'),
            ),
        ],
      ),
      body: d == null
          ? (error != null ? ErrorView(error!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
          : Column(
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
                  child: Alert(
                    closed
                        ? 'Discussion terminée.'
                        : (d!['status'] == 'pending'
                              ? 'Réponse de l’assistance reçue.'
                              : (d!['agents_replied'] == true ? 'Message envoyé : l’assistance vous répond ici.' : 'En attente d’un agent : vous serez prévenu de sa réponse.')),
                    tone: closed ? Tone.neutral : (d!['status'] == 'pending' ? Tone.success : Tone.warn),
                  ),
                ),
                Expanded(
                  child: ListView(
                    padding: const EdgeInsets.all(16),
                    children: [
                      Text('${d!['reference']}${d!['shipment'] != null ? ' · colis ${d!['shipment']}' : ''}', style: const TextStyle(color: C.muted)),
                      const SizedBox(height: 8),
                      for (final m in d!['messages'] as List)
                        Align(
                          alignment: m['side'] == 'requester' ? Alignment.centerRight : (m['side'] == 'system' ? Alignment.center : Alignment.centerLeft),
                          child: Container(
                            constraints: const BoxConstraints(maxWidth: 460),
                            margin: const EdgeInsets.only(bottom: 8),
                            padding: const EdgeInsets.all(10),
                            decoration: BoxDecoration(
                              color: m['side'] == 'requester' ? C.primarySoft : (m['side'] == 'system' ? C.bg : C.surface),
                              border: Border.all(color: C.border),
                              borderRadius: BorderRadius.circular(12),
                            ),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text('${m['body']}'),
                                for (final a in m['attachments'] as List)
                                  TextButton.icon(
                                    icon: const Icon(Icons.attach_file, size: 16),
                                    label: Text('${a['name']}'),
                                    onPressed: () async {
                                      final f = await act(context, () => context.session.api.download('/sender/files/ticket/${widget.id}/${a['index']}'));
                                      if (f != null) await openDownload(f);
                                    },
                                  ),
                                Text(
                                  '${m['side'] == 'requester' ? 'Vous' : (m['side'] == 'agent' ? 'Assistance' : 'Info')} · ${Fmt.dt(m['at'])}',
                                  style: const TextStyle(color: C.muted, fontSize: 11),
                                ),
                              ],
                            ),
                          ),
                        ),
                    ],
                  ),
                ),
                if (!closed)
                  SafeArea(
                    top: false,
                    child: Padding(
                      padding: const EdgeInsets.all(8),
                      child: Row(
                        children: [
                          Expanded(
                            child: TextField(
                              controller: ctl,
                              minLines: 1,
                              maxLines: 4,
                              decoration: const InputDecoration(labelText: 'Votre réponse'),
                            ),
                          ),
                          IconButton.filled(
                            tooltip: 'Envoyer',
                            style: IconButton.styleFrom(backgroundColor: C.primary).copyWith(backgroundBuilder: gradientBackground),
                            icon: const Icon(Icons.send),
                            onPressed: busy ? null : reply,
                          ),
                        ],
                      ),
                    ),
                  ),
              ],
            ),
    );
  }
}
