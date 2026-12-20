import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/app_config.dart';
import '../core/api.dart';
import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'articles.dart';
import 'home.dart';
import 'group.dart';
import 'guidance.dart';

/// Missions : en cours (dont réservations à venir) et historique.
class MissionsScreen extends StatefulWidget {
  const MissionsScreen({super.key});
  @override
  State<MissionsScreen> createState() => _MissionsScreenState();
}

class _MissionsScreenState extends State<MissionsScreen> {
  String scope = 'active';
  int page = 1;
  Key k = UniqueKey();

  void _go(int p) => setState(() {
    page = p;
    k = UniqueKey();
  });

  Widget _row(Map m) {
    final st = '${m['status']}';
    final done = st == 'DELIVERED';
    return ProCard(
      onTap: () => context.push('/missions/${m['id']}'),
      padding: const EdgeInsets.all(14),
      children: [
        Row(
          children: [
            Pill(statusFr(st, station: isStation(m)), tone: shipmentTone(st)),
            const Spacer(),
            Text(
              Fmt.xof(m['price_xof']),
              style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16, color: done ? C.success : C.primaryDark),
            ),
          ],
        ),
        const SizedBox(height: 12),
        if (isStation(m))
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Row(
              children: [
                const Icon(Icons.directions_bus_outlined, size: 16, color: C.warn),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    '$stationTitle · ${stationDest(m)}',
                    style: const TextStyle(color: C.warn, fontWeight: FontWeight.w800, fontSize: 13),
                  ),
                ),
              ],
            ),
          ),
        RouteStops(dense: true, from: '${m['pickup_commune'] ?? '—'}', to: isStation(m) ? 'Gare ${m['station']['company']} (${m['station']['city']})' : '${m['dropoff_commune'] ?? '—'}'),
        if (m['group'] is Map)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text(
              'Envoi groupé ${m['group']['reference']} · colis ${m['group']['position']}/${m['group']['count']}',
              style: TextStyle(color: C.primary, fontWeight: FontWeight.w700, fontSize: 13),
            ),
          ),
        const Divider(height: 20),
        Row(
          children: [
            const Icon(Icons.tag, size: 14, color: C.muted),
            const SizedBox(width: 4),
            Text(
              '${m['reference']}',
              style: const TextStyle(color: C.muted, fontSize: 12, fontWeight: FontWeight.w600),
            ),
            const Spacer(),
            Icon(m['scheduled_at'] != null ? Icons.event : Icons.schedule, size: 14, color: C.muted),
            const SizedBox(width: 4),
            Text(m['scheduled_at'] != null ? 'Réservée ${Fmt.dt(m['scheduled_at'])}' : Fmt.dt(m['updated_at']), style: const TextStyle(color: C.muted, fontSize: 12)),
            const Icon(Icons.chevron_right, color: C.muted, size: 18),
          ],
        ),
      ],
    );
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Mes missions', style: TextStyle(fontWeight: FontWeight.w800)),
    ),
    body: Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
          child: PillTabs(
            tabs: const {'active': 'En cours', 'history': 'Historique'},
            value: scope,
            onChanged: (v) => setState(() {
              scope = v;
              page = 1;
              k = UniqueKey();
            }),
          ),
        ),
        Expanded(
          child: Loader(
            key: k,
            refreshPath: '/missions',
            load: () => context.session.api.get('/courier/missions', {'scope': scope, 'page': page}),
            builder: (c, d, reload) {
              final rows = (d['data'] as List?) ?? [];
              final meta = (d['meta'] as Map?) ?? {};
              if (rows.isEmpty) {
                return ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    ProCard(
                      children: [
                        Empty(
                          title: scope == 'active' ? 'Aucune mission en cours' : 'Aucune mission terminée',
                          text: scope == 'active' ? 'Passez en ligne depuis l’accueil pour recevoir des demandes. Les réservations à venir apparaissent aussi ici.' : null,
                          icon: Icons.route_outlined,
                        ),
                      ],
                    ),
                  ],
                );
              }
              return PageBody(
                children: [
                  for (final m in rows) _row(m as Map),
                  if ((meta['last_page'] ?? 1) > 1)
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Btn('Précédent', kind: K.o, full: false, small: true, onPressed: page > 1 ? () => _go(page - 1) : null),
                        Text('Page $page / ${meta['last_page']}'),
                        Btn('Suivant', kind: K.o, full: false, small: true, onPressed: page < (meta['last_page'] as int) ? () => _go(page + 1) : null),
                      ],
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

/// Expédition en gare : libellés des étapes vers la gare.
const stationActionLabels = {'start_dropoff': 'Je pars à la gare', 'arrive_dropoff': 'Je suis à la gare', 'deliver': 'Colis déposé en gare (reçu)', 'fail_attempt': 'Dépôt en gare impossible'};

const actionLabels = {
  'start_pickup': ('Je suis en route', Icons.directions_bike),
  'arrive_pickup': ('Je suis au point de collecte', Icons.place),
  'collect': ('Colis récupéré (code + photo)', Icons.inventory_2),
  'start_dropoff': ('Je pars livrer', Icons.local_shipping),
  'arrive_dropoff': ('Je suis à destination', Icons.flag),
  'deliver': ('Colis livré (photo)', Icons.check_circle),
  'fail_attempt': ('Livraison impossible', Icons.report_problem),
  'start_return': ('Je rapporte le colis', Icons.undo),
  'complete_return': ('Colis rendu à l’expéditeur (photo)', Icons.assignment_return),
};

/// Détail d'une mission : adresses, contacts, navigation, encaissement, étapes.
class MissionScreen extends StatefulWidget {
  const MissionScreen({super.key, required this.id});
  final String id;
  @override
  State<MissionScreen> createState() => _MissionScreenState();
}

class _MissionScreenState extends State<MissionScreen> {
  bool? _station; // expédition en gare : titre de l'écran
  final key = GlobalKey<LoaderState>();
  String? busy;

  Future<void> open(String url) async {
    if (!await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication) && mounted) {
      toast(context, 'Impossible d’ouvrir le lien.', error: true);
    }
  }

  /// Dernière mission chargée (pour les actions demandées depuis la navigation).
  Map? current;
  bool guiding = false;

  /// Navigation de l'étape en cours dans l'application : Google Maps intégré (même guidage que l'appli Google Maps).
  /// Une action à preuve demandée depuis la carte (récupération, remise, retour) est traitée ici avec ses preuves.
  Future<void> guide() async {
    if (guiding) return;
    guiding = true;
    final a = await Navigator.of(context).push<String>(MaterialPageRoute(builder: (_) => GuidanceScreen(id: widget.id)));
    guiding = false;
    if (!mounted) return;
    key.currentState?.reload();
    context.session.reload().catchError((_) {});
    final m = current;
    if (a != null && m != null) await run(m, a);
  }

  /// Ouverture automatique de la navigation après l'acceptation puis après la collecte (une fois par étape).
  void _autoGuide(Map m) {
    final status = '${m['status']}';
    final leg = legOf(status);
    if (m['active'] != true || leg == null || !movingStatus(status)) return;
    final k = '${widget.id}:${leg.name}';
    if (GuidanceScreen.autoOpened.add(k)) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) {
          current = m;
          guide();
        }
      });
    }
  }

  Future<void> run(Map m, String a) async {
    final api = context.session.api;
    var articleCollected = false;
    final grp = m['group'] as Map?;
    if (grp != null && groupCollectActions.contains(a)) {
      // envoi groupé : la collecte s'applique à tous les colis du groupe
      setState(() => busy = a);
      Map? g;
      try {
        g = ((await api.get('/courier/groups/${grp['id']}')) as Map)['data'] as Map;
      } catch (e) {
        if (mounted) toast(context, '$e', error: true);
      }
      if (g != null && mounted) {
        await runGroupCollect(context, '${grp['id']}', a, toCollect: (g['to_collect_xof'] as num?) ?? 0, count: ((g['stops'] as List?) ?? const []).where((s) => s['status'] != 'CANCELLED').length);
      }
      if (mounted) setState(() => busy = null);
      key.currentState?.reload();
      return;
    }
    Map<String, String> extra = {};
    XFile? photo;
    if (a == 'collect') {
      final code = await _ask('Code de collecte', 'Demandez à l’expéditeur le code à 6 chiffres affiché dans son application.', 'Code', number: true);
      if (code == null) return;
      extra['code'] = code;
      if (!mounted) return;
      photo = await _cameraPhoto('Photo du colis obligatoire', 'Photographiez le colis remis par l’expéditeur avec l’appareil photo (la galerie n’est pas acceptée).');
      if (photo == null) return;
      final st = m['station'] as Map?;
      if (st != null) {
        if (!mounted) return;
        final ok = await confirm(
          context,
          title: 'Frais de car',
          body: 'Confirmez avoir reçu de l’expéditeur ${Fmt.xof(st['fare_xof'])} pour la compagnie ${st['company']}, en plus de la course.',
          ok: 'Montant reçu',
          danger: false,
        );
        if (!ok) return;
        extra['station_fare_received'] = '1';
      }
    } else if (a == 'fail_attempt') {
      final r = await _ask('Livraison impossible', 'Indiquez le motif (destinataire absent, adresse introuvable…).', 'Motif');
      if (r == null) return;
      extra['reason'] = r;
    } else if (a == 'complete_return') {
      // retour : photo du colis rendu à l'expéditeur, prise avec l'appareil photo
      photo = await _cameraPhoto('Photo de retour obligatoire', 'Photographiez le colis remis à l’expéditeur avec l’appareil photo (la galerie n’est pas acceptée).');
      if (photo == null) return;
      final r = m['return'] as Map?;
      if (r?['mode'] == 'now' && ((r?['price_xof'] ?? 0) as num) > 0) {
        if (!mounted) return;
        final ok = await confirm(
          context,
          title: 'Frais de retour',
          body: 'Confirmez avoir reçu ${Fmt.xof(r!['price_xof'])} en espèces de l’expéditeur pour le retour.',
          ok: 'Montant reçu',
          danger: false,
        );
        if (!ok) return;
      }
    } else if (a == 'deliver' && m['station'] != null) {
      final st = m['station'] as Map;
      if (st['pending'] != null) {
        toast(context, 'Nouveau montant en attente de confirmation par l’expéditeur.', error: true);
        return;
      }
      final paid = await confirm(
        context,
        title: 'Dépôt en gare',
        body: 'La compagnie ${st['company']} a accepté ${Fmt.xof(st['fare_xof'])} ? Sinon, touchez « La compagnie refuse le montant ».',
        ok: 'Oui, payé',
        danger: false,
      );
      if (!paid || !mounted) return;
      extra['station_fare_paid_xof'] = '${st['fare_xof']}';
      if (((st['extra_due_xof'] ?? 0) as num) > 0) {
        final ok = await confirm(context, title: 'Complément', body: 'Confirmez avoir reçu de l’expéditeur le complément de ${Fmt.xof(st['extra_due_xof'])}.', ok: 'Reçu', danger: false);
        if (!ok || !mounted) return;
        extra['station_extra_received'] = '1';
      }
      final t = await _ask('Numéro du reçu', 'Saisissez le numéro du reçu ou du bordereau remis par la compagnie.', 'N° du reçu');
      if (t == null || t.trim().isEmpty || !mounted) return;
      extra['station_ticket'] = t.trim();
      photo = await _cameraPhoto('Photo du reçu obligatoire', 'Photographiez le reçu de la compagnie avec l’appareil photo (la galerie n’est pas acceptée). Il sera envoyé à l’expéditeur.');
      if (photo == null) return;
    } else if (a == 'deliver') {
      if (((m['proof_policy'] as List?) ?? const []).contains('otp')) {
        final otp = await _ask('Code de remise', 'Demandez au destinataire le code à 6 chiffres qu’il a reçu.', 'Code de remise', number: true);
        if (otp == null) return;
        extra['otp'] = otp;
      }
      if (((m['proof_policy'] as List?) ?? ['photo']).contains('photo')) {
        if (!mounted) return;
        // appareil photo uniquement : une photo de la galerie ne prouve pas la remise
        photo = await _cameraPhoto('Photo de remise obligatoire', 'Photographiez le colis remis au destinataire avec l’appareil photo (la galerie n’est pas acceptée).');
        if (photo == null) return;
      }
      final art = m['article'] as Map?;
      if (art != null && art['status'] == 'expected') {
        // article payé à la livraison : un seul encaissement (article + course si payée à la livraison)
        if (!mounted) return;
        final fee = m['payment_status'] != 'paid' ? ((art['delivery_fee_xof'] ?? 0) as num) : 0;
        final method = await pickArticleMethod(
          context,
          title: 'Encaissement à la livraison',
          body:
              'Le destinataire doit vous remettre ${Fmt.xof((art['article_xof'] as num) + fee)}'
              '${fee > 0 ? ' : article ${Fmt.xof(art['article_xof'])} + course ${Fmt.xof(fee)}' : ' (prix de l’article)'}. '
              'Vous remettrez ensuite ${Fmt.xof(art['article_xof'])} au vendeur.',
        );
        if (method == null) return;
        extra['cod_collected_xof'] = '${art['article_xof']}';
        extra['cod_method'] = method;
        articleCollected = true;
      } else if (((m['cod_amount_xof'] ?? 0) as num) > 0) {
        if (!mounted) return;
        final ok = await confirm(context, title: 'Encaissement', body: 'Confirmez avoir encaissé ${Fmt.xof(m['cod_amount_xof'])} en espèces auprès du destinataire.', ok: 'Encaissé', danger: false);
        if (!ok) return;
        extra['cod_collected_xof'] = '${m['cod_amount_xof']}';
        extra['cod_method'] = 'cash';
      }
    }
    final cash = !articleCollected && m['payment_status'] != 'paid' && ((a == 'collect' && m['payment_mode'] == 'cash_pickup') || (a == 'deliver' && m['payment_mode'] == 'cash_delivery'));
    if (cash) {
      if (!mounted) return;
      final ok = await confirm(
        context,
        title: 'Paiement de la course',
        body: 'Confirmez avoir reçu ${Fmt.xof(m['price_xof'])} en espèces ${a == 'collect' ? 'de l’expéditeur' : 'à la livraison'}.',
        ok: 'Montant reçu',
        danger: false,
      );
      if (!ok) return;
    }
    if (!mounted) return;
    setState(() => busy = a);
    final r = await act(
      context,
      () async {
        final ph = photo;
        if (ph != null) {
          final bytes = await ph.readAsBytes();
          final base = a == 'collect' ? 'colis' : (a == 'complete_return' ? 'retour' : (m['station'] != null ? 'recu' : 'remise'));
          final name = ph.name.toLowerCase().endsWith('.png') ? '$base.png' : '$base.jpg';
          return api.multipart('/courier/missions/${widget.id}/actions', {'action': a, ...extra}, [UploadFile('photo', name, bytes)]);
        }
        return api.post('/courier/missions/${widget.id}/actions', {'action': a, ...extra});
      },
      success: a == 'complete_return'
          ? 'Retour confirmé. Colis rendu à l’expéditeur.'
          : a == 'deliver'
          ? (m['station'] != null ? 'Dépôt en gare confirmé. Reçu envoyé à l’expéditeur.' : 'Livraison confirmée. Bravo !')
          : 'Étape enregistrée.',
    );
    if (mounted) setState(() => busy = null);
    if (r != null) {
      key.currentState?.reload();
      if (mounted) context.session.reload().catchError((_) {});
    }
  }

  /// Retour immédiat demandé par l'expéditeur : le livreur fixe le prix du déplacement selon sa position.
  Future<void> _returnPrice() async {
    final v = await askValue(
      context,
      'Prix du retour',
      'Indiquez le prix pour rapporter le colis maintenant à l’expéditeur, selon votre position. Il sera payé en espèces à la remise s’il l’accepte.',
      'Prix (F CFA)',
      number: true,
    );
    final n = int.tryParse((v ?? '').replaceAll(RegExp(r'\D'), ''));
    if (n == null || !mounted) return;
    setState(() => busy = 'return_price');
    final r = await act(context, () => context.session.api.post('/courier/missions/${widget.id}/return-price', {'price_xof': n}), success: 'Prix envoyé à l’expéditeur.');
    if (mounted) setState(() => busy = null);
    if (r != null) key.currentState?.reload();
  }

  /// Article payé à la livraison : total à encaisser auprès du destinataire, puis somme à remettre au vendeur.
  List<Widget> _articleCard(Map m, Map art, bool feeDue) {
    final st = '${art['status']}';
    final article = art['article_xof'] as num;
    final fee = feeDue ? ((art['delivery_fee_xof'] ?? 0) as num) : 0;
    return [
      if (st == 'expected')
        Alert(
          key: const Key('mission-article'),
          'Article payé à la livraison : encaissez ${Fmt.xof(article + fee)} auprès du destinataire'
          '${fee > 0 ? ' (article ${Fmt.xof(article)} + course ${Fmt.xof(fee)})' : ''}. '
          'Remettez ensuite ${Fmt.xof(article)} au vendeur.',
          tone: Tone.warn,
        ),
      if (st == 'collected')
        Alert(
          key: const Key('mission-article'),
          '${art['disputed_at'] != null ? 'Le vendeur indique ne pas avoir reçu la somme. ' : ''}À remettre au vendeur : ${Fmt.xof(art['collected_xof'] ?? article)} (prix de l’article encaissé).',
          tone: art['disputed_at'] != null ? Tone.error : Tone.warn,
          action: Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Btn(
              'J’ai remis la somme au vendeur',
              key: const Key('article-hand'),
              small: true,
              full: false,
              onPressed: () async {
                if (await handArticle(context, widget.id, art)) key.currentState?.reload();
              },
            ),
          ),
        ),
      if (st == 'handed') Alert(key: const Key('mission-article'), 'Somme de l’article (${Fmt.xof(art['collected_xof'] ?? article)}) remise : en attente de la confirmation du vendeur.'),
      if (st == 'remitted') Alert(key: const Key('mission-article'), 'Somme de l’article (${Fmt.xof(art['collected_xof'] ?? article)}) reçue par le vendeur.', tone: Tone.success),
    ];
  }

  List<Widget> _returnCard(Map m) {
    final r = m['return'] as Map?;
    if (r == null || m['status'] != 'RETURN_PENDING') return const [];
    if (r['mode'] != 'now') {
      return [const Alert('Retour au prochain passage : rapportez le colis gratuitement à l’expéditeur lorsque vous repassez dans sa zone pour une autre livraison.', tone: Tone.info)];
    }
    if (r['price_xof'] == null && !AppConfig.on('return_now', context)) {
      return [const Alert('Retour immédiat indisponible pour le moment : rapportez le colis gratuitement lors de votre prochain passage dans la zone de l’expéditeur.', tone: Tone.info)];
    }
    if (r['price_xof'] == null) {
      return [
        const Alert('L’expéditeur demande le retour immédiat : fixez le prix du déplacement selon votre position.', tone: Tone.warn),
        Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: Btn('Fixer le prix du retour', key: const Key('return-price'), icon: Icons.sell_outlined, loading: busy == 'return_price', onPressed: busy == null ? _returnPrice : null),
        ),
      ];
    }
    return [
      r['accepted_at'] != null
          ? Alert('Prix du retour accepté : encaissez ${Fmt.xof(r['price_xof'])} en espèces à la remise du colis à l’expéditeur.', tone: Tone.success)
          : Alert('Prix du retour de ${Fmt.xof(r['price_xof'])} envoyé : en attente de la réponse de l’expéditeur.', tone: Tone.info),
    ];
  }

  /// La compagnie refuse le montant : après appel à l'expéditeur, nouveau montant à faire confirmer dans son application.
  Future<void> _newFare(Map m) async {
    final v = await _ask(
      'Montant demandé par la compagnie',
      'Appelez d’abord l’expéditeur. Saisissez le montant convenu avec la compagnie : l’expéditeur doit le confirmer dans son application.',
      'Montant (F CFA)',
      number: true,
    );
    final n = int.tryParse((v ?? '').replaceAll(RegExp(r'\D'), ''));
    if (n == null || !mounted) return;
    setState(() => busy = 'fare');
    final r = await act(context, () => context.session.api.post('/courier/missions/${widget.id}/station-fare', {'amount_xof': n}), success: 'Demande envoyée à l’expéditeur.');
    if (mounted) setState(() => busy = null);
    if (r != null) key.currentState?.reload();
  }

  Widget _stationCard(Map m, Map st, bool active) {
    final pending = st['pending'] as Map?;
    final extra = ((st['extra_due_xof'] ?? 0) as num).toInt(), change = ((st['change_due_xof'] ?? 0) as num).toInt();
    final atStation = active && ['COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'].contains(m['status']);
    final phone = (m['pickup'] as Map?)?['phone'];
    return ProCard(
      title: 'Envoi en gare',
      icon: Icons.directions_bus_outlined,
      children: [
        infoRows([
          (Icons.business_outlined, 'Compagnie', '${st['company']}'),
          (Icons.place_outlined, 'Ville de destination', '${st['city']}'),
          (Icons.payments_outlined, 'Frais de car', Fmt.xof(st['fare_xof'])),
          if (st['ticket'] != null) (Icons.confirmation_number_outlined, 'N° du reçu', '${st['ticket']}'),
        ]),
        if (st['fare_received_at'] == null && active) Alert('À la collecte, recevez aussi ${Fmt.xof(st['fare_xof'])} pour la compagnie. Vous n’avancez jamais d’argent.', tone: Tone.warn),
        if (pending != null) Alert('Nouveau montant de ${Fmt.xof(pending['amount_xof'])} en attente de confirmation par l’expéditeur.', tone: Tone.info),
        if (pending == null && extra > 0 && st['deposited_at'] == null) Alert('Montant confirmé : recevez le complément de ${Fmt.xof(extra)} de l’expéditeur avant le dépôt.', tone: Tone.info),
        if (change > 0) Alert('Monnaie à rendre à l’expéditeur : ${Fmt.xof(change)}.', tone: Tone.warn),
        if (atStation && pending == null) ...[
          const SizedBox(height: 8),
          Row(
            children: [
              if (phone != null) ...[
                Expanded(
                  child: Btn('Appeler l’expéditeur', icon: Icons.call_outlined, kind: K.o, small: true, onPressed: () => open('tel:$phone')),
                ),
                const SizedBox(width: 8),
              ],
              Expanded(
                child: Btn('La compagnie refuse le montant', key: const Key('fare-refused'), kind: K.o, small: true, loading: busy == 'fare', onPressed: busy == null ? () => _newFare(m) : null),
              ),
            ],
          ),
        ],
      ],
    );
  }

  /// Photo prise uniquement avec l'appareil photo du téléphone (aucun accès à la galerie).
  Future<XFile?> _cameraPhoto(String title, String text) async {
    final go = await showDialog<bool>(
      context: context,
      builder: (d) => AlertDialog(
        icon: Icon(Icons.photo_camera_outlined, color: C.primary, size: 32),
        title: Text(title),
        content: Text(text),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d), child: const Text('Annuler')),
          FilledButton.icon(onPressed: () => Navigator.pop(d, true), icon: const Icon(Icons.photo_camera), label: const Text('Prendre la photo')),
        ],
      ),
    );
    if (go != true) return null;
    try {
      return await ImagePicker().pickImage(source: ImageSource.camera, preferredCameraDevice: CameraDevice.rear, maxWidth: 1600, imageQuality: 80);
    } catch (_) {
      if (mounted) toast(context, 'Appareil photo indisponible : autorisez l’accès à la caméra dans les réglages du téléphone.', error: true);
      return null;
    }
  }

  Future<String?> _ask(String title, String text, String label, {bool number = false}) {
    final c = TextEditingController();
    return showDialog<String>(
      context: context,
      builder: (d) => AlertDialog(
        title: Text(title),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(text),
            const SizedBox(height: 12),
            Field(label, controller: c, keyboard: number ? TextInputType.number : null, formatters: number ? [FilteringTextInputFormatter.digitsOnly] : null),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d), child: const Text('Annuler')),
          FilledButton(onPressed: () => c.text.trim().isEmpty ? null : Navigator.pop(d, c.text.trim()), child: const Text('Valider')),
        ],
      ),
    );
  }

  Widget _place(bool pickup, Map p, bool active, String? status, {bool station = false}) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: 36,
            height: 36,
            decoration: BoxDecoration(color: pickup ? C.primarySoft : C.successSoft, borderRadius: BorderRadius.circular(10)),
            child: Icon(pickup ? Icons.inventory_2_outlined : Icons.location_on_outlined, color: pickup ? C.primary : C.success, size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  pickup ? 'Collecte' : (station ? 'Dépôt en gare' : 'Livraison'),
                  style: const TextStyle(color: C.muted, fontSize: 12, fontWeight: FontWeight.w600),
                ),
                Text('${p['label'] ?? '—'}', style: const TextStyle(fontWeight: FontWeight.w700)),
                if ('${p['commune'] ?? ''}'.isNotEmpty) Text('${p['commune']}', style: const TextStyle(color: C.muted)),
                if (p['notes'] != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 4),
                    child: Text('Indications : ${p['notes']}', style: const TextStyle(fontSize: 13)),
                  ),
                if (p['contact'] != null || p['phone'] != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 4),
                    child: Row(
                      children: [
                        const Icon(Icons.person_outline, size: 15, color: C.muted),
                        const SizedBox(width: 4),
                        Expanded(
                          child: Text([p['contact'], if (p['phone'] != null) fmtPhone(p['phone'])].whereType<Object>().join(' · '), style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
                        ),
                      ],
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
      if (active) ...[
        const SizedBox(height: 10),
        Row(
          children: [
            Expanded(
              child: routeOpen(status, pickup)
                  ? Btn('Suivre l’itinéraire', cfg: 'mission_route', icon: Icons.navigation_outlined, small: true, onPressed: guide)
                  : Semantics(
                      label: pickup ? 'Itinéraire de collecte verrouillé : colis déjà collecté' : 'Itinéraire de livraison verrouillé jusqu’à la collecte',
                      excludeSemantics: true,
                      child: Btn(pickup ? 'Collecte terminée' : 'Après la collecte', icon: Icons.lock_outline, kind: K.o, small: true),
                    ),
            ),
            if (p['phone'] != null && AppConfig.shown('mission_call', context)) ...[
              const SizedBox(width: 10),
              Expanded(
                child: Btn('Appeler', cfg: 'mission_call', icon: Icons.call_outlined, kind: K.o, small: true, onPressed: () => open('tel:${p['phone']}')),
              ),
            ],
          ],
        ),
      ],
    ],
  );

  Widget _hero(Map m, num net) {
    final st = '${m['status']}';
    final idx = stepOf(st);
    final pk = (m['pickup'] as Map?) ?? {}, dr = (m['dropoff'] as Map?) ?? {};
    return HeroBanner(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
            decoration: BoxDecoration(color: Colors.white.withValues(alpha: .18), borderRadius: BorderRadius.circular(20)),
            child: Text(
              statusFr(st, station: isStation(m)),
              style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w800),
            ),
          ),
          const SizedBox(height: 10),
          if (isStation(m))
            Text(
              stationTitle,
              key: const Key('mission-station'),
              style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w800),
            ),
          Text(
            isStation(m) ? '${pk['commune'] ?? '—'} → gare ${m['station']['company']} (vers ${m['station']['city']})' : '${pk['commune'] ?? '—'} → ${dr['commune'] ?? '—'}',
            style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800),
          ),
          if (idx != null) ...[const SizedBox(height: 16), StepBar(idx, onPink: true)],
          const SizedBox(height: 16),
          Row(
            children: [
              Expanded(child: PinkStat('Vous gagnez', Fmt.xof(net))),
              const SizedBox(width: 10),
              Expanded(child: PinkStat('Prix convenu', Fmt.xof(m['price_xof']))),
            ],
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      titleSpacing: 0,
      title: Text(_station == true ? stationTitle : 'Détails de la mission', style: const TextStyle(fontWeight: FontWeight.w800)),
      leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/missions')),
    ),
    body: Loader(
      key: key,
      load: () => context.session.api.get('/courier/missions/${widget.id}'),
      builder: (c, d, reload) {
        final m = d['data'] as Map;
        current = m;
        if (_station != isStation(m)) WidgetsBinding.instance.addPostFrameCallback((_) => mounted ? setState(() => _station = isStation(m)) : null);
        _autoGuide(m);
        final active = m['active'] == true;
        final acts = ((m['actions'] as List?) ?? []).cast<String>();
        final parcel = (m['parcel'] as Map?) ?? {};
        final pay = m['payment_mode'];
        final net = (m['price_xof'] as num) - ((m['commission_xof'] ?? 0) as num);
        final paid = m['payment_status'] == 'paid';
        final ev = ((m['events'] as List?) ?? []).reversed.toList();
        return PageBody(
          bottom: active && acts.isNotEmpty
              ? Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    for (final a in acts)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 6),
                        child: Btn(
                          isStation(m) && stationActionLabels[a] != null ? stationActionLabels[a]! : (actionLabels[a]?.$1 ?? a),
                          icon: actionLabels[a]?.$2,
                          kind: a == 'fail_attempt' ? K.o : (a == 'deliver' ? K.g : K.p),
                          loading: busy == a,
                          onPressed: busy == null ? () => run(m, a) : null,
                        ),
                      ),
                  ],
                )
              : null,
          children: [
            Padding(
              padding: const EdgeInsets.only(bottom: 10),
              child: Text(
                'Référence ${m['reference']}',
                style: const TextStyle(color: C.muted, fontWeight: FontWeight.w600),
              ),
            ),
            _hero(m, net),
            if (m['group'] is Map)
              Box(
                key: const Key('group-banner'),
                color: C.primarySoft,
                onTap: () async {
                  await context.push('/envois/${m['group']['id']}');
                  key.currentState?.reload();
                },
                child: Row(
                  children: [
                    Icon(Icons.layers_outlined, color: C.primary),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text(
                        'Envoi groupé ${m['group']['reference']} : colis ${m['group']['position']}/${m['group']['count']}. Voir la collecte et l’ordre des arrêts.',
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                    ),
                    const Icon(Icons.chevron_right, color: C.muted),
                  ],
                ),
              ),
            ..._returnCard(m),
            if (m['scheduled_at'] != null) Alert('Réservation : collecte prévue le ${Fmt.dt(m['scheduled_at'])}.'),
            if (pay == 'cash_pickup' && !paid) Alert('Encaissez ${Fmt.xof(m['price_xof'])} en espèces auprès de l’expéditeur à la collecte.', tone: Tone.warn),
            if (m['article'] is Map)
              ..._articleCard(m, m['article'] as Map, pay == 'cash_delivery' && !paid)
            else ...[
              if (pay == 'cash_delivery' && !paid) Alert('Encaissez ${Fmt.xof(m['price_xof'])} en espèces à la livraison.', tone: Tone.warn),
              if (((m['cod_amount_xof'] ?? 0) as num) > 0) Alert('Contre-remboursement : encaissez ${Fmt.xof(m['cod_amount_xof'])} auprès du destinataire.', tone: Tone.warn),
            ],
            if (m['station'] != null) _stationCard(m, m['station'] as Map, active),
            ProCard(
              title: 'Itinéraire',
              icon: Icons.route,
              children: [
                _place(true, (m['pickup'] as Map?) ?? {}, active, '${m['status']}'),
                const Divider(height: 28),
                _place(false, (m['dropoff'] as Map?) ?? {}, active, '${m['status']}', station: isStation(m)),
              ],
            ),
            ProCard(
              title: 'Colis et paiement',
              icon: Icons.inventory_2_outlined,
              children: [
                infoRows([
                  (
                    Icons.inventory_2_outlined,
                    'Colis',
                    [sizeLabels[parcel['size']] ?? parcel['size'], parcel['description'], if (parcel['fragile'] == true) 'Fragile'].where((x) => x != null).join(' · '),
                  ),
                  (Icons.sell_outlined, 'Prix convenu', Fmt.xof(m['price_xof'])),
                  (Icons.percent, 'Commission', Fmt.xof(m['commission_xof'])),
                  (
                    Icons.account_balance_wallet_outlined,
                    'Vous gagnez',
                    Text(
                      Fmt.xof(net),
                      style: const TextStyle(fontWeight: FontWeight.w800, color: C.success),
                    ),
                  ),
                  (Icons.payments_outlined, 'Paiement', payLabels[pay] ?? '${pay ?? '—'}'),
                  (Icons.verified_outlined, 'Statut', Pill(paid ? 'Encaissé' : 'À encaisser', tone: paid ? Tone.success : Tone.warn)),
                ]),
              ],
            ),
            if (ev.isNotEmpty)
              ProCard(
                title: 'Historique',
                icon: Icons.history,
                children: [
                  Timeline([
                    for (final e in ev) (statusFr(e['to_status'] ?? e['type'], station: isStation(m)), [Fmt.dt(e['occurred_at']), e['note']].where((x) => x != null).join(' · ')),
                  ], finished: m['status'] == 'DELIVERED'),
                ],
              ),
          ],
        );
      },
    ),
  );
}

/// Étape de la course : seul l'itinéraire de l'étape en cours est ouvert (collecte avant, livraison après la collecte ; retour vers l'expéditeur).
bool routeOpen(String? status, bool pickup) {
  const before = ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'RETURN_PENDING', 'RETURNING'];
  const after = ['COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'FAILED_ATTEMPT', 'RESCHEDULED'];
  return pickup ? before.contains(status) : after.contains(status);
}

/// Liens de navigation vers (lat, lng), du plus direct au plus général :
/// 1. Google Maps en guidage pas à pas ; 2. itinéraire Google Maps (application ou navigateur).
List<Uri> navigationLinks(double lat, double lng) => [
  Uri.parse('google.navigation:q=$lat,$lng&mode=d'),
  Uri.https('www.google.com', '/maps/dir/', {'api': '1', 'destination': '$lat,$lng', 'travelmode': 'driving', 'dir_action': 'navigate'}),
];
