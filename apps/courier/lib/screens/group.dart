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
import 'guidance.dart';
import 'home.dart';
import 'missions.dart';

const groupCollectActions = ['start_pickup', 'arrive_pickup', 'collect'];

/// Photo prise uniquement avec l'appareil photo (jamais la galerie).
Future<XFile?> cameraPhoto(BuildContext context, String title, String text) async {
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
    if (context.mounted) toast(context, 'Appareil photo indisponible : autorisez l’accès à la caméra dans les réglages du téléphone.', error: true);
    return null;
  }
}

Future<String?> askValue(BuildContext context, String title, String text, String label, {bool number = false}) {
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

/// Étape de collecte appliquée à tous les colis de l'envoi groupé (code commun, une photo de l'ensemble, espèces de la collecte).
/// Renvoie les données à jour du groupe, ou null si annulé ou refusé.
Future<Map?> runGroupCollect(BuildContext context, String groupId, String action, {num toCollect = 0, int count = 0}) async {
  final api = context.session.api;
  final extra = <String, String>{};
  XFile? photo;
  if (action == 'collect') {
    final code = await askValue(context, 'Code de collecte', 'Demandez à l’expéditeur le code à 6 chiffres : il vaut pour les $count colis.', 'Code', number: true);
    if (code == null || !context.mounted) return null;
    extra['code'] = code;
    photo = await cameraPhoto(context, 'Photo des colis obligatoire', 'Photographiez ensemble les $count colis remis par l’expéditeur, avec l’appareil photo.');
    if (photo == null || !context.mounted) return null;
    if (toCollect > 0) {
      final ok = await confirm(
        context,
        title: 'Paiement à la collecte',
        body: 'Confirmez avoir reçu ${Fmt.xof(toCollect)} en espèces de l’expéditeur pour les colis payés à la collecte.',
        ok: 'Montant reçu',
        danger: false,
      );
      if (!ok || !context.mounted) return null;
    }
  }
  final r = await act(context, () async {
    final ph = photo;
    if (ph != null) {
      final bytes = await ph.readAsBytes();
      return api.multipart('/courier/groups/$groupId/actions', {'action': action, ...extra}, [UploadFile('photo', ph.name.toLowerCase().endsWith('.png') ? 'colis.png' : 'colis.jpg', bytes)]);
    }
    return api.post('/courier/groups/$groupId/actions', {'action': action});
  }, success: action == 'collect' ? 'Tous les colis sont collectés.' : 'Étape enregistrée.');
  return r is Map ? r['data'] as Map? : null;
}

/// Envoi groupé côté livreur : collecte commune, puis arrêts dans l'ordre que le livreur choisit selon son itinéraire.
class CourierGroupScreen extends StatefulWidget {
  const CourierGroupScreen({super.key, required this.id});
  final String id;
  @override
  State<CourierGroupScreen> createState() => _CourierGroupScreenState();
}

class _CourierGroupScreenState extends State<CourierGroupScreen> {
  Map? g;
  Object? error;
  String? busy;
  List<Map>? order; // ordre modifié, pas encore enregistré

  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    try {
      final r = await context.session.api.get('/courier/groups/${widget.id}') as Map;
      if (mounted) {
        setState(() {
          g = r['data'] as Map;
          error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  List<Map> get stops => order ?? ((g?['stops'] as List?) ?? const []).cast<Map>();

  static bool _done(Map s) => ['DELIVERED', 'CANCELLED', 'RETURNED'].contains(s['status']);

  void move(int i, int d) {
    final l = [...stops];
    final x = l.removeAt(i);
    l.insert(i + d, x);
    setState(() => order = l);
  }

  Future<void> saveOrder() async {
    setState(() => busy = 'order');
    final r = await act(
      context,
      () => context.session.api.post('/courier/groups/${widget.id}/order', {
        'order': [for (final s in stops) s['id']],
      }),
      success: 'Ordre des arrêts enregistré.',
    );
    if (mounted) {
      setState(() {
        busy = null;
        if (r is Map && r['data'] is Map) {
          g = r['data'] as Map;
          order = null;
        }
      });
    }
  }

  Future<void> collect(String a) async {
    setState(() => busy = a);
    final r = await runGroupCollect(context, widget.id, a, toCollect: (g?['to_collect_xof'] as num?) ?? 0, count: stops.where((s) => s['status'] != 'CANCELLED').length);
    if (!mounted) return;
    setState(() {
      busy = null;
      if (r != null) g = r;
    });
  }

  /// Itinéraire vers la collecte : guidage intégré de la mission du premier colis à collecter.
  Future<void> guidePickup() async {
    final first = stops.cast<Map?>().firstWhere((s) => ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'].contains(s?['status']), orElse: () => null);
    if (first == null) return;
    final a = await Navigator.of(context).push<String>(MaterialPageRoute(builder: (_) => GuidanceScreen(id: '${first['id']}')));
    if (!mounted) return;
    await load();
    if (a != null && groupCollectActions.contains(a) && mounted) await collect(a);
  }

  Future<void> call(String phone) async {
    if (!await launchUrl(Uri.parse('tel:$phone'), mode: LaunchMode.externalApplication) && mounted) toast(context, 'Impossible d’ouvrir le lien.', error: true);
  }

  @override
  Widget build(BuildContext context) {
    final g = this.g;
    if (g == null) {
      return Scaffold(
        appBar: AppBar(title: const Text('Envoi groupé')),
        body: Center(
          child: error != null ? Btn('Réessayer', full: false, onPressed: load) : CircularProgressIndicator(color: C.primary),
        ),
      );
    }
    final acts = ((g['collect_actions'] as List?) ?? const []).cast<String>();
    final pk = (g['pickup'] as Map?) ?? const {};
    final toCollect = (g['to_collect_xof'] as num?) ?? 0, atDelivery = (g['to_collect_at_delivery_xof'] as num?) ?? 0;
    final list = stops;
    return Scaffold(
      appBar: AppBar(title: Text('Envoi groupé ${g['reference']}')),
      body: RefreshIndicator(
        onRefresh: load,
        child: PageBody(
          bottom: acts.isEmpty
              ? (order != null ? Btn('Enregistrer l’ordre des arrêts', key: const Key('save-order'), loading: busy == 'order', onPressed: busy == null ? saveOrder : null) : null)
              : Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    for (final a in acts)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 6),
                        child: Btn(
                          a == 'collect' ? 'Tous les colis récupérés (code + photo)' : (actionLabels[a]?.$1 ?? a),
                          key: Key('group-$a'),
                          icon: actionLabels[a]?.$2,
                          loading: busy == a,
                          onPressed: busy == null ? () => collect(a) : null,
                        ),
                      ),
                    if (order != null) Btn('Enregistrer l’ordre des arrêts', key: const Key('save-order'), kind: K.o, loading: busy == 'order', onPressed: busy == null ? saveOrder : null),
                  ],
                ),
          children: [
            Text('${g['count']} colis · total ${Fmt.xof(g['total_xof'])}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 18)),
            const SizedBox(height: 8),
            if (toCollect > 0) Alert('À la collecte : encaissez ${Fmt.xof(toCollect)} en espèces auprès de l’expéditeur.', tone: Tone.warn),
            if (atDelivery > 0) Alert('À la livraison : encaissez au total ${Fmt.xof(atDelivery)} auprès des destinataires (montant de chaque colis ci-dessous).', tone: Tone.info),
            if (((g['articles_to_collect_xof'] ?? 0) as num) > 0)
              Alert(
                key: const Key('group-articles'),
                'Articles payés à la livraison : ${Fmt.xof(g['articles_to_collect_xof'])} à encaisser auprès des destinataires, puis à remettre au vendeur.',
                tone: Tone.warn,
              ),
            if (acts.isNotEmpty)
              ProCard(
                title: 'Collecte de tous les colis',
                icon: Icons.inventory_2_outlined,
                children: [
                  Text('${pk['label'] ?? '—'}', style: const TextStyle(fontWeight: FontWeight.w700)),
                  if ('${pk['commune'] ?? ''}'.isNotEmpty) Text('${pk['commune']}', style: const TextStyle(color: C.muted)),
                  if (pk['notes'] != null) Text('Indications : ${pk['notes']}', style: const TextStyle(fontSize: 13)),
                  if (pk['contact'] != null) Text([pk['contact'], if (pk['phone'] != null) fmtPhone(pk['phone'])].join(' · '), style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      Expanded(
                        child: Btn('Suivre l’itinéraire', cfg: 'mission_route', icon: Icons.navigation_outlined, small: true, onPressed: guidePickup),
                      ),
                      if (pk['phone'] != null && AppConfig.shown('mission_call', context)) ...[
                        const SizedBox(width: 10),
                        Expanded(
                          child: Btn('Appeler', cfg: 'mission_call', icon: Icons.call_outlined, kind: K.o, small: true, onPressed: () => call('${pk['phone']}')),
                        ),
                      ],
                    ],
                  ),
                ],
              ),
            const SizedBox(height: 4),
            const Text('Arrêts de livraison', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
            const Text(
              'Classez les arrêts selon votre itinéraire avec les flèches. Un seul arrêt à la fois : terminez-le avant de partir vers le suivant.',
              style: TextStyle(color: C.muted, fontSize: 13),
            ),
            const SizedBox(height: 8),
            for (var i = 0; i < list.length; i++) _stop(list, i),
          ],
        ),
      ),
    );
  }

  Widget _stop(List<Map> list, int i) {
    final s = list[i], dr = (s['dropoff'] as Map?) ?? const {}, p = (s['parcel'] as Map?) ?? const {};
    final done = _done(s);
    bool movable(int j) => j >= 0 && j < list.length && !_done(list[j]);
    return Container(
      key: Key('stop-${s['id']}'),
      margin: const EdgeInsets.only(bottom: 10),
      decoration: BoxDecoration(
        color: C.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: s['active'] == true && ['EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'].contains(s['status']) ? C.primary : C.border),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: () async {
          await context.push('/missions/${s['id']}');
          if (mounted) await load();
        },
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 10, 4, 10),
          child: Row(
            children: [
              CircleAvatar(
                radius: 15,
                backgroundColor: done ? C.successSoft : C.primarySoft,
                child: done
                    ? const Icon(Icons.check, size: 16, color: C.success)
                    : Text(
                        '${i + 1}',
                        style: TextStyle(color: C.primary, fontWeight: FontWeight.w800),
                      ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      '${dr['label'] ?? dr['commune'] ?? '—'}',
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                    Text(
                      [if (dr['commune'] != null) dr['commune'], if (dr['contact'] != null) dr['contact'], '${p['description'] ?? ''}'].where((x) => '$x'.isNotEmpty).join(' · '),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(color: C.muted, fontSize: 13),
                    ),
                    Text(
                      [
                        Fmt.xof(s['price_xof']),
                        s['payment_mode'] == 'cash_delivery' && s['payment_status'] != 'paid' ? 'à encaisser à la livraison' : (payLabels[s['payment_mode']] ?? ''),
                        if (s['otp_required'] == true) 'code de remise',
                        if (s['article'] is Map && s['article']['status'] == 'expected')
                          'article ${Fmt.xof(s['article']['article_xof'])} : total ${Fmt.xof((s['article']['article_xof'] as num) + (s['payment_status'] != 'paid' ? ((s['article']['delivery_fee_xof'] ?? 0) as num) : 0))}',
                      ].join(' · '),
                      style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600),
                    ),
                    const SizedBox(height: 4),
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Pill(statusFr(s['status']), tone: shipmentTone('${s['status']}')),
                    ),
                  ],
                ),
              ),
              if (!done)
                Column(
                  children: [
                    IconButton(key: Key('up-$i'), tooltip: 'Monter l’arrêt ${i + 1}', icon: const Icon(Icons.keyboard_arrow_up), onPressed: movable(i - 1) ? () => move(i, -1) : null),
                    IconButton(key: Key('down-$i'), tooltip: 'Descendre l’arrêt ${i + 1}', icon: const Icon(Icons.keyboard_arrow_down), onPressed: movable(i + 1) ? () => move(i, 1) : null),
                  ],
                ),
            ],
          ),
        ),
      ),
    );
  }
}
