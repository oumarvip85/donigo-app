import 'dart:async';

import 'package:flutter/services.dart';
import 'package:latlong2/latlong.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:share_plus/share_plus.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/brand.dart';
import '../core/city.dart';
import '../core/contacts.dart';
import '../core/app_config.dart';
import '../core/files.dart';
import '../core/geo.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../core/vehicles.dart';
import 'home_map.dart';
import '../router.dart';
import 'sender.dart';
import 'tracking.dart';

const _reqStatus = {
  'searching': ('Recherche d’un livreur', Tone.warn),
  'matched': ('Livreur trouvé', Tone.success),
  'expired': ('Aucun livreur trouvé', Tone.neutral),
  'cancelled': ('Annulée', Tone.error),
};
const _shipStatus = shipStatusFr;
const _eventFr = {
  'fare_requested': 'Nouveau montant demandé par la compagnie',
  'fare_adjusted': 'Nouveau montant confirmé',
  'fare_refused': 'Nouveau montant refusé',
  'station_picked_up': 'Colis récupéré en gare',
};
const _veh = {'foot': 'À pied', 'bike': 'Vélo', 'moto': 'Moto', 'car': 'Voiture', 'van': 'Camionnette'};
const _pay = {'cash_pickup': 'Espèces à la collecte', 'cash_delivery': 'Espèces à la livraison', 'prepaid': 'Payé en ligne'};

String _dist(num? m) => m == null ? '—' : (m < 1000 ? '${m.round()} m' : '${(m / 1000).toStringAsFixed(1).replaceAll('.', ',')} km');

Future<void> _open(BuildContext context, String url) async {
  if (!await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication) && context.mounted) {
    toast(context, 'Impossible d’ouvrir le lien.', error: true);
  }
}

/// Accueil expéditeur (C06) : envoyer un colis, suivre une livraison, livraison en cours, dernières demandes.
class SenderHomeScreen extends StatefulWidget {
  const SenderHomeScreen({super.key});
  @override
  State<SenderHomeScreen> createState() => _SenderHomeScreenState();
}

class _SenderHomeScreenState extends State<SenderHomeScreen> {
  final track = TextEditingController();
  final trackFocus = FocusNode();
  bool searching = false;

  @override
  void dispose() {
    track.dispose();
    trackFocus.dispose();
    super.dispose();
  }

  /// « Suivre » : ouvre (ou ferme) le champ de saisie de la référence, curseur dedans.
  void _toggleSearch() {
    setState(() => searching = !searching);
    if (searching) {
      WidgetsBinding.instance.addPostFrameCallback((_) => trackFocus.requestFocus());
    } else {
      trackFocus.unfocus();
    }
  }

  void _track() {
    final v = track.text.trim();
    if (v.isNotEmpty) context.push('/livraisons?q=${Uri.encodeComponent(v)}');
  }

  /// Barre « Suivre un envoi » en pilule grise, flèche ronde à droite.
  Widget _searchCard() => Container(
    padding: const EdgeInsets.fromLTRB(18, 4, 8, 4),
    decoration: BoxDecoration(color: C.surface, borderRadius: BorderRadius.circular(30)),
    child: Row(
      children: [
        const Icon(Icons.search, size: 28, color: C.text),
        const SizedBox(width: 10),
        Expanded(
          child: TextField(
            controller: track,
            focusNode: trackFocus,
            textInputAction: TextInputAction.search,
            onSubmitted: (_) => _track(),
            style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w600),
            decoration: const InputDecoration(
              hintText: 'Suivre un colis (référence)',
              hintStyle: TextStyle(fontSize: 18, fontWeight: FontWeight.w600, color: C.text),
              border: InputBorder.none,
              enabledBorder: InputBorder.none,
              focusedBorder: InputBorder.none,
              filled: false,
            ),
          ),
        ),
        IconButton(
          tooltip: 'Suivre',
          onPressed: _track,
          icon: const CircleAvatar(
            radius: 15,
            backgroundColor: C.text,
            child: Icon(Icons.chevron_right, color: Colors.white, size: 22),
          ),
        ),
      ],
    ),
  );

  /// Destination récente : pastille grise, adresse en gros, commune et date en gris ; renvoyer en un geste.
  Widget _recent(Map r) => InkWell(
    onTap: () => context.push('/demandes/nouvelle?depuis=${r['id']}'),
    child: Padding(
      padding: const EdgeInsets.symmetric(vertical: 8),
      child: Row(
        children: [
          Container(
            width: 56,
            height: 56,
            decoration: BoxDecoration(color: C.bg, borderRadius: BorderRadius.circular(16)),
            child: const Icon(Icons.location_on, color: C.muted, size: 30),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '${r['dropoff_label'] ?? r['route']}',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w600),
                ),
                Text(
                  [r['dropoff_commune'], r['recipient']].where((x) => x != null && '$x'.isNotEmpty).join(' · '),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(color: C.muted, fontSize: 15),
                ),
              ],
            ),
          ),
          const Icon(Icons.replay, color: C.muted, semanticLabel: 'Renvoyer'),
        ],
      ),
    ),
  );

  /// Panneau du bas : appel à l'action principal en couleur DoniGo.
  Widget _cta(bool open) {
    // fonctions réglées depuis le tableau de bord
    final single = (AppConfig.on('immediate', context) || AppConfig.on('scheduled', context)) && AppConfig.shown('home_send', context);
    final group = AppConfig.on('group', context) && AppConfig.on('immediate', context) && AppConfig.shown('home_group', context); // envoi groupé : immédiat uniquement
    final station = AppConfig.on('station', context) && AppConfig.shown('home_station', context);
    // couleurs réglées depuis le tableau de bord (sinon couleurs d'origine)
    // boutons d'accueil : fond blanc, texte et contour épais de la couleur réglée (prune par défaut)
    final sendFg = AppConfig.color('home_send') ?? C.primary;
    final groupFg = AppConfig.color('home_group') ?? C.primary;
    final gareFg = AppConfig.color('home_station') ?? C.primary;
    return Container(
      padding: const EdgeInsets.fromLTRB(18, 16, 18, 14),
      decoration: const BoxDecoration(
        color: C.surface,
        borderRadius: BorderRadius.vertical(top: Radius.circular(26)),
        boxShadow: [BoxShadow(color: Color(0x1F000000), blurRadius: 18, offset: Offset(0, -4))],
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            open ? AppConfig.text('home_title', 'Proposez votre prix aux livreurs proches', context) : 'Service bientôt disponible',
            style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800),
          ),
          const SizedBox(height: 2),
          Text(
            open ? AppConfig.text('home_subtitle', 'Le premier qui accepte vient chercher votre colis.', context) : 'Les livreurs à la demande ne sont pas encore ouverts. Revenez bientôt.',
            style: const TextStyle(color: C.muted, fontSize: 14.5),
          ),
          const SizedBox(height: 12),
          // « Envoyer un colis » et, à côté, l'envoi groupé (plusieurs colis, un seul livreur) : la carte garde sa hauteur
          Row(
            children: [
              if (single || !open)
                Expanded(
                  flex: 3,
                  child: SizedBox(
                    height: 58,
                    child: OutlinedButton(
                      onPressed: open ? () => context.push('/demandes/nouvelle') : null,
                      style: OutlinedButton.styleFrom(
                        backgroundColor: Colors.white,
                        foregroundColor: sendFg,
                        side: BorderSide(color: sendFg, width: 2),
                        shape: const StadiumBorder(),
                        padding: const EdgeInsets.symmetric(horizontal: 14),
                      ),
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        child: Text(AppConfig.label('home_send', 'Envoyer un colis', context), maxLines: 1, style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800)),
                      ),
                    ),
                  ),
                ),
              if (open && group) ...[
                if (single) const SizedBox(width: 10),
                Expanded(
                  flex: 2,
                  child: SizedBox(
                    height: 58,
                    child: OutlinedButton(
                      key: const Key('envoi-groupe'),
                      onPressed: () => context.push('/groupes/nouveau'),
                      style: OutlinedButton.styleFrom(
                        foregroundColor: groupFg,
                        backgroundColor: Colors.white,
                        side: BorderSide(color: groupFg, width: 2),
                        shape: const StadiumBorder(),
                        padding: const EdgeInsets.symmetric(horizontal: 10),
                      ),
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        child: Text(
                          AppConfig.label('home_group', 'Plusieurs\ncolis', context),
                          maxLines: 2,
                          textAlign: TextAlign.center,
                          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800, height: 1.1),
                        ),
                      ),
                    ),
                  ),
                ),
              ],
            ],
          ),
          if (open && station) ...[
            if (single || group) const SizedBox(height: 10),
            SizedBox(
              width: double.infinity,
              height: 58,
              child: OutlinedButton.icon(
                key: const Key('envoi-gare'),
                onPressed: () => context.push('/demandes/nouvelle?type=gare'),
                icon: const Icon(Icons.directions_bus, size: 24),
                label: FittedBox(
                  fit: BoxFit.scaleDown,
                  child: Text(AppConfig.label('home_station', 'Expédition à l’intérieur', context), maxLines: 1, style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800)),
                ),
                style: OutlinedButton.styleFrom(
                  backgroundColor: Colors.white,
                  foregroundColor: gareFg,
                  side: BorderSide(color: gareFg, width: 2),
                  shape: const StadiumBorder(),
                ),
              ),
            ),
          ],
        ],
      ),
    );
  }

  Widget _empty(bool open) => Container(
    width: double.infinity,
    padding: const EdgeInsets.symmetric(vertical: 28, horizontal: 20),
    decoration: BoxDecoration(
      color: C.surface,
      borderRadius: BorderRadius.circular(16),
      border: Border.all(color: C.border),
    ),
    child: Column(
      children: [
        Container(
          width: 76,
          height: 76,
          decoration: BoxDecoration(color: C.primarySoft, shape: BoxShape.circle),
          child: Icon(Icons.local_shipping_outlined, color: C.primary, size: 34),
        ),
        const SizedBox(height: 14),
        const Text('Aucune livraison en cours', style: TextStyle(fontSize: 17, fontWeight: FontWeight.w800)),
        const SizedBox(height: 6),
        const Text(
          'Vos prochains envois et leur suivi s’afficheront ici.',
          textAlign: TextAlign.center,
          style: TextStyle(color: C.muted),
        ),
      ],
    ),
  );

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final personal = s.stage.name == 'personal';
    final first = '${s.user['first_name'] ?? s.user['name'] ?? ''}'.split(' ').first;
    return Scaffold(
      backgroundColor: C.surface,
      appBar: AppBar(
        automaticallyImplyLeading: false,
        backgroundColor: C.surface,
        surfaceTintColor: Colors.transparent,
        titleSpacing: personal ? 18 : null,
        title: personal ? const Align(alignment: Alignment.centerLeft, child: BrandLogo(height: 30)) : const Text('Livreur à la demande', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 21)),
        leading: personal ? null : IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/aujourdhui')),
        actions: [
          Semantics(
            button: true,
            label: 'Suivre un colis',
            excludeSemantics: true,
            child: InkWell(
              key: const Key('suivre'),
              borderRadius: BorderRadius.circular(10),
              onTap: _toggleSearch,
              child: Padding(padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 4), child: personal ? const BrandText('Suivre') : const Icon(Icons.search, size: 28)),
            ),
          ),
          IconButton(
            tooltip: 'Notifications',
            icon: Badge(isLabelVisible: s.unread > 0, smallSize: 9, backgroundColor: C.primary, child: const Icon(Icons.notifications_none)),
            onPressed: () => context.push('/alertes'),
          ),
          Builder(
            builder: (c) => IconButton(tooltip: 'Menu', icon: const Icon(Icons.menu, size: 30), onPressed: () => Scaffold.of(c).openEndDrawer()),
          ),
          const SizedBox(width: 4),
        ],
      ),
      endDrawer: const SenderMenu(),
      bottomNavigationBar: const SenderNav(0),
      body: Loader(
        refreshPath: '/expedier',
        load: () async {
          final r = await Future.wait([
            s.api.get('/sender/config'),
            s.api.get('/sender/requests'),
            s.api.get('/sender/requests', {'tab': 'active'}),
          ]);
          return {'config': (r[0] as Map)['data'], 'requests': (r[1] as Map)['data'], 'active': (r[2] as Map)['data']};
        },
        builder: (c, d, reload) {
          final cfg = d['config'] as Map;
          final rows = d['requests'] as List;
          final active = d['active'] as List;
          final open = cfg['open'] == true;
          final rest = rows.where((x) => !active.any((y) => y['id'] == x['id'])).take(5).toList();
          // carte de la zone de l'utilisateur en haut ; sous la carte, une seule ligne d'historique visible, le reste en faisant défiler
          const peek = 136.0;
          return Column(
            children: [
              Expanded(
                child: LayoutBuilder(
                  builder: (c, box) {
                    final mapH = (box.maxHeight - peek).clamp(160.0, box.maxHeight);
                    return Column(
                      children: [
                        SizedBox(
                          height: mapH,
                          child: Stack(
                            children: [
                              Positioned.fill(
                                child: HomeMap(api: s.api, greeting: personal && first.isNotEmpty ? 'Bonjour $first 👋' : null),
                              ),
                              Positioned(
                                left: 12,
                                right: 12,
                                top: 8,
                                child: Column(
                                  children: [
                                    if (personal && !s.cityPromptHidden && s.user['city'] == null && ((s.user['cities'] as List?) ?? const []).isNotEmpty)
                                      Padding(
                                        padding: const EdgeInsets.only(bottom: 8),
                                        child: CityPromptCard(
                                          onDismiss: () => setState(() => s.cityPromptHidden = true),
                                          onChoose: () async {
                                            final c = await pickCity(context, s.user['cities'] as List, null);
                                            if (c != null && context.mounted) await act(context, () => s.setCity(c), success: 'Ville enregistrée.');
                                          },
                                        ),
                                      ),
                                    // bandeau d'information réglé depuis le tableau de bord
                                    const AppBanner(padding: EdgeInsets.only(bottom: 8)),
                                    AnimatedSize(
                                      duration: const Duration(milliseconds: 220),
                                      curve: Curves.easeOut,
                                      child: searching
                                          ? Material(color: Colors.transparent, elevation: 4, shadowColor: Colors.black26, borderRadius: BorderRadius.circular(30), child: _searchCard())
                                          : const SizedBox(width: double.infinity),
                                    ),
                                  ],
                                ),
                              ),
                            ],
                          ),
                        ),
                        Expanded(
                          child: ListView(
                            key: const Key('home-history'),
                            padding: const EdgeInsets.fromLTRB(18, 4, 18, 16),
                            children: [
                              if (active.isNotEmpty) ...[H('En cours (${active.length})'), for (final r in active.take(3)) DeliveryTile(r)],
                              if (rest.isNotEmpty) ...[
                                Row(
                                  children: [
                                    const Expanded(
                                      child: Text('Envoyer à nouveau', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                                    ),
                                    TextButton(onPressed: () => context.go('/livraisons'), child: const Text('Historique')),
                                  ],
                                ),
                                for (final r in rest) _recent(r),
                              ],
                              if (rows.isEmpty && active.isEmpty) _empty(open),
                            ],
                          ),
                        ),
                      ],
                    );
                  },
                ),
              ),
              _cta(open),
            ],
          );
        },
      ),
    );
  }
}

/// Menu ☰ de l'accueil : raccourcis du compte expéditeur.
class SenderMenu extends StatelessWidget {
  const SenderMenu({super.key});

  static const items = [
    (Icons.local_shipping_outlined, 'Mes livraisons', '/livraisons'),
    (Icons.notifications_none, 'Notifications', '/alertes'),
    (Icons.place_outlined, 'Mes adresses', '/adresses'),
    (Icons.contacts_outlined, 'Mes destinataires', '/destinataires'),
    (Icons.receipt_long_outlined, 'Reçus', '/moncompte/recus'),
    (Icons.report_problem_outlined, 'Réclamations', '/reclamations'),
    (Icons.help_outline, 'Aide et assistance', '/aide'),
    (Icons.person_outline, 'Mon compte', '/moncompte'),
    (Icons.settings_outlined, 'Paramètres et sécurité', '/moncompte/parametres'),
  ];

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final name = '${s.user['name'] ?? s.user['first_name'] ?? ''}'.trim();
    return Drawer(
      backgroundColor: C.surface,
      child: SafeArea(
        child: ListView(
          padding: const EdgeInsets.symmetric(vertical: 8),
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 12, 8, 12),
              child: Row(
                children: [
                  CircleAvatar(
                    radius: 24,
                    backgroundColor: C.primarySoft,
                    child: Text(
                      name.isEmpty ? '?' : name[0].toUpperCase(),
                      style: TextStyle(color: C.primary, fontWeight: FontWeight.w800, fontSize: 20),
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Text(
                      name.isEmpty ? 'Expéditeur' : name,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800),
                    ),
                  ),
                  IconButton(tooltip: 'Fermer', icon: const Icon(Icons.close), onPressed: () => Navigator.of(context).pop()),
                ],
              ),
            ),
            const Divider(height: 1),
            for (final (icon, label, path) in items)
              ListTile(
                leading: Icon(icon, color: C.text),
                title: Text(label, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w600)),
                trailing: path == '/alertes' && s.unread > 0 ? Badge(label: Text('${s.unread}'), backgroundColor: C.primary) : null,
                onTap: () {
                  final router = GoRouter.of(context);
                  Navigator.of(context).pop();
                  router.push(path);
                },
              ),
            if (s.stage.name == 'personal') ...[
              const Divider(height: 1),
              ListTile(
                leading: const Icon(Icons.logout, color: C.error),
                title: const Text(
                  'Se déconnecter',
                  style: TextStyle(fontSize: 16, fontWeight: FontWeight.w600, color: C.error),
                ),
                onTap: () async {
                  final nav = Navigator.of(context);
                  if (!await ask(context, 'Se déconnecter ?', 'Vous devrez saisir à nouveau votre e-mail et votre mot de passe.', ok: 'Se déconnecter')) return;
                  nav.pop();
                  await s.logout();
                },
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// Nouvelle demande : collecte (position GPS), livraison, colis, moment, prix proposé, paiement.
class NewRequestScreen extends StatefulWidget {
  const NewRequestScreen({super.key, this.from, this.vehicle, this.station = false});

  /// Envoi en gare routière (villes de l'intérieur) : dépôt du colis à une compagnie de car.
  final bool station;

  /// Véhicule choisi sur l'accueil (tuile).
  final String? vehicle;

  /// Réexpédier (C25) : reprend adresses, destinataire et colis d'une demande passée, sans son prix.
  final String? from;
  @override
  State<NewRequestScreen> createState() => _NewRequestScreenState();
}

class _NewRequestScreenState extends State<NewRequestScreen> {
  final c = {
    for (final k in [
      'pickup_label',
      'pickup_commune',
      'pickup_contact',
      'pickup_phone',
      'pickup_notes',
      'dropoff_label',
      'dropoff_commune',
      'recipient_name',
      'recipient_phone',
      'dropoff_notes',
      'parcel_description',
      'weight',
      'price',
      'declared',
      'station_company',
      'station_city',
      'station_fare',
      'article',
    ])
      k: TextEditingController(),
  };
  Map? cfg;
  Object? loadErr;
  String size = 'small', pay = 'cash_delivery';
  bool fragile = false, later = false, busy = false, locating = false, code = false, remember = false;
  bool article = false; // le destinataire paie l'article à la livraison : le livreur encaisse et remet la somme au vendeur
  late bool gare = widget.station;
  String? stationPlace;
  List<Map> favStations = const []; // gares déjà utilisées, proposées en premier
  int step = 0;
  String? vehicle;
  GeoConfig? geo;
  String? category;
  double? dLat, dLng;
  double? lat, lng;
  Map? quote; // D50 : distance du trajet et prix minimum du palier
  String? _quoteKey;
  int? accuracy;
  DateTime? when;
  Map<String, String> fields = {};
  String? err;

  final scroll = ScrollController();
  final descFocus = FocusNode();
  bool _phoneDone = false, _autoScrolled = false;
  bool _fromSaved = false; // destinataire enregistré choisi en page 1 : page 2 ouverte sur la nature du colis

  @override
  void initState() {
    super.initState();
    final u = context.session.user;
    c['pickup_contact']!.text = '${u['name'] ?? ''}';
    c['pickup_phone']!.text = '${u['phone'] ?? '+225'}';
    c['recipient_phone']!.addListener(_phoneChanged);
    c['parcel_description']!.addListener(_refresh);
    c['recipient_name']!.addListener(_refresh);
    c['price']!.addListener(_refresh);
    c['station_fare']!.addListener(_refresh);
    load();
  }

  @override
  void dispose() {
    scroll.dispose();
    descFocus.dispose();
    for (final x in c.values) {
      x.dispose();
    }
    super.dispose();
  }

  void _refresh() {
    if (mounted) setState(() {});
  }

  int get _phoneDigits => c['recipient_phone']!.text.replaceAll(RegExp(r'\D'), '').length;
  int get _price => int.tryParse(c['price']!.text.replaceAll(RegExp(r'\D'), '')) ?? 0;

  /// Étape 2 : téléphone (10 chiffres) et nature du colis renseignés.
  bool get step1Ok => _phoneDigits == 10 && c['parcel_description']!.text.trim().isNotEmpty && (!gare || c['recipient_name']!.text.trim().isNotEmpty);

  /// Étape 3 : prix au moins égal au minimum, paiement choisi, date si programmée.
  bool get step2Ok => _price > 0 && _price >= minPrice && pay.isNotEmpty && (!later || when != null) && (!gare || _fare >= 100);
  int get _article => int.tryParse(c['article']!.text.replaceAll(RegExp(r'\D'), '')) ?? 0;
  bool get _articleOn => !gare && article && cfg?['article_cod']?['available'] == true && AppConfig.on('article_cod', context);
  int get _fare => int.tryParse(c['station_fare']!.text.replaceAll(RegExp(r'\D'), '')) ?? 0;

  /// Défilement automatique vers le bas pour montrer les champs suivants.
  void _scrollEnd({Duration delay = Duration.zero}) {
    Future.delayed(delay, () {
      if (!mounted || !scroll.hasClients) return;
      scroll.animateTo(scroll.position.maxScrollExtent, duration: const Duration(milliseconds: 450), curve: Curves.easeOutCubic);
    });
  }

  /// Numéro complet : on descend vers la nature du colis et on y place le curseur.
  void _phoneChanged() {
    final done = _phoneDigits == 10;
    if (done && !_phoneDone && step == 1) {
      if (c['parcel_description']!.text.trim().isEmpty) descFocus.requestFocus();
      _scrollEnd(delay: const Duration(milliseconds: 350));
    }
    _phoneDone = done;
    _refresh();
  }

  Future<void> load() async {
    final api = context.session.api;
    try {
      final r = await api.get('/sender/config') as Map;
      geo = await GeoConfig.load(api);
      Map? prev;
      if (widget.from != null) prev = ((await api.get('/sender/requests/${widget.from}')) as Map)['data'] as Map;
      Map? home;
      if (prev == null) {
        final a = ((await api.get('/sender/addresses')) as Map)['data'] as List;
        home = a.cast<Map?>().firstWhere((x) => x?['is_default'] == true, orElse: () => null);
      }
      VehicleCatalog.load(api);
      if (gare || prev?['station'] != null) {
        try {
          favStations = (((await api.get('/sender/stations')) as Map)['data'] as List).cast<Map>();
        } catch (_) {
          // favoris facultatifs : la recherche Google Maps reste disponible
        }
      }
      setState(() {
        cfg = r['data'] as Map;
        loadErr = null;
        if (prev != null) {
          final p = prev['pickup'] as Map, d = prev['dropoff'] as Map, pa = prev['parcel'] as Map;
          c['pickup_label']!.text = '${p['label']}';
          c['pickup_commune']!.text = '${p['commune']}';
          c['pickup_contact']!.text = '${p['contact'] ?? ''}';
          c['pickup_phone']!.text = '${p['phone'] ?? '+225'}';
          c['pickup_notes']!.text = '${p['notes'] ?? ''}';
          lat = asCoord(p['lat']);
          lng = asCoord(p['lng']);
          c['dropoff_label']!.text = '${d['label']}';
          c['dropoff_commune']!.text = '${d['commune']}';
          c['recipient_name']!.text = '${d['recipient'] ?? ''}';
          c['recipient_phone']!.text = _local('${d['phone'] ?? ''}');
          if (prev['vehicle_type'] != null) vehicle = '${prev['vehicle_type']}';
          c['dropoff_notes']!.text = '${d['notes'] ?? ''}';
          dLat = asCoord(d['lat']);
          dLng = asCoord(d['lng']);
          c['parcel_description']!.text = '${pa['description'] ?? ''}';
          size = '${pa['size'] ?? 'small'}';
          fragile = pa['fragile'] == true;
          category = (prev['content'] as Map?)?['category'] as String?;
          code = prev['delivery_code_required'] == true;
          final st = prev['station'] as Map?;
          if (st != null) {
            gare = true;
            c['station_company']!.text = '${st['company']}';
            c['station_city']!.text = '${st['city']}';
          }
        }
        if (widget.vehicle != null && prev == null) vehicle = widget.vehicle;
        if (gare) pay = 'cash_pickup'; // course et frais de car remis au livreur à la collecte
        // uniquement les véhicules du tableau de bord : premier de la liste par défaut
        if (!_vehicles.any((v) => v['value'] == vehicle)) vehicle = _vehicles.isEmpty ? null : '${(_vehicles.first as Map)['value']}';
      });
      if (prev == null) autoLocate(home);
    } catch (e) {
      setState(() => loadErr = e);
    }
  }

  /// Numéro sans l'indicatif +225 (affiché à part, non modifiable).
  static String _local(String p) {
    final d = p.replaceAll(RegExp(r'\D'), '');
    return d.startsWith('225') && d.length > 10 ? d.substring(3) : d;
  }

  void usePickup(Map a) {
    c['pickup_label']!.text = [a['address'], if (a['landmark'] != null) a['landmark']].join(', ');
    c['pickup_commune']!.text = '${a['commune']}';
    if (a['contact_name'] != null) c['pickup_contact']!.text = '${a['contact_name']}';
    if (a['phone'] != null) c['pickup_phone']!.text = '${a['phone']}';
    if (a['notes'] != null) c['pickup_notes']!.text = '${a['notes']}';
    lat = asCoord(a['lat']);
    lng = asCoord(a['lng']);
    accuracy = null;
  }

  void useDropoff(Map a) {
    c['dropoff_label']!.text = [a['address'], if (a['landmark'] != null) a['landmark']].join(', ');
    c['dropoff_commune']!.text = '${a['commune']}';
    if (a['notes'] != null) c['dropoff_notes']!.text = '${a['notes']}';
    dLat = asCoord(a['lat']);
    dLng = asCoord(a['lng']);
  }

  void useRecipient(Map r) {
    c['recipient_name']!.text = '${r['name']}';
    c['recipient_phone']!.text = _local('${r['phone']}');
    if (r['address'] != null) c['dropoff_label']!.text = [r['address'], if (r['landmark'] != null) r['landmark']].join(', ');
    if (r['commune'] != null) c['dropoff_commune']!.text = '${r['commune']}';
    if (r['notes'] != null) c['dropoff_notes']!.text = '${r['notes']}';
    if (r['address'] != null) {
      dLat = asCoord(r['lat']);
      dLng = asCoord(r['lng']);
    }
    remember = false;
  }

  void restrictions() => showDialog(
    context: context,
    builder: (x) => AlertDialog(
      title: const Text('Objets interdits'),
      content: Text('${cfg?['restrictions'] ?? ''}'),
      actions: [FilledButton(onPressed: () => Navigator.pop(x), child: const Text('J’ai compris'))],
    ),
  );

  /// Collecte = position actuelle (GPS + adresse), sinon adresse par défaut.
  Future<void> autoLocate(Map? home, {bool force = false}) async {
    setState(() => locating = true);
    try {
      final p = await locateMe(context.session.api);
      if (mounted && (force || c['pickup_label']!.text.isEmpty)) setState(() => setPickup(p));
    } catch (e) {
      if (!mounted) return;
      if (home != null && c['pickup_label']!.text.isEmpty) {
        setState(() => usePickup(home));
      } else {
        toast(context, '$e', error: true);
      }
    } finally {
      if (mounted) setState(() => locating = false);
      // position trouvée : la page descend seule jusqu'à « Destinataire enregistré »
      if (mounted && step == 0 && lat != null) _scrollEnd(delay: const Duration(milliseconds: 350));
    }
  }

  void setPickup(Place p) {
    c['pickup_label']!.text = p.label;
    c['pickup_commune']!.text = p.commune ?? '';
    if ((p.notes ?? '').isNotEmpty) c['pickup_notes']!.text = p.notes!;
    lat = p.hasPoint ? p.lat : null;
    lng = p.hasPoint ? p.lng : null;
    accuracy = p.gps ? p.accuracy : null;
  }

  void setDropoff(Place p) {
    c['dropoff_label']!.text = p.label;
    c['dropoff_commune']!.text = p.commune ?? '';
    if ((p.notes ?? '').isNotEmpty) c['dropoff_notes']!.text = p.notes!;
    dLat = p.hasPoint ? p.lat : null;
    dLng = p.hasPoint ? p.lng : null;
    // gare trouvée sur Google Maps : nom de la compagnie rempli (modifiable), remplacé à chaque nouvelle gare choisie
    if (gare && !p.gps && p.title.trim().isNotEmpty) {
      c['station_company']!.text = p.title;
      stationPlace = null;
      fields = {...fields}..remove('station_company');
    }
  }

  /// Gare favorite : lieu, compagnie et ville repris d'un envoi précédent.
  void useStation(Map g) {
    c['dropoff_label']!.text = '${g['label']}';
    c['dropoff_commune']!.text = '${g['commune'] ?? ''}';
    c['dropoff_notes']!.text = '${g['notes'] ?? ''}';
    dLat = asCoord(g['lat']);
    dLng = asCoord(g['lng']);
    c['station_company']!.text = '${g['company']}';
    c['station_city']!.text = '${g['city']}';
    stationPlace = g['place_id'] as String?;
    fields = {};
  }

  Place? _current(String k, double? la, double? ln) =>
      c['${k}_label']!.text.isEmpty ? null : Place(title: c['${k}_label']!.text, commune: c['${k}_commune']!.text, lat: la ?? 0, lng: ln ?? 0, notes: c['${k}_notes']!.text);

  Future<void> pickPickup([BuildContext? from]) async {
    final p = await pickPlace(from ?? context, context.session.api, title: 'Lieu de collecte', initial: _current('pickup', lat, lng), confirm: 'Confirmer la collecte');
    if (p != null) setState(() => setPickup(p));
  }

  Future<void> pickDropoff([BuildContext? from]) async {
    final cur = _current('dropoff', dLat, dLng);
    final p = await pickPlace(
      from ?? context,
      context.session.api,
      title: gare ? 'Gare de la compagnie' : 'Lieu de livraison',
      initial: cur,
      near: lat != null ? LatLng(lat!, lng!) : null,
      search: cur == null || gare,
      confirm: gare ? 'Confirmer la gare' : 'Confirmer la livraison',
    );
    if (p != null) setState(() => setDropoff(p));
  }

  Future<void> pickWhen() async {
    final min = DateTime.now().add(Duration(minutes: ((cfg?['booking_min_minutes'] ?? 60) as num).toInt()));
    final d = await showDatePicker(context: context, firstDate: DateTime(min.year, min.month, min.day), lastDate: DateTime.now().add(const Duration(days: 30)), initialDate: when ?? min);
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(when ?? min));
    if (t == null) return;
    setState(() => when = DateTime(d.year, d.month, d.day, t.hour, t.minute));
  }

  Future<void> submit() async {
    if (c['price']!.text.trim().isEmpty) return setState(() => fields = {'proposed_price_xof': 'Proposez un prix.'});
    final typed = int.tryParse(c['price']!.text.replaceAll(RegExp(r'\D'), '')) ?? 0;
    if (minPrice > 0 && typed < minPrice) return setState(() => fields = {'proposed_price_xof': 'Minimum pour ce trajet : ${Fmt.xof(minPrice)}.'});
    if (later && when == null) return setState(() => err = 'Choisissez la date et l’heure de collecte.');
    if (_articleOn && _article <= 0) return setState(() => fields = {'article_xof': 'Indiquez le prix de l’article.'});
    final api = context.session.api;
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    String? v(String k) => c[k]!.text.trim().isEmpty ? null : c[k]!.text.trim();
    try {
      final r = await api.post('/sender/requests', {
        'pickup_label': v('pickup_label'),
        'pickup_commune': v('pickup_commune'),
        'pickup_lat': lat,
        'pickup_lng': lng,
        'pickup_contact': v('pickup_contact'),
        'pickup_phone': c['pickup_phone']!.text.replaceAll(' ', ''),
        'pickup_notes': v('pickup_notes'),
        'dropoff_label': v('dropoff_label'),
        'dropoff_commune': v('dropoff_commune'),
        'dropoff_lat': dLat,
        'dropoff_lng': dLng,
        'recipient_name': v('recipient_name'),
        'recipient_phone': _recipientPhone,
        'dropoff_notes': v('dropoff_notes'),
        'vehicle_type': vehicle,
        'parcel_description': v('parcel_description'),
        'fragile': fragile,
        'content_category': category,
        'require_delivery_code': code,
        'proposed_price_xof': int.tryParse(c['price']!.text.replaceAll(RegExp(r'\D'), '')),
        'payment_mode': pay,
        if (_articleOn) 'article_xof': _article,
        'scheduled_at': later ? when!.toUtc().toIso8601String() : null,
        if (gare) ...{
          'kind': 'station',
          'station_company': v('station_company'),
          'station_city': v('station_city'),
          'station_place_id': stationPlace,
          'station_fare_xof': _fare,
          'require_delivery_code': false,
        },
      }) as Map;
      if (remember) {
        final parts = (v('recipient_name') ?? 'Destinataire').split(' ');
        await api
            .post('/sender/recipients', {
              'first_name': parts.first,
              'last_name': parts.length > 1 ? parts.sublist(1).join(' ') : null,
              'phone': _recipientPhone,
              'commune': v('dropoff_commune'),
              'address': v('dropoff_label'),
              'notes': v('dropoff_notes'),
              'lat': dLat,
              'lng': dLng,
            })
            .catchError((_) => null); // demande déjà créée : l'enregistrement du contact est facultatif
      }
      if (mounted) context.pushReplacement('/demandes/${(r['data'] as Map)['id']}');
    } on ApiError catch (e) {
      setState(() {
        err = e.message;
        fields = e.fields;
        // Ramène à l'étape qui contient le champ en erreur.
        final k = e.fields.keys;
        if (k.any(
          (x) =>
              x.startsWith('pickup_l') ||
              x.startsWith('pickup_c') && x != 'pickup_contact' ||
              x.startsWith('dropoff_l') ||
              x.startsWith('dropoff_c') ||
              x == 'vehicle_type' ||
              x == 'station_company' ||
              x == 'station_city',
        )) {
          step = 0;
        } else if (k.any((x) => x.startsWith('recipient') || x.startsWith('parcel'))) {
          step = 1;
        }
      });
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Widget _section(String t) => Padding(padding: const EdgeInsets.only(top: 8), child: H(t));

  List get _vehicles => (cfg?['vehicles'] as List?) ?? const [];
  String get _vehLabel => '${_vehicles.cast<Map?>().firstWhere((v) => v?['value'] == vehicle, orElse: () => null)?['label'] ?? ''}';
  String get _recipientPhone => '+225${c['recipient_phone']!.text.replaceAll(RegExp(r'\D'), '')}';

  void next() {
    if (step == 0) {
      if (c['pickup_label']!.text.isEmpty) return setState(() => err = 'Choisissez le lieu de collecte.');
      if (c['dropoff_label']!.text.isEmpty) return setState(() => err = 'Choisissez le lieu de livraison.');
      if (vehicle == null) return setState(() => err = 'Choisissez le type de véhicule.');
      if (gare) {
        final e = <String, String>{
          if (c['station_company']!.text.trim().length < 2) 'station_company': 'Nom de la compagnie de car obligatoire.',
          if (c['station_city']!.text.trim().length < 2) 'station_city': 'Ville de destination obligatoire.',
        };
        if (e.isNotEmpty) return setState(() => fields = e);
      }
    } else if (step == 1) {
      final e = <String, String>{};
      if (gare && c['recipient_name']!.text.trim().isEmpty) e['recipient_name'] = 'Nom du destinataire obligatoire : il le donne à la gare pour retirer le colis.';
      if (c['recipient_phone']!.text.replaceAll(RegExp(r'\D'), '').length != 10) e['recipient_phone'] = 'Saisissez les 10 chiffres du numéro.';
      if (c['parcel_description']!.text.trim().isEmpty) e['parcel_description'] = 'Indiquez la nature du colis.';
      if (e.isNotEmpty) return setState(() => fields = e);
    }
    setState(() {
      err = null;
      fields = {};
      step++;
      _autoScrolled = false;
      _phoneDone = _phoneDigits == 10;
    });
    if (step == 2) _loadQuote();
    if (step == 1 && _fromSaved) {
      _fromSaved = false;
      _autoScrolled = true;
      final empty = c['parcel_description']!.text.trim().isEmpty;
      Future.delayed(const Duration(milliseconds: 400), () async {
        if (!mounted || !scroll.hasClients) return;
        await scroll.animateTo(scroll.position.maxScrollExtent, duration: const Duration(milliseconds: 450), curve: Curves.easeOutCubic);
        if (mounted && empty) descFocus.requestFocus();
      });
    }
  }

  /// Prix minimum du trajet (règle du tableau de bord pour la distance et le véhicule), jamais sous le minimum général.
  int get minPrice {
    final a = (cfg?['min_price_xof'] as num?)?.toInt() ?? 0, b = (quote?['min_price_xof'] as num?)?.toInt() ?? 0;
    return a > b ? a : b;
  }

  /// Devis : prix minimum fixé par le super administrateur pour la distance et le véhicule choisi (affiché sous le champ, jamais prérempli).
  Future<void> _loadQuote() async {
    if (lat == null || lng == null || dLat == null || dLng == null) return;
    final key = '$lat,$lng>$dLat,$dLng|$vehicle';
    if (key == _quoteKey && quote != null) return;
    try {
      final r = await context.session.api.get('/sender/quote', {'pickup_lat': '$lat', 'pickup_lng': '$lng', 'dropoff_lat': '$dLat', 'dropoff_lng': '$dLng', 'vehicle_type': vehicle}) as Map;
      if (!mounted) return;
      setState(() {
        quote = r['data'] as Map;
        _quoteKey = key;
      });
    } catch (_) {
      // devis indisponible : le serveur contrôle le minimum à l'envoi
    }
  }

  /// Étape 3 : une fois le prix prérempli, on fait apparaître paiement et moment.
  void _showRest() {
    if (_autoScrolled || step != 2 || _price < minPrice) return;
    _autoScrolled = true;
    _scrollEnd(delay: const Duration(milliseconds: 500));
  }

  void prev() => step == 0 ? back(context, '/expedier') : setState(() => (step--, err = null));

  /// « Modifier » : fenêtre pour changer adresse, nom et téléphone de l'expéditeur ou du destinataire sans quitter la page.
  Future<void> editParty(bool sender) async {
    final n = TextEditingController(text: c[sender ? 'pickup_contact' : 'recipient_name']!.text);
    final t = TextEditingController(text: sender ? c['pickup_phone']!.text : c['recipient_phone']!.text);
    final d = TextEditingController(text: c['parcel_description']!.text);
    final parcel = !sender && step == 2;
    String? e;
    final ok = await showDialog<bool>(
      context: context,
      builder: (x) => StatefulBuilder(
        builder: (x, setD) {
          final label = c[sender ? 'pickup_label' : 'dropoff_label']!.text, commune = c[sender ? 'pickup_commune' : 'dropoff_commune']!.text;
          return AlertDialog(
            title: Text(sender ? 'Expéditeur' : 'Destinataire'),
            scrollable: true,
            content: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(sender ? 'Adresse de collecte' : 'Adresse de livraison', style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13)),
                const SizedBox(height: 6),
                Material(
                  color: _cardBg,
                  borderRadius: BorderRadius.circular(12),
                  child: InkWell(
                    borderRadius: BorderRadius.circular(12),
                    onTap: () async {
                      sender ? await pickPickup(x) : await pickDropoff(x);
                      setD(() {});
                    },
                    child: Padding(
                      padding: const EdgeInsets.fromLTRB(12, 10, 10, 10),
                      child: Row(
                        children: [
                          Icon(Icons.place_outlined, size: 18, color: sender ? C.success : C.primary),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  label.isEmpty ? 'Choisir l’adresse' : label,
                                  maxLines: 2,
                                  overflow: TextOverflow.ellipsis,
                                  style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
                                ),
                                if (commune.isNotEmpty) Text(commune, style: const TextStyle(color: C.muted, fontSize: 12)),
                              ],
                            ),
                          ),
                          const SizedBox(width: 6),
                          Text(
                            'Changer',
                            style: TextStyle(color: C.primary, fontWeight: FontWeight.w700, fontSize: 13),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
                const SizedBox(height: 12),
                Field(sender ? 'Nom (remis au livreur par)' : (gare ? 'Nom du destinataire' : 'Nom du destinataire (facultatif)'), controller: n, required: sender || gare),
                Field(
                  sender ? 'Téléphone' : 'Téléphone du destinataire',
                  controller: t,
                  required: true,
                  keyboard: TextInputType.phone,
                  prefix: sender ? null : '+225',
                  formatters: sender ? null : [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(10)],
                  error: e,
                  suffix: ContactButton(
                    onPicked: (name, p) {
                      t.text = sender ? '+225$p' : p;
                      if (name != null) n.text = name;
                    },
                  ),
                ),
                if (parcel) Field('Nature du colis (contenu)', controller: d, required: true),
              ],
            ),
            actions: [
              TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Annuler')),
              FilledButton(
                onPressed: () {
                  final digits = t.text.replaceAll(RegExp(r'\D'), '');
                  if ((sender || gare) && n.text.trim().isEmpty) return setD(() => e = 'Indiquez le nom.');
                  if (sender ? digits.length < 10 : digits.length != 10) return setD(() => e = 'Numéro à 10 chiffres.');
                  if (parcel && d.text.trim().isEmpty) return setD(() => e = 'Indiquez la nature du colis.');
                  Navigator.pop(x, true);
                },
                child: const Text('Valider'),
              ),
            ],
          );
        },
      ),
    );
    if (ok != true || !mounted) return;
    setState(() {
      if (sender) {
        c['pickup_contact']!.text = n.text.trim();
        c['pickup_phone']!.text = t.text.trim();
      } else {
        c['recipient_name']!.text = n.text.trim();
        c['recipient_phone']!.text = t.text.replaceAll(RegExp(r'\D'), '');
        if (parcel) c['parcel_description']!.text = d.text.trim();
      }
    });
  }

  /// Destinataire enregistré (page 1) : adresse de livraison, nom et téléphone repris.
  Future<void> chooseRecipient() async {
    final r = await context.push<Map>('/destinataires?choisir=1');
    if (r != null && mounted)
      setState(() {
        useRecipient(r);
        _fromSaved = true;
      });
  }

  /// Carte véhicule au format 16:9 : image du tableau de bord et libellé, sélection en magenta.
  Widget _vehicleCard(Map v) {
    final sel = vehicle == v['value'];
    return Padding(
      padding: const EdgeInsets.only(right: 10),
      child: SizedBox(
        width: 148,
        child: AspectRatio(
          aspectRatio: 16 / 9,
          child: Material(
            color: sel ? C.primarySoft : C.surface,
            elevation: sel ? 0 : 1,
            shadowColor: Colors.black26,
            borderRadius: BorderRadius.circular(16),
            child: InkWell(
              borderRadius: BorderRadius.circular(16),
              onTap: () => setState(() => (vehicle = '${v['value']}', err = null)),
              child: AnimatedContainer(
                duration: const Duration(milliseconds: 150),
                padding: const EdgeInsets.symmetric(horizontal: 10),
                decoration: BoxDecoration(
                  borderRadius: BorderRadius.circular(16),
                  border: Border.all(color: sel ? C.primary : C.border, width: sel ? 2 : 1),
                ),
                child: Row(
                  children: [
                    VehicleImage('${v['value']}', url: v['image_url'] as String?, size: 50),
                    const SizedBox(width: 8),
                    Expanded(
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        alignment: Alignment.centerLeft,
                        child: Text(
                          '${v['label']}',
                          style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: sel ? C.primaryDark : C.text),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  static const _cardBg = Color(0xFFF7F7F7);

  Widget _cap(String t) => Padding(
    padding: const EdgeInsets.only(top: 6, bottom: 6, left: 2),
    child: Text(
      t,
      style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w800, letterSpacing: 1.1, color: C.text),
    ),
  );

  Widget _edit(VoidCallback f, String label) => Semantics(
    button: true,
    label: label,
    excludeSemantics: true,
    child: InkWell(
      onTap: f,
      borderRadius: BorderRadius.circular(8),
      child: Padding(
        padding: EdgeInsets.symmetric(horizontal: 6, vertical: 6),
        child: Text(
          'Modifier',
          style: TextStyle(color: C.primary, fontWeight: FontWeight.w700, fontSize: 12.5),
        ),
      ),
    ),
  );

  /// Carte compacte sur fond #f7f7f7 : adresse en titre, commune et téléphone en petit, « Modifier » ouvre la fenêtre d'édition.
  Widget _party({required String cap, required String title, required String commune, required String phone, required VoidCallback onEdit, String? extra, bool warn = false}) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      _cap(cap),
      Container(
        padding: const EdgeInsets.fromLTRB(14, 10, 8, 6),
        decoration: BoxDecoration(
          color: _cardBg,
          borderRadius: BorderRadius.circular(14),
          border: warn ? Border.all(color: C.error) : null,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              title.isEmpty ? '—' : title,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14.5),
            ),
            if (extra != null && extra.isNotEmpty) Text(extra, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12.5)),
            Row(
              children: [
                Expanded(
                  child: Text(
                    commune,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(color: C.muted, fontSize: 12.5),
                  ),
                ),
                if (phone.isNotEmpty) ...[
                  const SizedBox(width: 8),
                  Flexible(
                    flex: 2,
                    child: FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Text(phone, style: const TextStyle(fontSize: 12.5)),
                    ),
                  ),
                ],
                const SizedBox(width: 4),
                _edit(onEdit, cap == 'EXPÉDITEUR' ? 'Modifier l’expéditeur' : 'Modifier le destinataire'),
              ],
            ),
          ],
        ),
      ),
    ],
  );

  /// Rappel des étapes précédentes (pages 2 et 3) : expéditeur et destinataire, chacun dans sa carte.
  List<Widget> _recap({bool full = false}) {
    final name = c['recipient_name']!.text.trim();
    final parcel = [c['parcel_description']!.text.trim(), if (fragile) 'fragile'].where((x) => x.isNotEmpty).join(' · ');
    final img = _vehicles.cast<Map?>().firstWhere((v) => v?['value'] == vehicle, orElse: () => null)?['image_url'] as String?;
    return [
      if (full)
        Row(
          children: [
            VehicleImage(vehicle, url: img, size: 26),
            const SizedBox(width: 8),
            Expanded(
              child: Text(_vehLabel, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13.5)),
            ),
            _edit(() => setState(() => step = 0), 'Modifier le véhicule'),
          ],
        ),
      _party(
        cap: 'EXPÉDITEUR',
        title: c['pickup_label']!.text,
        extra: c['pickup_contact']!.text.trim().isEmpty ? null : 'Remis par ${c['pickup_contact']!.text.trim()}',
        commune: c['pickup_commune']!.text,
        phone: _fmtPhone(c['pickup_phone']!.text),
        warn: fields['pickup_contact'] != null || fields['pickup_phone'] != null,
        onEdit: () => editParty(true),
      ),
      _party(
        cap: gare ? 'GARE · ${c['station_company']!.text.trim().toUpperCase()} → ${c['station_city']!.text.trim().toUpperCase()}' : 'DESTINATAIRE',
        title: c['dropoff_label']!.text,
        extra: [if (name.isNotEmpty) name, if (full && parcel.isNotEmpty) parcel].join(' · '),
        commune: c['dropoff_commune']!.text,
        phone: _phoneDigits == 10 ? _fmtPhone(_recipientPhone) : '',
        onEdit: () => editParty(false),
      ),
      const SizedBox(height: 8),
    ];
  }

  /// « +2250707070707 » → « +225 07 07 07 07 07 ».
  static String _fmtPhone(String p) {
    final d = p.replaceAll(RegExp(r'\D'), '');
    if (d.length != 13 || !d.startsWith('225')) return p;
    final n = d.substring(3);
    return '+225 ${[for (var k = 0; k < 10; k += 2) n.substring(k, k + 2)].join(' ')}';
  }

  /// Choix unique (boutons radio) : un seul moment de paiement par demande, jamais les deux.
  Widget _payTile(String value, String label, bool available) => ListTile(
    contentPadding: EdgeInsets.zero,
    enabled: available,
    leading: Icon(pay == value ? Icons.radio_button_checked : Icons.radio_button_unchecked, color: !available ? C.border : (pay == value ? C.primary : C.muted)),
    onTap: available ? () => setState(() => pay = value) : null,
    title: Text(label),
    subtitle: available ? null : const Text('Indisponible pour le moment'),
    selected: pay == value,
    selectedColor: C.text,
  );

  List<Widget> _step0() => [
    if (geo?.available == true) ...[
      RouteMap(
        cfg: geo!,
        from: lat != null ? LatLng(lat!, lng!) : null,
        to: dLat != null ? LatLng(dLat!, dLng!) : null,
        fromLabel: c['pickup_label']!.text.split(',').first,
        height: 230,
        onLocate: locating ? null : () => autoLocate(null, force: true),
      ),
      const SizedBox(height: 10),
    ],
    Box(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
      child: Column(
        children: [
          AddressRow(
            color: C.success,
            caption: lat != null && accuracy != null ? 'Collecte · ma position (± $accuracy m)' : 'Collecte',
            text: c['pickup_label']!.text.isEmpty ? 'Choisir le lieu de collecte' : c['pickup_label']!.text,
            sub: c['pickup_commune']!.text,
            loading: locating,
            error: fields['pickup_label'] ?? fields['pickup_commune'] ?? fields['pickup_lat'],
            onTap: pickPickup,
          ),
          const Divider(height: 1),
          AddressRow(
            color: C.primary,
            caption: gare ? 'Gare de la compagnie de car' : 'Livraison',
            text: c['dropoff_label']!.text.isEmpty ? (gare ? 'Rechercher la gare (ex. compagnie + Adjamé)' : 'Où livrer le colis ?') : c['dropoff_label']!.text,
            sub: c['dropoff_commune']!.text,
            error: fields['dropoff_label'] ?? fields['dropoff_commune'] ?? fields['dropoff_lat'],
            onTap: pickDropoff,
          ),
        ],
      ),
    ),
    if (gare && favStations.isNotEmpty) ...[
      const Text('Gares déjà utilisées', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
      const SizedBox(height: 6),
      Wrap(
        spacing: 8,
        runSpacing: 8,
        children: [
          for (final g in favStations)
            ChoiceChip(
              key: Key('fav-${g['company']}-${g['city']}'),
              avatar: const Icon(Icons.directions_bus, size: 18),
              label: Text('${g['company']} → ${g['city']}'),
              selected: c['station_company']!.text == '${g['company']}' && c['dropoff_label']!.text == '${g['label']}' && c['station_city']!.text == '${g['city']}',
              onSelected: (_) => setState(() => useStation(g)),
            ),
        ],
      ),
      const SizedBox(height: 10),
    ],
    if (gare) ...[
      Field(
        'Nom de la compagnie de car',
        key: const Key('station_company'),
        controller: c['station_company'],
        required: true,
        hint: 'Rempli depuis Google Maps, modifiable',
        error: fields['station_company'],
      ),
      Field('Ville de destination', key: const Key('station_city'), controller: c['station_city'], required: true, hint: 'Ex. Bouaké', error: fields['station_city']),
      const SizedBox(height: 6),
    ],
    const Text('Type de véhicule', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
    const Padding(
      padding: EdgeInsets.only(top: 2, bottom: 10),
      child: Text('Seuls les livreurs équipés de ce véhicule reçoivent la demande.', style: TextStyle(color: C.muted, fontSize: 13)),
    ),
    SizedBox(
      height: 92,
      child: _vehicles.isEmpty
          ? const Center(
              child: Text('Aucun type de véhicule disponible pour le moment.', style: TextStyle(color: C.muted)),
            )
          : ListView(scrollDirection: Axis.horizontal, clipBehavior: Clip.none, padding: const EdgeInsets.only(bottom: 4), children: [for (final v in _vehicles) _vehicleCard(v as Map)]),
    ),
    if (fields['vehicle_type'] != null) Text(fields['vehicle_type']!, style: const TextStyle(color: C.error)),
    const SizedBox(height: 14),
    if (!gare) Btn('Destinataire enregistré', kind: K.o, icon: Icons.people_outline, onPressed: chooseRecipient),
  ];

  List<Widget> _step1() => [
    ..._recap(),
    _section(gare ? 'Destinataire dans la ville de ${c['station_city']!.text.trim()}' : 'Destinataire'),
    Field(
      gare ? 'Nom du destinataire' : 'Nom du destinataire (facultatif)',
      key: const Key('recipient_name'),
      controller: c['recipient_name'],
      required: gare,
      hint: 'Ex. Konan Koffi',
      error: fields['recipient_name'],
    ),
    Field(
      'Téléphone du destinataire',
      controller: c['recipient_phone'],
      required: true,
      prefix: '+225',
      keyboard: TextInputType.phone,
      hint: '07 00 00 00 00',
      formatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(10)],
      error: fields['recipient_phone'],
      suffix: ContactButton(
        onPicked: (name, p) => setState(() {
          c['recipient_phone']!.text = p;
          if (name != null && c['recipient_name']!.text.trim().isEmpty) c['recipient_name']!.text = name;
        }),
      ),
    ),
    CheckboxListTile(
      contentPadding: EdgeInsets.zero,
      controlAffinity: ListTileControlAffinity.leading,
      value: remember,
      activeColor: C.primary,
      onChanged: (v) => setState(() => remember = v ?? false),
      title: const Text('Mémoriser ce destinataire'),
    ),
    CheckboxListTile(
      contentPadding: EdgeInsets.zero,
      controlAffinity: ListTileControlAffinity.leading,
      value: fragile,
      activeColor: C.primary,
      onChanged: (v) => setState(() => fragile = v ?? false),
      title: const Text('Colis fragile'),
    ),
    Field(
      'Nature du colis (contenu)',
      controller: c['parcel_description'],
      focusNode: descFocus,
      required: true,
      hint: 'Ex. 2 chemises, un dossier',
      action: TextInputAction.done,
      error: fields['parcel_description'],
    ),
    Align(
      alignment: Alignment.centerLeft,
      child: TextButton.icon(onPressed: restrictions, icon: const Icon(Icons.block, size: 18), label: const Text('Voir les objets interdits')),
    ),
  ];

  void _stepPrice(int delta) {
    final cur = int.tryParse(c['price']!.text.replaceAll(RegExp(r'\D'), '')) ?? 0;
    setState(() => c['price']!.text = '${stepPrice(cur < minPrice ? minPrice : cur, delta, minPrice)}');
    _showRest();
  }

  /// Article payé à la livraison : montant encaissé par le livreur auprès du destinataire et remis ensuite au vendeur.
  List<Widget> _articleFields() => [
    _section('Article payé à la livraison'),
    CheckboxListTile(
      key: const Key('article_toggle'),
      contentPadding: EdgeInsets.zero,
      controlAffinity: ListTileControlAffinity.leading,
      value: article,
      activeColor: C.primary,
      onChanged: (v) {
        setState(() => article = v ?? false);
        if (article) _scrollEnd(delay: const Duration(milliseconds: 100));
      },
      title: const Text('Le destinataire paie l’article au livreur'),
      subtitle: const Text('Vente en ligne : le livreur encaisse le prix de l’article et vous le remet.'),
    ),
    if (article) ...[
      Field(
        'Prix de l’article à encaisser',
        key: const Key('article_amount'),
        controller: c['article'],
        required: true,
        keyboard: TextInputType.number,
        hint: 'Ex. 15000 (en F CFA)',
        formatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(9)],
        error: fields['article_xof'],
        onChanged: (_) => setState(() {}),
      ),
      if (_article > 0)
        Alert(
          key: const Key('article_total'),
          'Le destinataire remet au livreur ${Fmt.xof(_article + (pay == 'cash_delivery' ? _price : 0))}'
          '${pay == 'cash_delivery' ? ' (article ${Fmt.xof(_article)} + livraison ${Fmt.xof(_price)})' : ' (prix de l’article)'}. '
          '${cfg?['article_cod']?['help'] ?? ''}',
          tone: Tone.info,
        ),
    ],
  ];

  List<Widget> _step2() {
    // fonctions désactivées depuis le tableau de bord : choix ramenés sur ce qui reste ouvert
    if (!AppConfig.on('immediate', context) && AppConfig.on('scheduled', context)) later = true;
    if (!AppConfig.on('scheduled', context)) later = false;
    if (!gare) {
      const keys = {'cash_pickup': 'pay_pickup', 'cash_delivery': 'pay_delivery'};
      if (keys[pay] != null && !AppConfig.on(keys[pay]!, context)) pay = pay == 'cash_pickup' ? 'cash_delivery' : 'cash_pickup';
    }
    final modes = {for (final m in (cfg!['payment_modes'] as List)) '${m['value']}': m as Map};
    return [
      ..._recap(full: true),
      _section('Votre prix'),
      PriceBox(
        controller: c['price']!,
        onStep: _stepPrice,
        onDone: _showRest,
        error: fields['proposed_price_xof'] ?? (_price > 0 && _price < minPrice ? 'Prix inférieur au minimum.' : null),
        min: minPrice > 0 ? 'Prix minimum : ${Fmt.xof(minPrice)}' : null,
      ),
      if (gare) ...[
        _section('Frais de car pour la compagnie'),
        Field(
          'Montant à remettre au livreur pour la compagnie',
          key: const Key('station_fare'),
          controller: c['station_fare'],
          required: true,
          keyboard: TextInputType.number,
          hint: 'Ex. 3000 (en F CFA)',
          formatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(7)],
          error: fields['station_fare_xof'],
        ),
        Alert(
          'À remettre en espèces au livreur à la collecte : course ${Fmt.xof(_price)} + frais de car ${Fmt.xof(_fare)} = ${Fmt.xof(_price + _fare)}. '
          'Si la compagnie demande un autre montant, le livreur vous appelle et vous confirmez le nouveau montant dans l’application. Aucun frais DoniGo sur les frais de car.',
          tone: Tone.info,
        ),
      ] else ...[
        _section('Paiement en espèces (un seul choix)'),
        if (AppConfig.on('pay_pickup', context)) _payTile('cash_pickup', 'Payer à la collecte', modes['cash_pickup']?['available'] == true),
        if (AppConfig.on('pay_delivery', context)) _payTile('cash_delivery', 'Payer à la livraison', modes['cash_delivery']?['available'] == true),
        if (modes['prepaid']?['available'] == true) _payTile('prepaid', '${modes['prepaid']!['label']}', true),
      ],
      if (fields['payment_mode'] != null) Text(fields['payment_mode']!, style: const TextStyle(color: C.error)),
      if (!gare && cfg?['article_cod']?['available'] == true && AppConfig.on('article_cod', context)) ..._articleFields(),
      _section('Quand ?'),
      if (AppConfig.on('immediate', context) && AppConfig.on('scheduled', context))
        SegmentedButton<bool>(
          segments: const [
            ButtonSegment(value: false, label: Text('Maintenant')),
            ButtonSegment(value: true, label: Text('Programmer')),
          ],
          selected: {later},
          onSelectionChanged: (v) {
            setState(() => later = v.first);
            if (later) _scrollEnd(delay: const Duration(milliseconds: 100));
          },
        ),
      if (later) ...[
        const SizedBox(height: 10),
        Btn(when == null ? 'Choisir la date et l’heure' : 'Collecte le ${Fmt.dt(when!.toIso8601String())}', kind: K.o, icon: Icons.event, onPressed: pickWhen),
        if (fields['scheduled_at'] != null) Text(fields['scheduled_at']!, style: const TextStyle(color: C.error)),
      ],
    ];
  }

  @override
  Widget build(BuildContext context) {
    final title = widget.from != null ? 'Réexpédier' : (gare ? 'Expédition à l’intérieur' : 'Envoyer un colis');
    return PopScope(
      canPop: step == 0,
      onPopInvokedWithResult: (did, _) {
        if (!did) prev();
      },
      child: Scaffold(
        backgroundColor: Colors.white,
        appBar: AppBar(
          backgroundColor: Colors.white,
          surfaceTintColor: Colors.white,
          centerTitle: true,
          title: Text(cfg == null ? title : '$title • ${step + 1}/3', style: const TextStyle(fontWeight: FontWeight.w800)),
          leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: prev),
        ),
        body: cfg == null
            ? (loadErr != null ? ErrorView(loadErr!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
            : PageBody(
                key: ValueKey(step),
                controller: scroll,
                // bouton grisé tant que les champs obligatoires de l'étape ne sont pas remplis
                bottom: switch (step) {
                  0 => Btn('Suivant', onPressed: locating ? null : next),
                  1 => Btn('Suivant', onPressed: step1Ok ? next : null),
                  _ => Btn(later ? 'Réserver un livreur' : 'Chercher un livreur', cfg: later ? 'form_book' : 'form_search', loading: busy, onPressed: step2Ok ? submit : null),
                },
                children: [
                  if (err != null) Alert(err!, tone: Tone.error),
                  ...switch (step) {
                    0 => _step0(),
                    1 => _step1(),
                    _ => _step2(),
                  },
                ],
              ),
      ),
    );
  }
}

/// Partage du téléphone (WhatsApp, SMS de l'appareil…) ; remplaçable dans les tests.
Future<void> Function(ShareParams) shareSheet = (p) => SharePlus.instance.share(p);

/// Message envoyé au destinataire avec le lien de suivi.
String trackShareText(String url, String ref, bool code) => [
  'Votre colis $ref est en route avec DoniGo.',
  'Suivez-le ici : $url',
  if (code) 'Le code de remise est sur cette page : donnez-le au livreur seulement quand vous avez le colis en main.',
].join('\n');

/// Texte joint au reçu partagé avec le destinataire.
String stationShareText(Map st, String ref) => [
  'Colis $ref déposé en gare',
  'Compagnie : ${st['company']}',
  'Destination : ${st['city']}',
  if (st['ticket'] != null) 'N° du reçu : ${st['ticket']}',
  'Présentez ce numéro à la gare d’arrivée pour récupérer le colis.',
].join('\n');

/// Suivi d'une demande : recherche, contre-offres, livreur attribué, code de collecte, étapes.
/// Motifs proposés à l'annulation d'une demande (un toucher remplit le champ ; motif facultatif).
const cancelReasons = ['Plus besoin', 'Attente trop longue', 'Prix trop élevé', 'Erreur dans la demande', 'Changement d’adresse', 'Autre moyen trouvé'];

/// Confirmation d'annulation compacte : motif facultatif, motifs suggérés. Renvoie le motif ('' : aucun), null si « Retour ».
/// Choix du retour après un échec de livraison : 'now' (payant, prix fixé par le livreur) ou 'later' (gratuit, prochain passage).
Future<String?> askReturnMode(BuildContext context) => showDialog<String>(
  context: context,
  builder: (x) => AlertDialog(
    title: const Text('Retour à l’expéditeur'),
    scrollable: true,
    content: Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const Text('Le livreur rapporte le colis à l’adresse de collecte. Cette décision est définitive.'),
        const SizedBox(height: 14),
        Btn('Au prochain passage (gratuit)', key: const Key('return-later'), icon: Icons.schedule, onPressed: () => Navigator.pop(x, 'later')),
        const Padding(
          padding: EdgeInsets.only(top: 4, bottom: 12),
          child: Text('Le livreur le rapporte quand il repasse dans votre zone pour une autre livraison.', style: TextStyle(color: C.muted, fontSize: 12.5)),
        ),
        if (AppConfig.on('return_now')) ...[
          Btn('Maintenant (payant)', key: const Key('return-now'), kind: K.o, icon: Icons.directions_run, onPressed: () => Navigator.pop(x, 'now')),
          const Padding(
            padding: EdgeInsets.only(top: 4),
            child: Text('Le livreur se déplace uniquement pour ce retour : il fixe le prix selon sa position, vous l’acceptez ou non.', style: TextStyle(color: C.muted, fontSize: 12.5)),
          ),
        ],
      ],
    ),
    actions: [TextButton(onPressed: () => Navigator.pop(x), child: const Text('Annuler'))],
  ),
);

Future<String?> askCancelReason(BuildContext context) async {
  final ctl = TextEditingController();
  final ok = await showDialog<bool>(
    context: context,
    builder: (x) => StatefulBuilder(
      builder: (x, set) => AlertDialog(
        key: const Key('cancel-dialog'),
        insetPadding: const EdgeInsets.symmetric(horizontal: 24, vertical: 24),
        titlePadding: const EdgeInsets.fromLTRB(22, 20, 22, 0),
        contentPadding: const EdgeInsets.fromLTRB(22, 12, 22, 0),
        actionsPadding: const EdgeInsets.fromLTRB(14, 8, 14, 12),
        title: const Text('Annuler la demande ?', style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              TextField(
                key: const Key('cancel-reason'),
                controller: ctl,
                maxLength: 200,
                textCapitalization: TextCapitalization.sentences,
                onChanged: (_) => set(() {}),
                decoration: const InputDecoration(labelText: 'Motif (facultatif)', hintText: 'Ex. plus besoin', counterText: '', isDense: true, floatingLabelBehavior: FloatingLabelBehavior.always),
              ),
              const SizedBox(height: 10),
              Wrap(
                spacing: 6,
                runSpacing: 6,
                children: [
                  for (final m in cancelReasons)
                    ChoiceChip(
                      label: Text(m),
                      selected: ctl.text == m,
                      showCheckmark: false,
                      visualDensity: VisualDensity.compact,
                      color: WidgetStatePropertyAll(ctl.text == m ? C.primary : C.primarySoft),
                      side: BorderSide.none,
                      labelStyle: TextStyle(color: ctl.text == m ? Colors.white : C.primary, fontWeight: FontWeight.w600, fontSize: 13),
                      onSelected: (_) => set(() => ctl.text = ctl.text == m ? '' : m),
                    ),
                ],
              ),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Retour')),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: C.error, backgroundBuilder: plainBackground),
            onPressed: () => Navigator.pop(x, true),
            child: const Text('Annuler la demande'),
          ),
        ],
      ),
    ),
  );
  final reason = ctl.text.trim();
  return ok == true ? reason : null;
}

class RequestScreen extends StatefulWidget {
  const RequestScreen({super.key, required this.id});
  final String id;
  @override
  State<RequestScreen> createState() => _RequestScreenState();
}

class _RequestScreenState extends State<RequestScreen> {
  Map? d;
  Object? error;
  GeoConfig? geo;
  Timer? _poll, _tick;
  bool busy = false;
  int? draft; // prix en cours de réglage (− / +) avant « Mettre à jour l'offre »
  final _counterScroll = ScrollController();
  Map<String, int>? drafts; // envoi groupé : prix de chaque colis en cours de réglage
  final Set<String> _gone = {};
  final Map<String, int> _leftMs = {}; // temps d'affichage restant de chaque contre-offre (durée donnée par le serveur, décomptée ici)

  @override
  void initState() {
    super.initState();
    load();
    var n = 0;
    _poll = Timer.periodic(const Duration(seconds: 2), (_) {
      final st = d?['status'];
      final ship = (d?['shipment'] as Map?)?['status'];
      // recherche : toutes les 2 s (contre-offres de 20 s) ; suivi : toutes les 6 s
      if (st == 'searching' || (st == 'matched' && !['DELIVERED', 'CANCELLED', 'RETURNED'].contains(ship) && n++ % 3 == 0)) load();
    });
    _tick = Timer.periodic(const Duration(milliseconds: 250), (_) {
      if (!mounted || _leftMs.isEmpty) return;
      setState(() {
        _leftMs.updateAll((_, v) => v - 250);
        _leftMs.removeWhere((id, v) => v <= 0 && _gone.add(id));
      });
    });
  }

  @override
  void didUpdateWidget(RequestScreen old) {
    super.didUpdateWidget(old);
    if (old.id != widget.id) {
      setState(() => d = null);
      load();
    }
  }

  @override
  void dispose() {
    _poll?.cancel();
    _tick?.cancel();
    _counterScroll.dispose();
    super.dispose();
  }

  /// Contre-offres encore affichées (20 s chacune à partir de leur envoi).
  List<Map> get liveCounters {
    return [
      for (final o in ((d?['counters'] as List?) ?? const []).cast<Map>())
        if ((_leftMs['${o['id']}'] ?? 0) > 0) o,
    ];
  }

  void _syncDeadlines(Map data) {
    final ids = <String>{};
    for (final o in ((data['counters'] as List?) ?? const []).cast<Map>()) {
      final id = '${o['id']}';
      ids.add(id);
      final left = ((o['seconds_left'] as num?)?.toInt() ?? 0) * 1000;
      // première vue : durée fixée ; ensuite seulement raccourcie (jamais rallongée) ; une offre échue ne revient pas
      final cur = _leftMs[id];
      if (cur == null ? !_gone.contains(id) : left < cur) _leftMs[id] = left;
    }
    _leftMs.removeWhere((id, _) => !ids.contains(id));
  }

  Future<void> load() async {
    try {
      final api = context.session.api;
      final r = await api.get('/sender/requests/${widget.id}') as Map;
      geo ??= await GeoConfig.load(api);
      final was = d?['status'], now = (r['data'] as Map)['status'], grp = (r['data'] as Map)['group'] as Map?;
      if (was == 'searching' && now == 'matched' && grp != null && mounted) {
        // envoi groupé attribué : suivi de tous les colis
        _poll?.cancel();
        context.pushReplacement('/groupes/${grp['id']}');
        return;
      }
      if (mounted)
        setState(() {
          d = r['data'] as Map;
          _syncDeadlines(d!);
          error = null;
        });
      if (mounted) _autoTrack();
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  /// Suivi en direct (carte DoniGo, jamais d'application externe).
  Future<void> _openTracking() async {
    final api = context.session.api;
    final g = geo ?? await GeoConfig.load(api);
    if (!mounted) return;
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => LiveTrackingScreen(
          id: widget.id,
          geo: g,
          // discussion avec le livreur depuis la fiche de suivi, quand la demande l'autorise
          onChat: (d?['after_sale'] as Map?)?['chat']?['available'] == true && AppConfig.on('chat') ? () => context.push('/demandes/${widget.id}/messages') : null,
        ),
      ),
    );
    if (mounted) await load();
  }

  /// Dès l'acceptation par un livreur, puis à chaque nouvelle étape (collecte → remise), le suivi s'ouvre seul une fois.
  void _autoTrack() {
    final ship = (d?['shipment'] as Map?)?['status'];
    if (d?['status'] != 'matched' || !liveShipmentStatuses.contains(ship)) return;
    final leg = const {'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'}.contains(ship) ? 'dropoff' : (ship == 'RETURNING' ? 'return' : 'pickup');
    if (!LiveTrackingScreen.autoOpened.add('${widget.id}:$leg')) return;
    if (ModalRoute.of(context)?.isCurrent != true) return;
    WidgetsBinding.instance.addPostFrameCallback((_) => mounted ? _openTracking() : null);
  }

  /// Retour : immédiat (prix fixé par le livreur, à accepter) ou au prochain passage du livreur dans la zone (gratuit).
  List<Widget> _returnInfo(Map? r, String? ship) {
    final now = r?['mode'] == 'now', price = (r?['price_xof'] as num?)?.toInt(), accepted = r?['accepted_at'] != null;
    if (ship == 'RETURNING') return [const Alert('Le livreur rapporte le colis à l’adresse de collecte. Préparez-vous à le récupérer.', tone: Tone.warn)];
    if (!now) {
      return [
        Alert(
          r?['refused_xof'] != null
              ? 'Prix de retour refusé. Le livreur rapportera le colis lors d’un prochain passage dans votre zone, sans frais.'
              : 'Retour au prochain passage : le livreur rapportera le colis lorsqu’il repassera dans votre zone, sans frais.',
          tone: Tone.info,
        ),
      ];
    }
    if (price == null) return [const Alert('Retour immédiat demandé : le livreur va indiquer le prix du déplacement.', tone: Tone.warn)];
    if (accepted) return [Alert('Retour immédiat accepté : ${Fmt.xof(price)} à payer en espèces au livreur à la remise du colis.', tone: Tone.warn)];
    return [
      Box(
        key: const Key('return-price'),
        color: C.warnSoft,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Prix du retour immédiat', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
            const SizedBox(height: 4),
            Text('Le livreur propose ${Fmt.xof(price)} pour rapporter le colis maintenant, payé en espèces à la remise. Si vous refusez, il le rapportera gratuitement lors d’un prochain passage.'),
            const SizedBox(height: 10),
            Btn('Accepter ${Fmt.xof(price)}', icon: Icons.check, loading: busy, onPressed: () => post('/return-price/accept', {}, 'Prix du retour accepté.')),
            const SizedBox(height: 8),
            Btn('Refuser, retour au prochain passage', kind: K.o, onPressed: busy ? null : () => post('/return-price/reject', {}, 'Retour prévu au prochain passage.')),
          ],
        ),
      ),
    ];
  }

  Future<void> post(String path, Map body, String ok) async {
    setState(() => busy = true);
    final r = await act(context, () => context.session.api.post('/sender/requests/${widget.id}$path', body), success: ok);
    if (r is Map && r['data'] is Map && mounted)
      setState(() {
        d = r['data'] as Map;
        _syncDeadlines(d!);
      });
    await load();
    if (mounted) setState(() => busy = false);
  }

  Future<void> raise() async {
    final cur = (d!['proposed_price_xof'] as num).toInt();
    final ctl = TextEditingController(text: '${cur + 500}');
    final v = await showDialog<int>(
      context: context,
      builder: (x) => AlertDialog(
        title: Text(d!['status'] == 'expired' ? 'Relancer la recherche' : 'Augmenter le prix'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text('Prix actuel : ${Fmt.xof(cur)}. Un prix plus élevé attire davantage de livreurs.'),
            const SizedBox(height: 12),
            Field('Nouveau prix (F CFA)', controller: ctl, keyboard: TextInputType.number, formatters: [FilteringTextInputFormatter.digitsOnly]),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x), child: const Text('Annuler')),
          FilledButton(onPressed: () => Navigator.pop(x, int.tryParse(ctl.text)), child: const Text('Valider')),
        ],
      ),
    );
    if (v != null && mounted) await post('/raise', {'price_xof': v}, 'Nouveau prix proposé aux livreurs.');
  }

  Future<void> cancel() async {
    final reason = await askCancelReason(context);
    if (reason != null && mounted) await post('/cancel', {if (reason.isNotEmpty) 'reason': reason}, 'Demande annulée.');
  }

  static LatLng? _pt(Map? m) {
    final la = double.tryParse('${m?['lat']}'), ln = double.tryParse('${m?['lng']}');
    return la == null || ln == null ? null : LatLng(la, ln);
  }

  /// Recherche en cours : carte plein écran, ondes sur la collecte, panneau de suivi en bas.
  Widget _searching(Map d) {
    final search = d['search'] as Map?;
    final counters = liveCounters;
    final from = _pt(d['pickup'] as Map?), to = _pt(d['dropoff'] as Map?);
    final start = DateTime.tryParse('${search?['started_at']}'), end = DateTime.tryParse('${search?['expires_at']}');
    final frac = start == null || end == null || !end.isAfter(start) ? null : (DateTime.now().difference(start).inSeconds / end.difference(start).inSeconds).clamp(0.03, 1.0);
    final dist = from != null && to != null ? crowMeters(from, to) : null;
    final n = (search?['couriers_contacted'] as num?)?.toInt() ?? 0;
    final grp = d['group'] as Map?;
    return Scaffold(
      body: Stack(
        children: [
          Positioned.fill(
            child: geo?.available == true
                ? RouteMap(cfg: geo!, from: from, to: to, radius: 0, controls: false, pulse: true, padding: const EdgeInsets.fromLTRB(60, 110, 60, 420))
                : Container(color: C.primarySoft),
          ),
          Align(
            alignment: Alignment.bottomCenter,
            child: Container(
              constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * .62),
              decoration: const BoxDecoration(
                color: C.surface,
                borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
                boxShadow: [BoxShadow(color: Color(0x26000000), blurRadius: 20, offset: Offset(0, -4))],
              ),
              child: SafeArea(
                top: false,
                child: SingleChildScrollView(
                  padding: const EdgeInsets.fromLTRB(20, 10, 20, 16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Center(
                        child: Container(
                          width: 40,
                          height: 4,
                          decoration: BoxDecoration(color: C.border, borderRadius: BorderRadius.circular(2)),
                        ),
                      ),
                      const SizedBox(height: 16),
                      ClipRRect(
                        borderRadius: BorderRadius.circular(4),
                        child: LinearProgressIndicator(value: frac, minHeight: 6, color: C.primary, backgroundColor: C.primarySoft),
                      ),
                      const SizedBox(height: 16),
                      Row(
                        children: [
                          const Expanded(
                            child: Text('Recherche en cours…', style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
                          ),
                          SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 3, color: C.primary)),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Semantics(
                        liveRegion: true,
                        child: Text(
                          [
                            'Nous contactons les livreurs ${d['vehicle_label'] != null ? '${'${d['vehicle_label']}'.toLowerCase()} ' : ''}à proximité',
                            if (n > 0) '$n contacté${n > 1 ? 's' : ''}',
                            if ((search?['declined'] ?? 0) > 0) '${search!['declined']} refus',
                          ].join(' · '),
                          style: const TextStyle(color: C.muted),
                        ),
                      ),
                      const SizedBox(height: 14),
                      Container(
                        padding: const EdgeInsets.all(14),
                        decoration: BoxDecoration(
                          borderRadius: BorderRadius.circular(14),
                          border: Border.all(color: C.border),
                        ),
                        child: Column(
                          children: [
                            Row(
                              children: [
                                const Icon(Icons.inventory_2_outlined, size: 20, color: C.muted),
                                const SizedBox(width: 10),
                                Expanded(child: Text('Collecte : ${d['pickup']['label']}', maxLines: 1, overflow: TextOverflow.ellipsis)),
                                Text(' · ${Fmt.xof(d['proposed_price_xof'])}', style: const TextStyle(fontWeight: FontWeight.w800)),
                              ],
                            ),
                            const SizedBox(height: 10),
                            if (grp?['searching'] == true)
                              for (final x in ((grp!['dropoffs'] as List?) ?? const []).cast<Map>())
                                Padding(
                                  padding: const EdgeInsets.only(bottom: 6),
                                  child: Row(
                                    children: [
                                      const Icon(Icons.person_pin_outlined, size: 20, color: C.muted),
                                      const SizedBox(width: 10),
                                      Expanded(child: Text('${x['label']}', maxLines: 1, overflow: TextOverflow.ellipsis)),
                                      Text(' · ${Fmt.xof(x['price_xof'])}', style: const TextStyle(color: C.muted, fontSize: 13)),
                                    ],
                                  ),
                                )
                            else
                              Row(
                                children: [
                                  const Icon(Icons.person_pin_outlined, size: 20, color: C.muted),
                                  const SizedBox(width: 10),
                                  Expanded(child: Text('Livraison : ${d['dropoff']['label']}', maxLines: 1, overflow: TextOverflow.ellipsis)),
                                ],
                              ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 8),
                      Text(
                        [
                          if (grp?['searching'] == true) 'Envoi groupé : ${grp!['parcels']} colis, un seul livreur',
                          if (((grp?['cash_pickup_xof'] ?? 0) as num) > 0) 'à la collecte ${Fmt.xof(grp!['cash_pickup_xof'])}',
                          if (((grp?['cash_delivery_xof'] ?? 0) as num) > 0) 'à la livraison ${Fmt.xof(grp!['cash_delivery_xof'])}',
                          if (dist != null && grp?['searching'] != true) 'Distance : ~${_dist(dist)} à vol d’oiseau',
                          if (end != null) 'fin de la recherche à ${Fmt.time(search?['expires_at'])}',
                        ].join(' · '),
                        style: const TextStyle(color: C.muted, fontSize: 13),
                      ),
                      if (d['mode'] == 'scheduled')
                        Padding(
                          padding: const EdgeInsets.only(top: 6),
                          child: Text('Collecte programmée le ${Fmt.dt(d['scheduled_at'])}.', style: const TextStyle(fontWeight: FontWeight.w700)),
                        ),
                      const SizedBox(height: 14),
                      if (AppConfig.on('raise_price', context)) grp?['searching'] == true ? _groupOfferPanel(d, grp!, locked: counters.isNotEmpty) : _offerPanel(d, locked: counters.isNotEmpty),
                      const SizedBox(height: 8),
                      Btn('Annuler la recherche', cfg: 'search_cancel', kind: K.o, onPressed: busy ? null : cancel),
                    ],
                  ),
                ),
              ),
            ),
          ),
          // haut de l'écran, au-dessus de la fiche de recherche : retour + contre-propositions défilables (D49)
          Positioned(
            top: 0,
            left: 0,
            right: 0,
            child: SafeArea(
              bottom: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(8, 8, 8, 0),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      children: [
                        Material(
                          color: Colors.white,
                          shape: const CircleBorder(),
                          elevation: 3,
                          child: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/expedier')),
                        ),
                        if (counters.isNotEmpty) ...[
                          const SizedBox(width: 8),
                          Flexible(
                            child: Container(
                              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                              decoration: BoxDecoration(
                                color: Colors.white,
                                borderRadius: BorderRadius.circular(20),
                                boxShadow: const [BoxShadow(color: Color(0x1A000000), blurRadius: 8)],
                              ),
                              child: Text(
                                'Contre-propositions des livreurs (${counters.length})',
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: const TextStyle(fontWeight: FontWeight.w800),
                              ),
                            ),
                          ),
                        ],
                      ],
                    ),
                    if (counters.isNotEmpty) ...[
                      const SizedBox(height: 8),
                      ConstrainedBox(
                        constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * .6),
                        child: Scrollbar(
                          controller: _counterScroll,
                          thumbVisibility: counters.length > 1,
                          child: SingleChildScrollView(
                            key: const Key('counter-list'),
                            controller: _counterScroll,
                            child: Column(
                              children: [
                                for (final o in counters)
                                  CounterCard(
                                    key: ValueKey(o['id']),
                                    offer: o,
                                    leftMs: _leftMs['${o['id']}'] ?? 0,
                                    busy: busy,
                                    onAccept: () => post('/counters/${o['id']}/accept', {}, 'Proposition acceptée : le livreur arrive.'),
                                    onReject: () => post('/counters/${o['id']}/reject', {}, 'Proposition refusée.'),
                                  ),
                              ],
                            ),
                          ),
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// Envoi groupé : « Votre offre » colis par colis (− / + par pas de 100 F CFA, jamais sous le minimum du colis), envoyée en une fois.
  Widget _groupOfferPanel(Map d, Map grp, {required bool locked}) {
    final rows = ((grp['dropoffs'] as List?) ?? const []).cast<Map>();
    final step = (d['price_step_xof'] as num?)?.toInt() ?? priceStep;
    final cur = {for (final x in rows) '${x['id']}': (x['price_xof'] as num).toInt()};
    final v = {...cur, ...?drafts};
    final total = v.values.fold<int>(0, (a, b) => a + b);
    final changed = rows.any((x) => v['${x['id']}'] != cur['${x['id']}']);
    final canEdit = !locked && !busy;
    return Container(
      key: const Key('group-offer'),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(color: C.primarySoft.withValues(alpha: .45), borderRadius: BorderRadius.circular(16)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              const Expanded(
                child: Text('Votre offre par livraison', style: TextStyle(fontWeight: FontWeight.w800)),
              ),
              if (locked) const Icon(Icons.lock_outline, size: 16, color: C.muted),
            ],
          ),
          const SizedBox(height: 6),
          for (final (i, x) in rows.indexed)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 4),
              child: Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          '${x['commune'] ?? x['label']}',
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(fontWeight: FontWeight.w700),
                        ),
                        Text(
                          Fmt.xof(v['${x['id']}']),
                          key: Key('gprice-$i'),
                          style: TextStyle(fontWeight: FontWeight.w900, fontSize: 16, color: v['${x['id']}'] != cur['${x['id']}'] ? C.primary : C.text),
                        ),
                      ],
                    ),
                  ),
                  PriceStepButton(
                    key: Key('gminus-$i'),
                    add: false,
                    onPressed: () {
                      final p = v['${x['id']}']!, n = stepPrice(p, -step, (x['min_xof'] as num?)?.toInt() ?? 0);
                      return canEdit && n != p ? () => setState(() => drafts = {...v, '${x['id']}': n}) : null;
                    }(),
                  ),
                  const SizedBox(width: 8),
                  PriceStepButton(
                    key: Key('gplus-$i'),
                    add: true,
                    onPressed: canEdit ? () => setState(() => drafts = {...v, '${x['id']}': stepPrice(v['${x['id']}']!, step, (x['min_xof'] as num?)?.toInt() ?? 0)}) : null,
                  ),
                ],
              ),
            ),
          const Divider(),
          Row(
            children: [
              const Expanded(
                child: Text('Total', style: TextStyle(fontWeight: FontWeight.w800)),
              ),
              Text(
                Fmt.xof(total),
                key: const Key('group-offer-total'),
                style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 20),
              ),
            ],
          ),
          if (locked)
            const Padding(
              padding: EdgeInsets.only(top: 6),
              child: Text(
                'Répondez aux propositions ou attendez leur fin pour modifier vos prix.',
                textAlign: TextAlign.center,
                style: TextStyle(color: C.muted, fontSize: 12),
              ),
            ),
          if (!locked && changed) ...[
            const SizedBox(height: 10),
            Btn(
              'Mettre à jour l’offre (${Fmt.xof(total)})',
              key: const Key('group-offer-send'),
              loading: busy,
              onPressed: () async {
                await post('/raise', {'prices': v}, 'Nouveaux prix envoyés aux livreurs.');
                if (mounted) setState(() => drafts = null);
              },
            ),
          ],
        ],
      ),
    );
  }

  /// « Votre offre » : − / + par pas de 100 F CFA, verrouillés tant que des contre-propositions sont affichées.
  Widget _offerPanel(Map d, {required bool locked}) {
    final cur = (d['proposed_price_xof'] as num).toInt();
    final min = (d['min_price_xof'] as num?)?.toInt() ?? 0;
    final step = (d['price_step_xof'] as num?)?.toInt() ?? priceStep;
    final v = draft ?? cur;
    final canEdit = !locked && !busy;
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(color: C.primarySoft.withValues(alpha: .45), borderRadius: BorderRadius.circular(16)),
      child: Column(
        children: [
          Row(
            children: [
              const Text('Votre offre', style: TextStyle(fontWeight: FontWeight.w800)),
              const SizedBox(width: 8),
              const Spacer(),
              if (locked) const Icon(Icons.lock_outline, size: 16, color: C.muted),
              if (locked) const SizedBox(width: 4),
              if (locked)
                const Flexible(
                  child: Text(
                    'Prix verrouillé',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(color: C.muted, fontSize: 12),
                  ),
                ),
            ],
          ),
          const SizedBox(height: 8),
          Row(
            children: [
              PriceStepButton(add: false, onPressed: canEdit && stepPrice(v, -step, min) != v ? () => setState(() => draft = stepPrice(v, -step, min)) : null),
              Expanded(
                child: Semantics(
                  liveRegion: true,
                  child: Text(
                    Fmt.xof(v),
                    textAlign: TextAlign.center,
                    style: const TextStyle(fontSize: 28, fontWeight: FontWeight.w900),
                  ),
                ),
              ),
              PriceStepButton(add: true, onPressed: canEdit ? () => setState(() => draft = stepPrice(v, step, min)) : null),
            ],
          ),
          if (locked)
            const Padding(
              padding: EdgeInsets.only(top: 6),
              child: Text(
                'Répondez aux propositions ou attendez leur fin pour modifier votre prix.',
                textAlign: TextAlign.center,
                style: TextStyle(color: C.muted, fontSize: 12),
              ),
            ),
          if (!locked && v != cur) ...[
            const SizedBox(height: 10),
            Btn(
              'Mettre à jour l’offre (${Fmt.xof(v)})',
              loading: busy,
              onPressed: () async {
                await post('/raise', {'price_xof': v}, 'Nouveau prix envoyé aux livreurs.');
                if (mounted) setState(() => draft = null);
              },
            ),
          ],
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (d != null && d!['status'] == 'searching') return _searching(d!);
    final ref = d == null ? null : '${(d!['shipment'] as Map?)?['reference'] ?? d!['reference']}';
    return Scaffold(
      appBar: AppBar(
        titleSpacing: 0,
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Détails de la livraison', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 17)),
            if (ref != null) Text(ref, style: const TextStyle(color: C.muted, fontSize: 12)),
          ],
        ),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/expedier')),
      ),
      body: d == null
          ? (error != null ? ErrorView(error!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
          : RefreshIndicator(color: C.primary, onRefresh: load, child: _body(d!)),
    );
  }

  static const _pre = ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'];

  /// Étape courante sur 4 (Attribué, Collecté, En route, Livraison) ; 4 = tout terminé.
  static int? _stepIndex(String? ship) => switch (ship) {
    'ASSIGNED' || 'EN_ROUTE_PICKUP' || 'ARRIVED_PICKUP' => 1,
    'COLLECTED' || 'EN_ROUTE_DROPOFF' || 'ARRIVED_DROPOFF' || 'FAILED_ATTEMPT' || 'RESCHEDULED' => 2,
    'DELIVERED' => 4,
    _ => null,
  };

  static IconData _vehIcon(String? v) => switch (v) {
    'bike' => Icons.pedal_bike,
    'moto' => Icons.two_wheeler,
    'car' => Icons.directions_car_outlined,
    'van' => Icons.local_shipping_outlined,
    _ => Icons.directions_walk,
  };

  static String _phone(String? p) {
    final d = (p ?? '').replaceAll(RegExp(r'\D'), '');
    if (d.length != 13 || !d.startsWith('225')) return p ?? '—';
    final n = d.substring(3);
    return '+225 ${[for (var k = 0; k < 10; k += 2) n.substring(k, k + 2)].join(' ')}';
  }

  Widget _card(String? title, List<Widget> children) => Box(
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (title != null) ...[Text(title, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15)), const SizedBox(height: 10)],
        ...children,
      ],
    ),
  );

  Widget _steps(int idx, Color col) {
    const labels = ['Attribué', 'Collecté', 'En route', 'Livraison'];
    Widget line(bool on, bool show) => Expanded(child: Container(height: 3, color: !show ? Colors.transparent : (on ? col : C.border)));
    Widget dot(int i) {
      if (i < idx) {
        return Container(
          width: 22,
          height: 22,
          decoration: BoxDecoration(color: col, shape: BoxShape.circle),
          child: const Icon(Icons.check, size: 14, color: Colors.white),
        );
      }
      if (i == idx) {
        return Container(
          width: 22,
          height: 22,
          alignment: Alignment.center,
          decoration: BoxDecoration(color: col.withValues(alpha: .22), shape: BoxShape.circle),
          child: Container(
            width: 12,
            height: 12,
            decoration: BoxDecoration(color: col, shape: BoxShape.circle),
          ),
        );
      }
      return Container(
        width: 16,
        height: 16,
        margin: const EdgeInsets.all(3),
        decoration: const BoxDecoration(color: C.border, shape: BoxShape.circle),
      );
    }

    return Semantics(
      label: idx >= 4 ? 'Toutes les étapes terminées' : 'Étape en cours : ${labels[idx]}',
      child: ExcludeSemantics(
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            for (var i = 0; i < 4; i++)
              Expanded(
                child: Column(
                  children: [
                    Row(children: [line(i <= idx, i > 0), dot(i), line(i < idx, i < 3)]),
                    const SizedBox(height: 6),
                    Text(
                      labels[i],
                      textAlign: TextAlign.center,
                      style: TextStyle(fontSize: 11, color: i == idx || (idx >= 4 && i == 3) ? col : C.muted, fontWeight: i == idx || (idx >= 4 && i == 3) ? FontWeight.w700 : FontWeight.w500),
                    ),
                  ],
                ),
              ),
          ],
        ),
      ),
    );
  }

  Widget _statusCard(Map d, Map? s) {
    final ship = s?['status'] as String?;
    final done = ship == 'DELIVERED';
    final idx = _stepIndex(ship);
    final col = done ? C.success : C.primary;
    final rs = _reqStatus[d['status']];
    final route = '${d['pickup']['commune']} → ${d['dropoff']['commune']}';
    return _card(null, [
      if (done) ...[
        Row(
          children: [
            Container(
              width: 44,
              height: 44,
              decoration: const BoxDecoration(color: C.successSoft, shape: BoxShape.circle),
              child: const Icon(Icons.check_circle, color: C.success, size: 28),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(d['station'] != null ? 'Colis déposé en gare' : 'Livraison terminée', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                  Text(d['station'] != null ? 'Reçu de la compagnie disponible ci-dessous.' : 'Votre colis a été livré avec succès.', style: const TextStyle(color: C.muted, fontSize: 13)),
                ],
              ),
            ),
          ],
        ),
        const Divider(height: 24),
        Row(
          children: [
            const Icon(Icons.swap_horiz, size: 18, color: C.muted),
            const SizedBox(width: 8),
            Expanded(
              child: Text(route, style: const TextStyle(fontWeight: FontWeight.w700)),
            ),
            Pill(d['station'] != null ? 'Déposé en gare' : 'Livré', tone: Tone.success),
          ],
        ),
        if (s?['delivered_at'] != null)
          Padding(
            padding: const EdgeInsets.only(top: 4, left: 26),
            child: Text(Fmt.dt(s!['delivered_at']), style: const TextStyle(color: C.muted, fontSize: 12)),
          ),
      ] else ...[
        const Text('Statut de la livraison', style: TextStyle(color: C.muted, fontSize: 13)),
        const SizedBox(height: 2),
        Text(route, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
        const SizedBox(height: 6),
        if (s != null) Pill(_shipStatus[ship] ?? '$ship', tone: shipmentTone('$ship')) else if (rs != null) Pill(rs.$1, tone: rs.$2),
      ],
      if (idx != null) ...[const SizedBox(height: 16), _steps(idx, col)],
    ]);
  }

  Widget _softBtn(String label, IconData icon, VoidCallback onPressed) => SizedBox(
    width: double.infinity,
    child: TextButton.icon(
      onPressed: onPressed,
      icon: Icon(icon, size: 18),
      label: Text(label, style: const TextStyle(fontWeight: FontWeight.w600)),
      style: TextButton.styleFrom(
        backgroundColor: C.primarySoft,
        foregroundColor: C.primaryDark,
        minimumSize: const Size(44, 44),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(10),
          side: BorderSide(color: C.primary.withValues(alpha: .25)),
        ),
      ),
    ),
  );

  Widget _courierCard(Map d, Map courier, Map? s, Map? after) {
    final unread = ((after?['chat']?['unread'] ?? 0) as num).toInt();
    final chat = (after?['chat']?['available'] == true || unread > 0) && AppConfig.on('chat', context);
    final done = s?['status'] == 'DELIVERED';
    final review = after?['can_review'] == true && done && AppConfig.on('reviews', context);
    final rating = courier['rating'] as num?;
    final pos = courier['position'] as Map?;
    final call = courier['phone'] != null && !done && AppConfig.shown('courier_call', context);
    return _card('Votre livreur', [
      Row(
        children: [
          CircleAvatar(
            radius: 22,
            backgroundColor: C.bg,
            child: Icon(Icons.person_outline, color: C.muted),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('${courier['name']}', style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700)),
                Row(
                  children: [
                    VehicleImage(courier['vehicle'] as String?, size: 20),
                    const SizedBox(width: 4),
                    Text('${_veh[courier['vehicle']] ?? courier['vehicle'] ?? ''}', style: const TextStyle(color: C.muted)),
                  ],
                ),
              ],
            ),
          ),
          if (rating != null)
            Semantics(
              label: 'Note ${rating.toStringAsFixed(1)} sur 5',
              child: ExcludeSemantics(
                child: Row(
                  children: [
                    const Icon(Icons.star_rounded, color: Color(0xFFF5B301), size: 20),
                    Text('${rating.toStringAsFixed(1).replaceAll('.', ',')}/5', style: const TextStyle(fontWeight: FontWeight.w700)),
                  ],
                ),
              ),
            ),
        ],
      ),
      if (courier['distance_to_pickup_m'] != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text('À ${_dist(courier['distance_to_pickup_m'])} du point de collecte')),
      if (pos != null && !done)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Row(
            children: [
              const Icon(Icons.schedule, size: 14, color: C.muted),
              const SizedBox(width: 4),
              Text('Position mise à jour à ${Fmt.time(pos['recorded_at'])}', style: const TextStyle(color: C.muted, fontSize: 12)),
            ],
          ),
        ),
      if (after?['review'] != null)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Text(
            'Votre note : ${'★' * (after!['review']['rating'] as num).toInt()}${after['review']['comment'] != null ? ' · ${after['review']['comment']}' : ''}',
            style: const TextStyle(color: C.muted),
          ),
        ),
      if (call || review || chat) ...[
        const SizedBox(height: 12),
        Row(
          children: [
            if (review)
              Expanded(
                child: Btn(
                  'Noter le livreur',
                  icon: Icons.star_outline,
                  small: true,
                  onPressed: () async {
                    await context.push('/demandes/${widget.id}/avis');
                    await load();
                  },
                ),
              )
            else if (call)
              Expanded(
                child: Btn('Appeler', cfg: 'courier_call', icon: Icons.call_outlined, small: true, onPressed: () => _open(context, 'tel:${courier['phone']}')),
              ),
            if ((review || call) && chat) const SizedBox(width: 10),
            if (chat)
              Expanded(
                child: Badge(
                  isLabelVisible: unread > 0,
                  label: Text('$unread'),
                  child: Btn(
                    'Message',
                    icon: Icons.chat_bubble_outline,
                    kind: K.o,
                    small: true,
                    onPressed: () async {
                      await context.push('/demandes/${widget.id}/messages');
                      await load();
                    },
                  ),
                ),
              ),
          ],
        ),
      ],
      if (liveShipmentStatuses.contains(s?['status'])) ...[const SizedBox(height: 10), _softBtn('Suivre le livreur sur la carte', Icons.map_outlined, _openTracking)],
    ]);
  }

  Widget _stop(bool from, String caption, String text) => IntrinsicHeight(
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SizedBox(
          width: 24,
          child: Column(
            children: [
              Icon(from ? Icons.radio_button_checked : Icons.location_on, size: 18, color: from ? C.primary : C.success),
              if (from)
                Expanded(
                  child: Container(width: 2, margin: const EdgeInsets.symmetric(vertical: 3), color: C.border),
                ),
            ],
          ),
        ),
        const SizedBox(width: 8),
        Expanded(
          child: Padding(
            padding: EdgeInsets.only(bottom: from ? 14 : 0),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(caption, style: const TextStyle(color: C.muted, fontSize: 12)),
                Text(text, style: const TextStyle(fontWeight: FontWeight.w600)),
              ],
            ),
          ),
        ),
      ],
    ),
  );

  Widget _rows(List<(IconData, String, Object)> rows) => Column(
    children: [
      for (var i = 0; i < rows.length; i++) ...[
        if (i > 0) const Divider(height: 1),
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 10),
          child: Row(
            children: [
              Icon(rows[i].$1, size: 18, color: C.muted),
              const SizedBox(width: 10),
              Flexible(
                child: Text(rows[i].$2, style: const TextStyle(color: C.muted)),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Align(
                  alignment: Alignment.centerRight,
                  child: rows[i].$3 is Widget
                      ? rows[i].$3 as Widget
                      : Text(
                          '${rows[i].$3}',
                          textAlign: TextAlign.right,
                          style: const TextStyle(fontWeight: FontWeight.w600),
                        ),
                ),
              ),
            ],
          ),
        ),
      ],
    ],
  );

  Widget _timeline(Map s) {
    final ev = ((s['events'] as List?) ?? []).reversed.toList();
    final done = s['status'] == 'DELIVERED';
    if (ev.isEmpty) return const SizedBox.shrink();
    return _card(done ? 'Historique de livraison' : 'Suivi de la livraison', [
      for (var i = 0; i < ev.length; i++)
        IntrinsicHeight(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              SizedBox(
                width: 24,
                child: Column(
                  children: [
                    if (i == 0 && !done)
                      Container(
                        width: 18,
                        height: 18,
                        alignment: Alignment.center,
                        decoration: BoxDecoration(color: C.primary.withValues(alpha: .22), shape: BoxShape.circle),
                        child: Container(
                          width: 9,
                          height: 9,
                          decoration: BoxDecoration(color: C.primary, shape: BoxShape.circle),
                        ),
                      )
                    else
                      Container(
                        width: 18,
                        height: 18,
                        decoration: BoxDecoration(color: i == 0 ? C.success : C.primary, shape: BoxShape.circle),
                        child: const Icon(Icons.check, size: 12, color: Colors.white),
                      ),
                    if (i < ev.length - 1) Expanded(child: Container(width: 2, color: C.primary.withValues(alpha: .5))),
                  ],
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Padding(
                  padding: EdgeInsets.only(bottom: i < ev.length - 1 ? 14 : 0),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(_shipStatus[ev[i]['to_status']] ?? _eventFr[ev[i]['type']] ?? '${ev[i]['to_status'] ?? ev[i]['type']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                      Text([Fmt.dt(ev[i]['occurred_at']), if (ev[i]['note'] != null) '${ev[i]['note']}'].join(' · '), style: const TextStyle(color: C.muted, fontSize: 12)),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
    ]);
  }

  Widget _link(IconData icon, String label, VoidCallback onTap) => InkWell(
    onTap: onTap,
    child: Padding(
      padding: const EdgeInsets.symmetric(vertical: 12),
      child: Row(
        children: [
          Icon(icon, size: 20, color: C.primary),
          const SizedBox(width: 12),
          Expanded(child: Text(label)),
          const Icon(Icons.chevron_right, color: C.muted),
        ],
      ),
    ),
  );

  /// Photo du colis prise par le livreur à la collecte (appareil photo uniquement).
  List<Widget> _pickupPhoto(Map after) {
    final p = ((after['proofs'] as List?) ?? const []).where((p) => p['has_file'] == true && p['stage'] == 'pickup').toList();
    if (p.isEmpty) return const [];
    return [
      _card(null, [
        const Row(
          children: [
            Icon(Icons.inventory_2_outlined, size: 18),
            SizedBox(width: 8),
            Text('Photo du colis à la collecte', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
          ],
        ),
        const SizedBox(height: 10),
        AuthImage('/sender/requests/${widget.id}/proofs/${p.last['id']}', label: 'Photo du colis à la collecte', height: 170),
      ]),
    ];
  }

  /// Enregistre la photo du reçu de la compagnie sur le téléphone.
  Future<void> _downloadReceipt(String ref, Map proof) async {
    final f = await act(context, () => context.session.api.download('/sender/requests/${widget.id}/proofs/${proof['id']}'));
    if (f == null || !mounted) return;
    final name = f.mime.contains('png') ? 'recu-$ref.png' : 'recu-$ref.jpg';
    try {
      if (await saveToDevice(f.bytes, name, f.mime) && mounted) toast(context, 'Reçu enregistré sur le téléphone.');
    } catch (_) {
      if (mounted) toast(context, 'Enregistrement impossible. Réessayez.', error: true);
    }
  }

  /// Lien de suivi du destinataire (créé au premier partage) envoyé par WhatsApp, SMS…
  Future<void> _shareTracking(Map d, String ref) async {
    var url = d['track_url'] as String?;
    if (url == null) {
      setState(() => busy = true);
      try {
        url = ((await context.session.api.post('/sender/requests/${widget.id}/share') as Map)['data'] as Map)['url'] as String?;
      } catch (e) {
        if (mounted) toast(context, '$e', error: true);
      } finally {
        if (mounted) setState(() => busy = false);
      }
      if (url == null || !mounted) return;
      setState(() => this.d = {...d, 'track_url': url});
    }
    try {
      await shareSheet(ShareParams(text: trackShareText(url, ref, d['delivery_code'] != null), subject: 'Suivi du colis $ref'));
    } catch (_) {
      if (mounted) toast(context, 'Partage impossible. Réessayez.', error: true);
    }
  }

  Future<void> _revokeTracking() async {
    final ok = await confirm(context, title: 'Désactiver le lien ?', body: 'La personne qui a reçu le lien ne pourra plus suivre le colis. Un nouveau partage créera un autre lien.', ok: 'Désactiver');
    if (!ok || !mounted) return;
    final r = await act(context, () => context.session.api.delete('/sender/requests/${widget.id}/share'));
    if (r == null || !mounted) return;
    toast(context, 'Lien désactivé.');
    load();
  }

  /// Envoi en gare : compagnie, frais de car, nouveau montant à confirmer, reçu de la compagnie après dépôt.
  Future<void> _shareReceipt(Map st, String ref, Map? proof) async {
    try {
      final files = <XFile>[];
      if (proof != null) {
        final f = await context.session.api.download('/sender/requests/${widget.id}/proofs/${proof['id']}');
        files.add(XFile.fromData(f.bytes, mimeType: f.mime));
      }
      final name = (files.isNotEmpty && (files.first.mimeType ?? '').contains('png')) ? 'recu-$ref.png' : 'recu-$ref.jpg';
      await shareSheet(ShareParams(text: stationShareText(st, ref), files: files.isEmpty ? null : files, fileNameOverrides: files.isEmpty ? null : [name], subject: 'Reçu $ref'));
    } catch (_) {
      if (mounted) toast(context, 'Partage impossible. Réessayez.', error: true);
    }
  }

  Widget _stationCard(Map st, String? ship, Map? after, String ref) {
    final pending = st['pending'] as Map?;
    final receipt = ((after?['proofs'] as List?) ?? const []).cast<Map>().where((p) => p['type'] == 'station_receipt' && p['has_file'] == true).toList();
    final extra = (st['extra_due_xof'] as num?)?.toInt() ?? 0, change = (st['change_due_xof'] as num?)?.toInt() ?? 0;
    return _card(null, [
      Row(
        children: [
          Icon(Icons.directions_bus_outlined, size: 20, color: C.primary),
          const SizedBox(width: 8),
          Expanded(
            child: Text(st['deposited_at'] != null ? 'Colis déposé en gare' : 'Envoi en gare', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
          ),
          if (st['picked_up_at'] != null) const Pill('Récupéré', tone: Tone.success) else if (st['deposited_at'] != null) const Pill('Déposé', tone: Tone.success),
        ],
      ),
      const SizedBox(height: 8),
      _rows([
        (Icons.business_outlined, 'Compagnie', '${st['company']}'),
        (Icons.place_outlined, 'Ville de destination', '${st['city']}'),
        (Icons.payments_outlined, 'Frais de car', Fmt.xof(st['fare_xof'])),
        if (st['ticket'] != null) (Icons.confirmation_number_outlined, 'N° de reçu', '${st['ticket']}'),
        if (st['paid_xof'] != null) (Icons.check_circle_outline, 'Payé à la compagnie', Fmt.xof(st['paid_xof'])),
      ]),
      if (pending != null) ...[
        const SizedBox(height: 10),
        Alert('La compagnie demande ${Fmt.xof(pending['amount_xof'])} au lieu de ${Fmt.xof(st['fare_xof'])}. Confirmez le nouveau montant convenu avec le livreur.', tone: Tone.warn),
        Row(
          children: [
            Expanded(
              child: Btn('Refuser', key: const Key('fare-reject'), kind: K.o, onPressed: busy ? null : () => post('/station-fare/reject', {}, 'Nouveau montant refusé.')),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Btn('Confirmer', key: const Key('fare-accept'), loading: busy, onPressed: () => post('/station-fare/accept', {}, 'Nouveau montant confirmé.')),
            ),
          ],
        ),
      ],
      if (pending == null && extra > 0 && st['deposited_at'] == null)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Alert('Envoyez au livreur le complément de ${Fmt.xof(extra)}.', tone: Tone.info),
        ),
      if (change > 0)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Alert('Monnaie à vous rendre par le livreur : ${Fmt.xof(change)}.', tone: Tone.info),
        ),
      for (final p in receipt) ...[
        const SizedBox(height: 10),
        const Text('Reçu de la compagnie', style: TextStyle(fontWeight: FontWeight.w700)),
        const SizedBox(height: 6),
        AuthImage('/sender/requests/${widget.id}/proofs/${p['id']}', label: 'Reçu de la compagnie', height: 220),
      ],
      if (ship == 'DELIVERED' && receipt.isEmpty) const Text('Reçu en cours de chargement.', style: TextStyle(color: C.muted)),
      if (st['deposited_at'] != null) ...[
        const SizedBox(height: 12),
        if (AppConfig.on('receipt_share', context)) ...[
          Btn('Partager le reçu', key: const Key('share-receipt'), icon: Icons.share_outlined, onPressed: () => _shareReceipt(st, ref, receipt.isEmpty ? null : receipt.first)),
          if (receipt.isNotEmpty) ...[
            const SizedBox(height: 8),
            Btn('Télécharger le reçu', key: const Key('download-receipt'), kind: K.o, icon: Icons.download_outlined, onPressed: () => _downloadReceipt(ref, receipt.first)),
          ],
          const Padding(
            padding: EdgeInsets.only(top: 4),
            child: Text('Envoyez la photo et le numéro du reçu au destinataire (WhatsApp ou autre).', style: TextStyle(color: C.muted, fontSize: 12)),
          ),
        ],
        const SizedBox(height: 8),
        if (st['picked_up_at'] == null)
          Btn(
            'Colis récupéré par le destinataire',
            key: const Key('picked-up'),
            kind: K.o,
            icon: Icons.task_alt,
            loading: busy,
            onPressed: () async {
              if (await ask(context, 'Colis récupéré ?', 'Confirmez que le destinataire a récupéré le colis à la gare de ${st['city']}.', ok: 'Confirmer')) {
                if (mounted) await post('/station-picked-up', {}, 'Récupération enregistrée.');
              }
            },
          )
        else
          Text(
            'Récupéré par le destinataire le ${Fmt.dt(st['picked_up_at'])}.',
            style: const TextStyle(color: C.success, fontWeight: FontWeight.w600),
          ),
      ],
    ]);
  }

  /// Article payé à la livraison : montant total remis par le destinataire, puis somme de l'article remise par le livreur au vendeur.
  Widget _articleCard(Map a) {
    final st = '${a['status']}';
    final amt = a['collected_xof'] ?? a['article_xof'];
    const label = {
      'expected': ('À encaisser à la livraison', Tone.info),
      'collected': ('Encaissée par le livreur, à vous remettre', Tone.warn),
      'handed': ('Remise par le livreur : confirmez la réception', Tone.warn),
      'remitted': ('Reçue', Tone.success),
      'cancelled': ('Sans objet : colis non livré', Tone.neutral),
    };
    final (text, tone) = label[st] ?? (st, Tone.neutral);
    return _card('Article payé à la livraison', [
      Text(
        Fmt.xof(a['article_xof']),
        key: const Key('article_amount_view'),
        style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
      ),
      const Text('Prix de l’article', style: TextStyle(color: C.muted, fontSize: 12)),
      const SizedBox(height: 8),
      Pill(text, tone: tone),
      const Divider(height: 20),
      if (st == 'expected')
        Text(
          'Le destinataire remet au livreur ${Fmt.xof(a['total_xof'])}'
          '${((a['delivery_fee_xof'] ?? 0) as num) > 0 ? ' (article ${Fmt.xof(a['article_xof'])} + livraison ${Fmt.xof(a['delivery_fee_xof'])})' : ''}.',
          key: const Key('article_total_view'),
        ),
      if (a['collected_at'] != null) Text('Encaissé : ${Fmt.xof(a['collected_xof'])} le ${Fmt.dt(a['collected_at'])}.'),
      if (a['disputed_at'] != null && st == 'collected') const Text('Vous avez signalé ne pas avoir reçu la somme : le livreur doit vous la remettre.', style: TextStyle(color: C.error)),
      if (st == 'handed') ...[
        Text('Le livreur indique vous avoir remis ${Fmt.xof(amt)} ${a['handed_method'] == 'mobile_money' ? 'par mobile money' : 'en espèces'} le ${Fmt.dt(a['handed_at'])}.'),
        const SizedBox(height: 10),
        Btn(
          'J’ai reçu ${Fmt.xof(amt)}',
          key: const Key('article_received'),
          icon: Icons.check_circle_outline,
          loading: busy,
          onPressed: () => post('/article-received', {'received': true}, 'Réception confirmée.'),
        ),
        const SizedBox(height: 8),
        Btn(
          'Je n’ai rien reçu',
          key: const Key('article_not_received'),
          kind: K.o,
          loading: busy,
          onPressed: () async {
            if (await ask(context, 'Somme non reçue ?', 'Le livreur sera prévenu qu’il doit encore vous remettre ${Fmt.xof(amt)}.', ok: 'Signaler')) {
              if (mounted) await post('/article-received', {'received': false}, 'Signalement envoyé au livreur.');
            }
          },
        ),
      ],
      if (st == 'collected')
        Btn(
          'J’ai reçu ${Fmt.xof(amt)}',
          key: const Key('article_received'),
          kind: K.o,
          icon: Icons.check_circle_outline,
          loading: busy,
          onPressed: () async {
            if (await ask(context, 'Somme reçue ?', 'Confirmez avoir reçu ${Fmt.xof(amt)} du livreur.', ok: 'Confirmer')) {
              if (mounted) await post('/article-received', {'received': true}, 'Réception confirmée.');
            }
          },
        ),
      if (st == 'remitted' && a['received_at'] != null)
        Text(
          'Réception confirmée le ${Fmt.dt(a['received_at'])}.',
          style: const TextStyle(color: C.success, fontWeight: FontWeight.w600),
        ),
    ]);
  }

  Widget _proofCard(Map d, Map s, Map after) {
    final proofs = (after['proofs'] as List).where((p) => p['has_file'] == true && p['stage'] == 'delivery').toList();
    return _card(null, [
      const Row(
        children: [
          Icon(Icons.photo_camera_outlined, size: 18),
          SizedBox(width: 8),
          Text('Preuve de remise', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
        ],
      ),
      Padding(
        padding: const EdgeInsets.only(top: 2, left: 26),
        child: Text('Colis livré le ${Fmt.dt(s['delivered_at'])}${d['dropoff']['recipient'] != null ? ' à ${d['dropoff']['recipient']}' : ''}', style: const TextStyle(color: C.muted, fontSize: 12)),
      ),
      if ((after['proofs'] as List).any((p) => p['type'] == 'otp'))
        const Padding(
          padding: EdgeInsets.only(top: 4, left: 26),
          child: Text('Code de remise validé.', style: TextStyle(color: C.success, fontSize: 12)),
        ),
      const SizedBox(height: 10),
      if (proofs.isEmpty) const Text('Aucune photo disponible.', style: TextStyle(color: C.muted)),
      for (final p in proofs) ...[AuthImage('/sender/requests/${widget.id}/proofs/${p['id']}', label: 'Photo de remise', height: 170), const SizedBox(height: 8)],
      if (proofs.isNotEmpty)
        Center(
          child: OutlinedButton(
            onPressed: () => showDialog(
              context: context,
              builder: (x) => Dialog(
                insetPadding: const EdgeInsets.all(12),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Padding(
                      padding: const EdgeInsets.all(8),
                      child: AuthImage('/sender/requests/${widget.id}/proofs/${proofs.first['id']}', label: 'Photo de remise', height: MediaQuery.sizeOf(context).height * .6),
                    ),
                    TextButton(onPressed: () => Navigator.pop(x), child: const Text('Fermer')),
                  ],
                ),
              ),
            ),
            style: OutlinedButton.styleFrom(
              foregroundColor: C.text,
              side: const BorderSide(color: C.border),
              visualDensity: VisualDensity.compact,
            ),
            child: const Text('Voir la preuve de remise'),
          ),
        ),
    ]);
  }

  Widget _body(Map d) {
    final st = d['status'];
    final s = d['shipment'] as Map?;
    final ship = s?['status'] as String?;
    final courier = d['courier'] as Map?;
    final after = d['after_sale'] as Map?;
    final canCancel = st == 'expired' || (st == 'matched' && _pre.contains(ship));
    final canResend = ['cancelled', 'expired'].contains(st) || ['DELIVERED', 'RETURNED', 'CANCELLED'].contains(ship);
    final ref = '${s?['reference'] ?? d['reference']}';
    final paid = s?['payment_status'] == 'paid';
    return PageBody(
      bottom: canCancel
          ? Row(
              children: [
                if (st != 'matched' && AppConfig.on('raise_price', context))
                  Expanded(
                    child: Btn('Relancer', loading: busy, onPressed: raise),
                  ),
                if (st != 'matched' && AppConfig.on('raise_price', context)) const SizedBox(width: 10),
                Expanded(
                  child: Btn('Annuler', kind: K.o, onPressed: busy ? null : cancel),
                ),
              ],
            )
          : canResend
          ? Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Btn('Réexpédier', cfg: 'resend', icon: Icons.replay, onPressed: () => context.push('/demandes/nouvelle?depuis=${widget.id}')),
                const SizedBox(height: 4),
                const Text('Créer une nouvelle demande à partir de cette livraison.', style: TextStyle(color: C.muted, fontSize: 12)),
              ],
            )
          : null,
      children: [
        if (error != null) Alert('$error', tone: Tone.warn),
        _statusCard(d, s),
        if (d['mode'] == 'scheduled' && ship == null) Alert('Collecte programmée le ${Fmt.dt(d['scheduled_at'])}.'),
        if (st == 'expired') const Alert('Aucun livreur n’a accepté à ce prix. Relancez avec un prix plus élevé ou réessayez plus tard.', tone: Tone.warn),
        if (st == 'cancelled') Alert('Demande annulée${d['cancel_reason'] != null ? ' : ${d['cancel_reason']}' : ''}.', tone: Tone.error),
        if (s != null && s['pickup_code'] != null)
          Box(
            color: C.primarySoft,
            child: Column(
              children: [
                Text('Code de collecte à donner au livreur', style: TextStyle(color: C.plum)),
                const SizedBox(height: 6),
                CopyCode('${s['pickup_code']}', size: 32, what: 'Code de collecte'),
                const Text('Ne le communiquez qu’au livreur venu récupérer le colis.', style: TextStyle(color: C.muted, fontSize: 12)),
              ],
            ),
          ),
        if (d['group'] is Map)
          Box(
            key: const Key('group-link'),
            color: C.primarySoft,
            onTap: () => context.push('/groupes/${d['group']['id']}'),
            child: Row(
              children: [
                Icon(Icons.layers_outlined, color: C.primary),
                const SizedBox(width: 10),
                Expanded(
                  child: Text('Colis ${d['group']['position']}/${d['group']['count']} de l’envoi groupé ${d['group']['reference']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                ),
                const Icon(Icons.chevron_right, color: C.muted),
              ],
            ),
          ),
        if (AppConfig.on('track_link', context) && !['cancelled', 'expired'].contains(st) && !['DELIVERED', 'RETURNED', 'CANCELLED'].contains(ship))
          Box(
            key: const Key('track-link'),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Icon(Icons.link, color: C.primary),
                    const SizedBox(width: 8),
                    const Expanded(
                      child: Text('Suivi pour le destinataire', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                    ),
                  ],
                ),
                const SizedBox(height: 4),
                Text(
                  d['delivery_code'] != null
                      ? 'Envoyez-lui un lien : il voit où en est le colis, le temps restant et le code de remise, sans application.'
                      : 'Envoyez-lui un lien : il voit où en est le colis et le temps restant, sans application.',
                  style: const TextStyle(color: C.muted, fontSize: 13),
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: Btn(key: const Key('track-share'), 'Partager le suivi', icon: Icons.share_outlined, loading: busy, onPressed: () => _shareTracking(d, ref)),
                    ),
                    if (d['track_url'] != null) ...[const SizedBox(width: 8), TextButton(key: const Key('track-revoke'), onPressed: busy ? null : _revokeTracking, child: const Text('Désactiver'))],
                  ],
                ),
              ],
            ),
          ),
        if (d['delivery_code'] != null)
          Box(
            color: C.infoSoft,
            child: Column(
              children: [
                Text('Code de remise à transmettre au destinataire', style: TextStyle(color: C.plum)),
                const SizedBox(height: 6),
                CopyCode('${d['delivery_code']}', size: 28, what: 'Code de remise'),
                const Text('Le livreur ne le connaît pas : le destinataire le lui donne à la remise.', style: TextStyle(color: C.muted, fontSize: 12)),
              ],
            ),
          ),
        if (after != null && after['failed_attempt'] != null)
          Box(
            color: C.warnSoft,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Row(
                  children: [
                    Icon(Icons.report_problem_outlined, color: C.warn),
                    SizedBox(width: 8),
                    Text('Livraison impossible', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                  ],
                ),
                const SizedBox(height: 4),
                Text('Motif : ${after['failed_attempt']['reason'] ?? 'non précisé'} · ${Fmt.dt(after['failed_attempt']['at'])}'),
                const Text('Choisissez la suite : nouvelle tentative avec le même livreur, ou retour du colis à l’adresse de collecte.'),
                const SizedBox(height: 10),
                Btn(
                  'Programmer une nouvelle tentative',
                  icon: Icons.event_repeat,
                  onPressed: () async {
                    await context.push('/demandes/${widget.id}/relivraison');
                    await load();
                  },
                ),
                const SizedBox(height: 8),
                Btn(
                  'Demander le retour',
                  kind: K.o,
                  icon: Icons.undo,
                  loading: busy,
                  onPressed: () async {
                    final mode = await askReturnMode(context);
                    if (mode != null && mounted) await post('/attempt', {'decision': 'return', 'return_mode': mode}, 'Retour demandé au livreur.');
                  },
                ),
              ],
            ),
          ),
        if (ship == 'RESCHEDULED') Alert('Nouvelle tentative prévue le ${Fmt.dt(s!['due_at'])}.', tone: Tone.info),
        if (['RETURN_PENDING', 'RETURNING'].contains(ship)) ..._returnInfo(after?['return'] as Map?, ship),
        if (ship == 'RETURNED') const Alert('Colis rapporté à l’adresse de collecte.', tone: Tone.neutral),
        if (d['station'] != null) _stationCard(d['station'] as Map, ship, after, '${s?['reference'] ?? d['reference']}'),
        if (after != null && ship == 'DELIVERED' && d['station'] == null) _proofCard(d, s!, after),
        if (after != null) ..._pickupPhoto(after),
        if (after != null && ship == 'RETURNED')
          for (final p in (after['proofs'] as List).where((p) => p['has_file'] == true && p['stage'] == 'return'))
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: AuthImage('/sender/requests/${widget.id}/proofs/${p['id']}', label: 'Photo du retour'),
            ),
        if (courier != null) _courierCard(d, courier, s, after),
        if (d['article'] != null) _articleCard(d['article'] as Map),
        _card('Itinéraire de livraison', [
          _stop(true, 'Adresse de collecte', [d['pickup']['label'], d['pickup']['commune']].where((x) => x != null && '$x'.isNotEmpty).join(', ')),
          _stop(false, 'Adresse de livraison', [d['dropoff']['label'], d['dropoff']['commune']].where((x) => x != null && '$x'.isNotEmpty).join(', ')),
        ]),
        _card('Informations du colis', [
          _rows([
            (Icons.person_outline, 'Destinataire', [if (d['dropoff']['recipient'] != null) d['dropoff']['recipient'], _phone(d['dropoff']['phone'] as String?)].join('\n')),
            (
              Icons.storefront_outlined,
              'Remis par',
              [if (d['pickup']['contact'] != null) d['pickup']['contact'], if (d['pickup']['phone'] != null) _phone(d['pickup']['phone'] as String?)].join('\n'),
            ),
            if (d['vehicle_label'] != null) (_vehIcon(d['vehicle_type'] as String?), 'Véhicule', '${d['vehicle_label']}'),
            (Icons.inventory_2_outlined, 'Colis', [d['content']?['category_label'], d['parcel']['description'], if (d['parcel']['fragile'] == true) 'fragile'].where((x) => x != null).join(' · ')),
            if (d['content']?['declared_value_xof'] != null) (Icons.shield_outlined, 'Valeur déclarée', Fmt.xof(d['content']['declared_value_xof'])),
            (Icons.tag, 'Référence', ref),
          ]),
        ]),
        _card('Détails du paiement', [
          Text(Fmt.xof(d['agreed_price_xof'] ?? d['proposed_price_xof']), style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
          Text(d['agreed_price_xof'] != null ? 'Montant convenu' : 'Prix proposé', style: const TextStyle(color: C.muted, fontSize: 12)),
          const Divider(height: 20),
          _rows([
            (Icons.payments_outlined, 'Mode de paiement', '${_pay[d['payment_mode']] ?? d['payment_mode']}'),
            if (s != null) (Icons.verified_outlined, 'Statut du paiement', Pill(paid ? 'Réglé' : 'À régler', tone: paid ? Tone.success : Tone.neutral)),
          ]),
          if (after?['receipt_available'] == true) ...[
            const SizedBox(height: 8),
            Btn(
              'Télécharger le reçu',
              icon: Icons.receipt_long_outlined,
              kind: K.o,
              small: true,
              onPressed: () async {
                final f = await act(context, () => context.session.api.download('/sender/requests/${widget.id}/receipt'));
                if (f != null) await openDownload(f);
              },
            ),
          ],
        ]),
        if (s != null) _timeline(s),
        _card('Besoin d’assistance ?', [
          if (after?['claim'] != null)
            _link(Icons.gavel_outlined, 'Réclamation ${after!['claim']['reference']}', () => context.push('/reclamations/${after['claim']['id']}'))
          else if (after?['can_claim'] == true && AppConfig.on('claims', context))
            _link(Icons.report_problem_outlined, 'Signaler un problème', () => context.push('/demandes/${widget.id}/reclamation'))
          else if (AppConfig.on('support', context))
            _link(Icons.report_problem_outlined, 'Signaler un problème', () => context.push('/aide/nouvelle?demande=${widget.id}&sujet=${Uri.encodeComponent('Problème sur la livraison $ref')}')),
          if (AppConfig.on('support', context)) ...[
            const Divider(height: 1),
            _link(Icons.help_outline, 'Aide et assistance', () => context.push('/aide/nouvelle?demande=${widget.id}&sujet=${Uri.encodeComponent('Livraison $ref')}')),
          ],
        ]),
      ],
    );
  }
}

/// Code à 6 chiffres avec bouton « Copier » (presse-papiers) pour le transmettre facilement.
class CopyCode extends StatelessWidget {
  const CopyCode(this.code, {super.key, required this.size, required this.what});
  final String code;
  final double size;
  final String what;

  @override
  Widget build(BuildContext context) => Row(
    mainAxisAlignment: MainAxisAlignment.center,
    children: [
      Flexible(
        child: Text(
          code,
          semanticsLabel: '$what ${code.split('').join(' ')}',
          style: TextStyle(fontSize: size, fontWeight: FontWeight.w800, letterSpacing: 6),
        ),
      ),
      const SizedBox(width: 6),
      IconButton.filledTonal(
        tooltip: 'Copier le code',
        icon: const Icon(Icons.copy_rounded),
        onPressed: () async {
          await Clipboard.setData(ClipboardData(text: code));
          if (context.mounted) toast(context, '$what copié.');
        },
      ),
    ],
  );
}

const priceStep = 100;

/// Prix proposé : fond dégradé DoniGo, montant centré en grand, gras et blanc, − / + de part et d'autre.
class PriceBox extends StatelessWidget {
  const PriceBox({super.key, required this.controller, required this.onStep, this.onDone, this.min, this.error});
  final TextEditingController controller;
  final void Function(int delta) onStep;
  final VoidCallback? onDone;

  /// Prix minimum, affiché en petit sous le champ (jamais dans le champ).
  final String? min;
  final String? error;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: 8),
    child: Column(
      children: [
        Row(
          children: [
            PriceStepButton(add: false, onPressed: () => onStep(-priceStep)),
            const SizedBox(width: 10),
            Expanded(
              child: Container(
                height: 76,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: const Color(0xFFF7F7F7),
                  borderRadius: BorderRadius.circular(20),
                  border: Border.all(color: error != null ? C.error : C.border, width: error != null ? 2 : 1),
                ),
                child: Semantics(
                  label: 'Prix proposé en francs CFA',
                  child: TextField(
                    controller: controller,
                    keyboardType: TextInputType.number,
                    textInputAction: TextInputAction.done,
                    textAlign: TextAlign.center,
                    inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(8)],
                    cursorColor: C.primary,
                    onSubmitted: (_) => onDone?.call(),
                    style: const TextStyle(color: C.text, fontSize: 34, fontWeight: FontWeight.w900, letterSpacing: .5),
                    decoration: const InputDecoration(
                      filled: false,
                      border: InputBorder.none,
                      enabledBorder: InputBorder.none,
                      focusedBorder: InputBorder.none,
                      errorBorder: InputBorder.none,
                      isDense: true,
                      contentPadding: EdgeInsets.zero,
                      hintText: 'Entrez votre prix',
                      hintStyle: TextStyle(color: C.muted, fontSize: 20, fontWeight: FontWeight.w600),
                    ),
                  ),
                ),
              ),
            ),
            const SizedBox(width: 10),
            PriceStepButton(add: true, onPressed: () => onStep(priceStep)),
          ],
        ),
        if (error != null)
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Text(
              error!,
              textAlign: TextAlign.center,
              style: const TextStyle(color: C.error, fontWeight: FontWeight.w600, fontSize: 12.5),
            ),
          ),
        if (min != null)
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Text(
              min!,
              textAlign: TextAlign.center,
              style: TextStyle(color: error != null ? C.error : C.muted, fontSize: 12),
            ),
          ),
      ],
    ),
  );
}

/// Prix après un appui sur − ou + : pas de 100 F CFA, jamais sous le minimum de la plateforme.
int stepPrice(int current, int delta, int min) {
  final next = current + delta;
  final floor = min > 0 ? min : priceStep;
  return next < floor ? (current < floor ? floor : current) : next;
}

class PriceStepButton extends StatelessWidget {
  const PriceStepButton({super.key, required this.add, this.onPressed});
  final bool add;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    final on = onPressed != null;
    return Semantics(
      button: true,
      enabled: on,
      label: add ? 'Augmenter de 100 F CFA' : 'Diminuer de 100 F CFA',
      excludeSemantics: true,
      child: Material(
        color: on ? C.primarySoft : C.border.withValues(alpha: .5),
        shape: const CircleBorder(),
        child: InkWell(
          customBorder: const CircleBorder(),
          onTap: onPressed,
          child: SizedBox(width: 48, height: 48, child: Icon(add ? Icons.add : Icons.remove, color: on ? C.primary : C.muted)),
        ),
      ),
    );
  }
}

/// Contre-proposition d'un livreur : visible 20 s ; la barre du bouton « Accepter » se vide jusqu'à la fin.
class CounterCard extends StatelessWidget {
  const CounterCard({super.key, required this.offer, required this.leftMs, required this.onAccept, required this.onReject, this.busy = false});
  final Map offer;
  final int leftMs;
  final VoidCallback onAccept, onReject;
  final bool busy;

  @override
  Widget build(BuildContext context) {
    final c = (offer['courier'] as Map?) ?? const {};
    final ttl = ((offer['ttl_seconds'] as num?) ?? 20).toInt();
    final ms = leftMs.clamp(0, ttl * 1000);
    final left = (ms / 1000).ceil();
    final name = '${c['name'] ?? 'Livreur'}';
    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.fromLTRB(10, 10, 10, 10),
      decoration: BoxDecoration(
        color: C.surface,
        borderRadius: BorderRadius.circular(14),
        boxShadow: const [BoxShadow(color: Color(0x26000000), blurRadius: 10, offset: Offset(0, 2))],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              CircleAvatar(
                radius: 18,
                backgroundColor: C.primarySoft,
                child: Text(
                  name.isEmpty ? '?' : name.characters.first.toUpperCase(),
                  style: TextStyle(color: C.primary, fontWeight: FontWeight.w800),
                ),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Flexible(
                          child: Text(
                            name,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(fontWeight: FontWeight.w800),
                          ),
                        ),
                        if (c['rating'] != null) ...[
                          const SizedBox(width: 3),
                          const Icon(Icons.star_rounded, size: 15, color: Color(0xFFF5A623)),
                          Text('${c['rating']}', style: const TextStyle(fontSize: 12)),
                        ],
                      ],
                    ),
                    Text(
                      [_veh[c['vehicle']] ?? '${c['vehicle'] ?? ''}', if (offer['distance_m'] != null) _dist(offer['distance_m'] as num)].where((x) => x.isNotEmpty).join(' • '),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(color: C.muted, fontSize: 12),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 6),
              SizedBox(
                width: 176,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Text(Fmt.xof(offer['price_xof']), style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w900)),
                    ),
                    const SizedBox(height: 6),
                    Row(
                      children: [
                        SizedBox(
                          width: 66,
                          height: 30,
                          child: TextButton(
                            style: TextButton.styleFrom(
                              backgroundColor: C.border.withValues(alpha: .6),
                              foregroundColor: C.text,
                              padding: EdgeInsets.zero,
                              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(7)),
                            ),
                            onPressed: busy ? null : onReject,
                            child: const FittedBox(
                              fit: BoxFit.scaleDown,
                              child: Text('Refuser', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 12)),
                            ),
                          ),
                        ),
                        const SizedBox(width: 6),
                        Expanded(
                          child: Semantics(
                            button: true,
                            label: 'Accepter ${Fmt.xof(offer['price_xof'])}, encore $left secondes',
                            excludeSemantics: true,
                            child: SizedBox(
                              height: 30,
                              child: ClipRRect(
                                borderRadius: BorderRadius.circular(7),
                                child: Material(
                                  color: C.primary.withValues(alpha: .35),
                                  child: InkWell(
                                    onTap: busy ? null : onAccept,
                                    child: Stack(
                                      children: [
                                        // temps restant : la barre se vide en 20 s
                                        FractionallySizedBox(
                                          widthFactor: ms / (ttl * 1000),
                                          child: ColoredBox(color: C.primary, child: SizedBox.expand()),
                                        ),
                                        Center(
                                          child: FittedBox(
                                            fit: BoxFit.scaleDown,
                                            child: Text(
                                              'Accepter · ${left}s',
                                              style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 12),
                                            ),
                                          ),
                                        ),
                                      ],
                                    ),
                                  ),
                                ),
                              ),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ],
          ),
          // envoi groupé : prix demandé par le livreur pour chaque colis
          for (final x in ((offer['prices'] as List?) ?? const []).cast<Map>())
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Row(
                children: [
                  const Icon(Icons.place_outlined, size: 15, color: C.muted),
                  const SizedBox(width: 4),
                  Expanded(
                    child: Text('${x['label'] ?? x['commune'] ?? ''}', maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12.5)),
                  ),
                  if (x['price_xof'] != x['proposed_xof']) ...[
                    Text(
                      Fmt.xof(x['proposed_xof']),
                      style: const TextStyle(color: C.muted, fontSize: 12.5, decoration: TextDecoration.lineThrough),
                    ),
                    const Text(' → ', style: TextStyle(color: C.muted, fontSize: 12.5)),
                  ],
                  Text(
                    Fmt.xof(x['price_xof']),
                    style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w800, color: x['price_xof'] != x['proposed_xof'] ? C.primary : C.text),
                  ),
                ],
              ),
            ),
        ],
      ),
    );
  }
}
