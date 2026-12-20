import 'dart:async';

import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/api.dart';
import '../core/contacts.dart';
import '../core/geo.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'requests.dart';
import 'sender.dart';

const articleStatus = {'expected': 'à encaisser', 'collected': 'encaissé, à vous remettre', 'handed': 'remis : confirmez dans le détail du colis', 'remitted': 'reçu', 'cancelled': 'sans objet'};
const payLabels = {'cash_delivery': 'Payer à la livraison', 'cash_pickup': 'Payer à la collecte'};

/// Colis d'un envoi groupé, saisi avant l'envoi : chaque colis garde son prix (depuis la collecte) et son mode de paiement.
class GroupParcel {
  String label = '', commune = '', notes = '';
  double? lat, lng;
  String recipient = '', phone = '', description = '';
  bool code = false;
  int? price, min;
  String payment = 'cash_delivery'; // par défaut : le destinataire paie à la livraison
  int? article; // prix de l'article encaissé par le livreur auprès du destinataire et remis au vendeur

  Map<String, dynamic> toJson() => {
    'dropoff_label': label,
    'dropoff_commune': commune,
    if (lat != null) 'dropoff_lat': lat,
    if (lng != null) 'dropoff_lng': lng,
    if (recipient.trim().isNotEmpty) 'recipient_name': recipient.trim(),
    'recipient_phone': '+225$phone',
    if (notes.trim().isNotEmpty) 'dropoff_notes': notes.trim(),
    'parcel_description': description.trim(),
    'require_delivery_code': code,
    'proposed_price_xof': price,
    'payment_mode': payment,
    if ((article ?? 0) > 0) 'article_xof': article,
  };

  GroupParcel copy() => GroupParcel()
    ..label = label
    ..commune = commune
    ..notes = notes
    ..lat = lat
    ..lng = lng
    ..recipient = recipient
    ..phone = phone
    ..description = description
    ..code = code
    ..price = price
    ..min = min
    ..payment = payment
    ..article = article;
}

/// Prix minimum d'un trajet (devis de la plateforme), jamais sous le minimum général.
Future<int?> quoteMin(Api api, double? lat, double? lng, double? dLat, double? dLng, String? vehicle, int floor) async {
  if (lat == null || lng == null || dLat == null || dLng == null) return floor > 0 ? floor : null;
  try {
    final r = await api.get('/sender/quote', {'pickup_lat': '$lat', 'pickup_lng': '$lng', 'dropoff_lat': '$dLat', 'dropoff_lng': '$dLng', 'vehicle_type': ?vehicle}) as Map;
    final m = ((r['data'] as Map)['min_price_xof'] as num?)?.toInt() ?? 0;
    return m > floor ? m : floor;
  } catch (_) {
    return floor > 0 ? floor : null; // devis indisponible : le serveur contrôle le minimum à l'envoi
  }
}

/// Envoi groupé : une collecte, plusieurs colis livrés à des adresses différentes par un seul livreur.
class GroupRequestScreen extends StatefulWidget {
  const GroupRequestScreen({super.key});
  @override
  State<GroupRequestScreen> createState() => _GroupRequestScreenState();
}

class _GroupRequestScreenState extends State<GroupRequestScreen> {
  Map? cfg;
  Object? loadErr;
  final contact = TextEditingController(), phone = TextEditingController(), notes = TextEditingController();
  String label = '', commune = '';
  double? lat, lng;
  String? vehicle;
  final parcels = <GroupParcel>[];
  bool busy = false, locating = false;
  String? err;
  Map<String, String> fields = {};

  @override
  void initState() {
    super.initState();
    final u = context.session.user;
    contact.text = '${u['name'] ?? ''}';
    phone.text = '${u['phone'] ?? '+225'}';
    load();
  }

  Map get group => (cfg?['group'] as Map?) ?? const {};
  int get maxParcels => (group['max_parcels'] as num?)?.toInt() ?? 10;
  int get floor => (cfg?['min_price_xof'] as num?)?.toInt() ?? 0;

  /// Véhicules proposés : ceux autorisés pour l'envoi groupé par le super administrateur (tous si aucune restriction).
  List<Map> get vehicles {
    final all = ((cfg?['vehicles'] as List?) ?? const []).cast<Map>();
    final allowed = (group['vehicles'] as List?)?.map((e) => '$e').toSet();
    return allowed == null || allowed.isEmpty ? all : all.where((v) => allowed.contains('${v['value']}')).toList();
  }

  Future<void> load() async {
    final api = context.session.api;
    try {
      final r = await api.get('/sender/config') as Map;
      setState(() {
        cfg = r['data'] as Map;
        loadErr = null;
        if (!vehicles.any((v) => v['value'] == vehicle)) vehicle = vehicles.isEmpty ? null : '${vehicles.first['value']}';
      });
      locate();
    } catch (e) {
      if (mounted) setState(() => loadErr = e);
    }
  }

  void setPickup(Place p) {
    label = p.label;
    commune = p.commune ?? '';
    if ((p.notes ?? '').isNotEmpty) notes.text = p.notes!;
    lat = p.hasPoint ? p.lat : null;
    lng = p.hasPoint ? p.lng : null;
  }

  Future<void> locate() async {
    setState(() => locating = true);
    try {
      final p = await locateMe(context.session.api);
      if (mounted && label.isEmpty) setState(() => setPickup(p));
    } catch (_) {
      // GPS indisponible : l'expéditeur choisit le lieu sur la carte
    } finally {
      if (mounted) setState(() => locating = false);
    }
  }

  Future<void> pickPickup() async {
    final p = await pickPlace(
      context,
      context.session.api,
      title: 'Lieu de collecte',
      initial: label.isEmpty ? null : Place(title: label, commune: commune, lat: lat ?? 0, lng: lng ?? 0, notes: notes.text),
      confirm: 'Confirmer la collecte',
    );
    if (p == null) return;
    setState(() => setPickup(p));
    _requote();
  }

  /// Collecte ou véhicule modifiés : prix minimum de chaque colis recalculé.
  Future<void> _requote() async {
    final api = context.session.api;
    for (final p in parcels) {
      final m = await quoteMin(api, lat, lng, p.lat, p.lng, vehicle, floor);
      if (!mounted) return;
      setState(() => p.min = m);
    }
  }

  Future<void> editParcel([int? i]) async {
    final p = await Navigator.of(context).push<GroupParcel>(
      MaterialPageRoute(
        fullscreenDialog: true,
        builder: (_) => ParcelEditor(initial: i == null ? null : parcels[i].copy(), number: (i ?? parcels.length) + 1, pickup: lat == null ? null : LatLng(lat!, lng!), vehicle: vehicle, floor: floor),
      ),
    );
    if (p == null || !mounted) return;
    setState(() {
      i == null ? parcels.add(p) : parcels[i] = p;
      fields = {};
      err = null;
    });
  }

  int _sum(String? mode) => parcels.where((p) => mode == null || p.payment == mode).fold(0, (a, p) => a + (p.price ?? 0));

  String? _parcelError(int i) {
    final e = fields.entries.where((f) => f.key.startsWith('parcels.$i.')).map((f) => f.value);
    final p = parcels[i];
    if (p.min != null && (p.price ?? 0) < p.min!) return 'Prix minimum pour ce trajet : ${Fmt.xof(p.min)}.';
    return e.isEmpty ? null : e.join(' ');
  }

  Future<void> submit() async {
    if (label.isEmpty) return setState(() => err = 'Choisissez le lieu de collecte.');
    if (parcels.length < 2) return setState(() => err = 'Ajoutez au moins 2 colis.');
    for (var i = 0; i < parcels.length; i++) {
      if (_parcelError(i) != null) return setState(() => err = 'Colis ${i + 1} : ${_parcelError(i)}');
    }
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    try {
      final r = await context.session.api.post('/sender/groups', {
        'pickup_label': label,
        'pickup_commune': commune.isEmpty ? label : commune,
        if (lat != null) 'pickup_lat': lat,
        if (lng != null) 'pickup_lng': lng,
        'pickup_contact': contact.text.trim(),
        'pickup_phone': phone.text.trim(),
        if (notes.text.trim().isNotEmpty) 'pickup_notes': notes.text.trim(),
        'vehicle_type': ?vehicle,
        'parcels': [for (final p in parcels) p.toJson()],
      }) as Map;
      // recherche affichée comme une livraison normale, sur la fiche du premier colis
      final lead = (((r['data'] as Map)['parcels'] as List?) ?? const []).cast<Map>().where((p) => p['position'] == 1).firstOrNull;
      if (mounted) context.pushReplacement(lead != null ? '/demandes/${lead['id']}' : '/groupes/${(r['data'] as Map)['id']}');
    } on ApiError catch (e) {
      if (mounted) {
        setState(() {
          fields = e.fields;
          err = e.fields.isEmpty ? e.message : 'Vérifiez les champs signalés.';
        });
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (cfg == null) {
      return Scaffold(
        appBar: AppBar(title: const Text('Envoi groupé')),
        body: loadErr != null ? Center(child: Btn('Réessayer', full: false, onPressed: load)) : Center(child: CircularProgressIndicator(color: C.primary)),
      );
    }
    final full = parcels.length >= maxParcels;
    return Scaffold(
      appBar: AppBar(title: const Text('Envoi groupé')),
      body: PageBody(
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            if (parcels.isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Text(
                  'Total ${Fmt.xof(_sum(null))} · à la collecte ${Fmt.xof(_sum('cash_pickup'))} · à la livraison ${Fmt.xof(_sum('cash_delivery'))}',
                  key: const Key('group-totals'),
                  textAlign: TextAlign.center,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
            Btn('Trouver un livreur pour ${parcels.length} colis', key: const Key('group-submit'), loading: busy, onPressed: parcels.length < 2 ? null : submit),
          ],
        ),
        children: [
          const Alert('Un seul livreur récupère tous vos colis ici puis les livre un par un. Chaque colis a son prix depuis le lieu de collecte et son propre paiement.', tone: Tone.info),
          const SizedBox(height: 12),
          const H('Collecte'),
          Box(
            key: const Key('group-pickup'),
            onTap: pickPickup,
            child: Row(
              children: [
                Icon(Icons.trip_origin, color: C.primary),
                const SizedBox(width: 10),
                Expanded(
                  child: locating && label.isEmpty
                      ? const Text('Recherche de votre position…', style: TextStyle(color: C.muted))
                      : Text(label.isEmpty ? 'Choisir le lieu de collecte' : label, style: const TextStyle(fontWeight: FontWeight.w600)),
                ),
                const Icon(Icons.edit_location_alt_outlined, color: C.muted),
              ],
            ),
          ),
          if (fields['pickup_label'] != null || fields['pickup_lat'] != null) Alert(fields['pickup_label'] ?? fields['pickup_lat']!, tone: Tone.error),
          Field('Nom de la personne qui remet les colis', controller: contact, error: fields['pickup_contact']),
          Field('Téléphone', controller: phone, keyboard: TextInputType.phone, error: fields['pickup_phone']),
          if (vehicles.length > 1) ...[
            const H('Véhicule'),
            Chips<String>(
              items: {for (final v in vehicles) '${v['value']}': '${v['label']}'},
              value: vehicle ?? '',
              onChanged: (v) {
                setState(() => vehicle = v);
                _requote();
              },
            ),
            const SizedBox(height: 12),
          ],
          H('Colis (${parcels.length}/$maxParcels)'),
          for (var i = 0; i < parcels.length; i++) _parcelTile(i),
          if (!full) Btn(parcels.isEmpty ? 'Ajouter le premier colis' : 'Ajouter un colis', key: const Key('group-add'), kind: K.o, icon: Icons.add, onPressed: () => editParcel()),
          if (full) Alert('Maximum $maxParcels colis par envoi groupé.', tone: Tone.neutral),
          if (fields['parcels'] != null) Alert(fields['parcels']!, tone: Tone.error),
          if (err != null)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Alert(err!, tone: Tone.error),
            ),
        ],
      ),
    );
  }

  Widget _parcelTile(int i) {
    final p = parcels[i], e = _parcelError(i);
    return Box(
      key: Key('parcel-$i'),
      onTap: () => editParcel(i),
      padding: const EdgeInsets.fromLTRB(14, 10, 4, 10),
      child: Row(
        children: [
          CircleAvatar(
            radius: 15,
            backgroundColor: C.primarySoft,
            child: Text(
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
                  p.label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
                Text(
                  [if (p.recipient.isNotEmpty) p.recipient, '+225 ${p.phone}', p.description].join(' · '),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(color: C.muted, fontSize: 13),
                ),
                Text('${Fmt.xof(p.price)} · ${payLabels[p.payment]}', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
                if (e != null) Text(e, style: const TextStyle(color: C.error, fontSize: 12.5)),
              ],
            ),
          ),
          IconButton(
            tooltip: 'Retirer le colis ${i + 1}',
            icon: const Icon(Icons.delete_outline, color: C.muted),
            onPressed: () => setState(() {
              parcels.removeAt(i);
              fields = {};
            }),
          ),
        ],
      ),
    );
  }
}

/// Saisie d'un colis : adresse de livraison, destinataire, contenu, prix (minimum du trajet depuis la collecte) et paiement.
class ParcelEditor extends StatefulWidget {
  const ParcelEditor({super.key, this.initial, required this.number, this.pickup, this.vehicle, this.floor = 0});
  final GroupParcel? initial;
  final int number;
  final LatLng? pickup;
  final String? vehicle;
  final int floor;
  @override
  State<ParcelEditor> createState() => _ParcelEditorState();
}

class _ParcelEditorState extends State<ParcelEditor> {
  late final GroupParcel p = widget.initial ?? GroupParcel();
  late final name = TextEditingController(text: p.recipient), phone = TextEditingController(text: p.phone), desc = TextEditingController(text: p.description);
  late final price = TextEditingController(text: p.price == null ? '' : '${p.price}');
  late final article = TextEditingController(text: p.article == null ? '' : '${p.article}');
  late bool withArticle = (p.article ?? 0) > 0;
  Map<String, String> e = {};

  int get _article => int.tryParse(article.text) ?? 0;

  int get _typed => int.tryParse(price.text) ?? 0;

  Future<void> pickDropoff() async {
    final cur = p.label.isEmpty ? null : Place(title: p.label, commune: p.commune, lat: p.lat ?? 0, lng: p.lng ?? 0, notes: p.notes);
    final r = await pickPlace(context, context.session.api, title: 'Livraison du colis ${widget.number}', initial: cur, near: widget.pickup, search: cur == null, confirm: 'Confirmer la livraison');
    if (r == null || !mounted) return;
    setState(() {
      p.label = r.label;
      p.commune = r.commune ?? '';
      p.notes = r.notes ?? '';
      p.lat = r.hasPoint ? r.lat : null;
      p.lng = r.hasPoint ? r.lng : null;
      e.remove('dropoff');
    });
    final m = await quoteMin(context.session.api, widget.pickup?.latitude, widget.pickup?.longitude, p.lat, p.lng, widget.vehicle, widget.floor);
    if (!mounted) return;
    setState(() {
      p.min = m;
    });
  }

  void save() {
    final digits = phone.text.replaceAll(RegExp(r'\D'), '');
    final errs = <String, String>{
      if (p.label.isEmpty) 'dropoff': 'Choisissez le lieu de livraison.',
      if (digits.length != 10) 'phone': 'Numéro à 10 chiffres.',
      if (desc.text.trim().isEmpty) 'desc': 'Décrivez le colis.',
      if (price.text.isEmpty) 'price': 'Proposez un prix.' else if (p.min != null && _typed < p.min!) 'price': 'Minimum pour ce trajet : ${Fmt.xof(p.min)}.',
      if (withArticle && _article <= 0) 'article': 'Indiquez le prix de l’article.',
    };
    if (errs.isNotEmpty) return setState(() => e = errs);
    p
      ..recipient = name.text.trim()
      ..phone = digits
      ..description = desc.text.trim()
      ..price = _typed
      ..article = withArticle && AppConfig.on('article_cod', context) ? _article : null;
    Navigator.pop(context, p);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('Colis ${widget.number}')),
    body: PageBody(
      bottom: Btn('Enregistrer le colis', key: const Key('parcel-save'), onPressed: save),
      children: [
        const H('Livraison'),
        Box(
          key: const Key('parcel-dropoff'),
          onTap: pickDropoff,
          child: Row(
            children: [
              Icon(Icons.location_on_outlined, color: C.primary),
              const SizedBox(width: 10),
              Expanded(
                child: Text(p.label.isEmpty ? 'Choisir le lieu de livraison' : p.label, style: const TextStyle(fontWeight: FontWeight.w600)),
              ),
              const Icon(Icons.chevron_right, color: C.muted),
            ],
          ),
        ),
        if (e['dropoff'] != null) Alert(e['dropoff']!, tone: Tone.error),
        Field('Nom du destinataire (facultatif)', key: const Key('parcel-name'), controller: name),
        Field(
          'Téléphone du destinataire',
          key: const Key('parcel-phone'),
          controller: phone,
          required: true,
          prefix: '+225',
          keyboard: TextInputType.phone,
          hint: '07 00 00 00 00',
          formatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(10)],
          error: e['phone'],
          suffix: ContactButton(
            onPicked: (n, ph) => setState(() {
              phone.text = ph;
              if (n != null && name.text.trim().isEmpty) name.text = n;
            }),
          ),
        ),
        Field('Description du colis', key: const Key('parcel-desc'), controller: desc, hint: 'Ex. Carton de vêtements', error: e['desc']),
        SwitchListTile(
          contentPadding: EdgeInsets.zero,
          value: p.code,
          onChanged: (v) => setState(() => p.code = v),
          title: const Text('Code de remise'),
          subtitle: const Text('Le destinataire donne un code au livreur pour recevoir le colis.'),
        ),
        const H('Proposez votre prix pour ce colis'),
        PriceBox(
          controller: price,
          error: e['price'],
          min: p.min == null ? null : 'Minimum pour ce trajet : ${Fmt.xof(p.min)}',
          onStep: (d) => setState(() => price.text = '${stepPrice(_typed, d, p.min ?? 0)}'),
        ),
        const H('Paiement de ce colis'),
        // mode de paiement désactivé depuis le tableau de bord : on bascule sur l'autre
        ..._fixPay(p, context),
        for (final m in payLabels.entries.where((m) => AppConfig.on(m.key == 'cash_pickup' ? 'pay_pickup' : 'pay_delivery', context)))
          Choice(
            key: Key('pay-${m.key}'),
            title: m.value,
            subtitle: m.key == 'cash_pickup' ? 'Espèces remises au livreur à la collecte.' : 'Le destinataire paie le livreur à la remise.',
            selected: p.payment == m.key,
            onTap: () => setState(() => p.payment = m.key),
          ),
        if (AppConfig.on('article_cod', context)) ...[
          SwitchListTile(
            key: const Key('parcel-article-toggle'),
            contentPadding: EdgeInsets.zero,
            value: withArticle,
            onChanged: (v) => setState(() => withArticle = v),
            title: const Text('Le destinataire paie l’article au livreur'),
            subtitle: const Text('Le livreur encaisse le prix de l’article et vous le remet.'),
          ),
          if (withArticle) ...[
            Field(
              'Prix de l’article à encaisser',
              key: const Key('parcel-article'),
              controller: article,
              keyboard: TextInputType.number,
              hint: 'Ex. 15000 (en F CFA)',
              formatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(9)],
              error: e['article'],
              onChanged: (_) => setState(() {}),
            ),
            if (_article > 0)
              Alert(
                'Le destinataire remet au livreur ${Fmt.xof(_article + (p.payment == 'cash_delivery' ? _typed : 0))}'
                '${p.payment == 'cash_delivery' ? ' (article ${Fmt.xof(_article)} + livraison ${Fmt.xof(_typed)})' : ' (prix de l’article)'}.',
                tone: Tone.info,
              ),
          ],
        ],
      ],
    ),
  );
}

/// Mode de paiement désactivé depuis le tableau de bord : le colis bascule sur l'autre mode (évalué avant les choix).
List<Widget> _fixPay(dynamic p, BuildContext context) {
  if (!AppConfig.on(p.payment == 'cash_pickup' ? 'pay_pickup' : 'pay_delivery', context)) p.payment = p.payment == 'cash_pickup' ? 'cash_delivery' : 'cash_pickup';
  return const [];
}

const _groupStatus = {
  'searching': ('Recherche d’un livreur', Tone.warn),
  'matched': ('Livreur trouvé', Tone.success),
  'expired': ('Aucun livreur trouvé', Tone.neutral),
  'cancelled': ('Annulé', Tone.error),
};

/// Suivi d'un envoi groupé : recherche et contre-offres sur le total, puis livreur, code de collecte et colis dans l'ordre des arrêts.
class GroupScreen extends StatefulWidget {
  const GroupScreen({super.key, required this.id});
  final String id;
  @override
  State<GroupScreen> createState() => _GroupScreenState();
}

class _GroupScreenState extends State<GroupScreen> {
  Map? d;
  Object? error;
  Timer? _poll, _tick;
  bool busy = false;
  final Set<String> _gone = {};
  final Map<String, int> _leftMs = {};

  @override
  void initState() {
    super.initState();
    load();
    var n = 0;
    _poll = Timer.periodic(const Duration(seconds: 2), (_) {
      final st = d?['status'];
      final done = ((d?['parcels'] as List?) ?? const []).every((p) => ['DELIVERED', 'CANCELLED', 'RETURNED', null].contains((p as Map)['shipment']?['status']) || p['status'] != 'matched');
      if (st == 'searching' || (st == 'matched' && !done && n++ % 3 == 0)) load();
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
  void dispose() {
    _poll?.cancel();
    _tick?.cancel();
    super.dispose();
  }

  void _sync(Map data) {
    final ids = <String>{};
    for (final o in ((data['counters'] as List?) ?? const []).cast<Map>()) {
      final id = '${o['id']}';
      ids.add(id);
      final left = ((o['seconds_left'] as num?)?.toInt() ?? 0) * 1000;
      final cur = _leftMs[id];
      if (cur == null ? !_gone.contains(id) : left < cur) _leftMs[id] = left;
    }
    _leftMs.removeWhere((id, _) => !ids.contains(id));
  }

  Future<void> load() async {
    try {
      final r = await context.session.api.get('/sender/groups/${widget.id}') as Map;
      final data = r['data'] as Map;
      // recherche en cours ou relance : même écran qu'une livraison normale (fiche du premier colis)
      final lead = ((data['parcels'] as List?) ?? const []).cast<Map>().where((p) => p['position'] == 1).firstOrNull;
      if (['searching', 'expired'].contains(data['status']) && lead != null && mounted) {
        _poll?.cancel();
        context.pushReplacement('/demandes/${lead['id']}');
        return;
      }
      if (mounted) {
        setState(() {
          d = r['data'] as Map;
          _sync(d!);
          error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<void> post(String path, Map body, String ok) async {
    setState(() => busy = true);
    final r = await act(context, () => context.session.api.post('/sender/groups/${widget.id}$path', body), success: ok);
    if (r is Map && r['data'] is Map && mounted) {
      setState(() {
        d = r['data'] as Map;
        _sync(d!);
      });
    }
    if (mounted) setState(() => busy = false);
  }

  Future<void> raise() async {
    final cur = (d!['total_xof'] as num).toInt(), min = (d!['min_total_xof'] as num?)?.toInt();
    final ctl = TextEditingController(text: '${cur + 500}');
    final v = await showDialog<int>(
      context: context,
      builder: (x) => AlertDialog(
        title: Text(d!['status'] == 'expired' ? 'Relancer la recherche' : 'Augmenter le total'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text('Total actuel : ${Fmt.xof(cur)}. La hausse est répartie sur les colis au prorata de leur prix.'),
            if (min != null) Text('Minimum : ${Fmt.xof(min)}.', style: const TextStyle(color: C.muted)),
            const SizedBox(height: 12),
            Field('Nouveau total (F CFA)', controller: ctl, keyboard: TextInputType.number, formatters: [FilteringTextInputFormatter.digitsOnly]),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x), child: const Text('Annuler')),
          FilledButton(onPressed: () => Navigator.pop(x, int.tryParse(ctl.text)), child: const Text('Valider')),
        ],
      ),
    );
    if (v != null && mounted) await post('/raise', {'price_xof': v}, 'Nouveau total proposé aux livreurs.');
  }

  Future<void> cancel() async {
    final reason = await askCancelReason(context);
    if (reason != null && mounted) await post('/cancel', {if (reason.isNotEmpty) 'reason': reason}, 'Envoi groupé annulé.');
  }

  @override
  Widget build(BuildContext context) {
    final d = this.d;
    if (d == null) {
      return Scaffold(
        appBar: AppBar(title: const Text('Envoi groupé')),
        body: Center(
          child: error != null ? Btn('Réessayer', full: false, onPressed: load) : CircularProgressIndicator(color: C.primary),
        ),
      );
    }
    final st = _groupStatus[d['status']] ?? ('${d['status']}', Tone.neutral);
    final counters = [
      for (final o in ((d['counters'] as List?) ?? const []).cast<Map>())
        if ((_leftMs['${o['id']}'] ?? 0) > 0) o,
    ];
    final courier = d['courier'] as Map?;
    final parcels = ((d['parcels'] as List?) ?? const []).cast<Map>();
    return Scaffold(
      appBar: AppBar(title: Text('Envoi groupé ${d['reference']}')),
      body: RefreshIndicator(
        onRefresh: load,
        child: PageBody(
          children: [
            Row(
              children: [
                Flexible(
                  child: FittedBox(
                    fit: BoxFit.scaleDown,
                    alignment: Alignment.centerLeft,
                    child: Pill(st.$1, tone: st.$2),
                  ),
                ),
                const SizedBox(width: 8),
                Text('${parcels.length} colis', style: const TextStyle(fontWeight: FontWeight.w700)),
              ],
            ),
            const SizedBox(height: 12),
            Box(
              child: Column(
                children: [
                  KV('Total', Fmt.xof(d['total_xof']), bold: true),
                  KV('À payer à la collecte', Fmt.xof(d['cash_pickup_xof'])),
                  KV('Payé à la livraison', Fmt.xof(d['cash_delivery_xof'])),
                  if (((d['article_xof'] ?? 0) as num) > 0) KV('Articles payés à la livraison', Fmt.xof(d['article_xof'])),
                  if (d['vehicle_label'] != null) KV('Véhicule', '${d['vehicle_label']}'),
                  KV('Collecte', '${(d['pickup'] as Map?)?['label'] ?? ''}'),
                ],
              ),
            ),
            if (d['status'] == 'searching') ...[
              Alert('Recherche d’un livreur pour tous les colis… ${(d['search'] as Map?)?['couriers_contacted'] ?? 0} livreur(s) contacté(s).', tone: Tone.warn),
              const SizedBox(height: 8),
              for (final o in counters)
                CounterCard(
                  offer: o,
                  leftMs: _leftMs['${o['id']}'] ?? 0,
                  busy: busy,
                  onAccept: () => post('/counters/${o['id']}/accept', {}, 'Contre-offre acceptée.'),
                  onReject: () => post('/counters/${o['id']}/reject', {}, 'Contre-offre refusée.'),
                ),
              if (d['price_locked'] != true) Btn('Augmenter le total', kind: K.o, icon: Icons.trending_up, onPressed: busy ? null : raise),
            ],
            if (d['status'] == 'expired') ...[
              const Alert('Aucun livreur n’a accepté. Relancez avec un total plus élevé.', tone: Tone.neutral),
              const SizedBox(height: 8),
              Btn('Relancer la recherche', icon: Icons.refresh, onPressed: busy ? null : raise),
            ],
            if (courier != null)
              Box(
                child: Row(
                  children: [
                    Icon(Icons.delivery_dining, color: C.primary),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text([courier['name'], courier['vehicle_label'] ?? courier['vehicle']].where((x) => x != null).join(' · '), style: const TextStyle(fontWeight: FontWeight.w700)),
                    ),
                  ],
                ),
              ),
            if (d['pickup_code'] != null)
              Box(
                color: C.infoSoft,
                child: Column(
                  children: [
                    Text('Code de collecte (tous les colis)', style: TextStyle(color: C.plum)),
                    const SizedBox(height: 6),
                    CopyCode('${d['pickup_code']}', size: 28, what: 'Code de collecte'),
                    const Text('Donnez-le au livreur quand il récupère les colis.', style: TextStyle(color: C.muted, fontSize: 12)),
                  ],
                ),
              ),
            H(d['status'] == 'matched' ? 'Colis dans l’ordre de livraison' : 'Colis'),
            for (final p in parcels) _parcel(p),
            if (d['can_cancel'] == true) ...[const SizedBox(height: 8), Btn('Annuler l’envoi groupé', key: const Key('group-cancel'), kind: K.r, icon: Icons.close, onPressed: busy ? null : cancel)],
          ],
        ),
      ),
    );
  }

  Widget _parcel(Map p) {
    final s = p['shipment'] as Map?, dr = (p['dropoff'] as Map?) ?? const {};
    final label = s != null ? (shipStatusFr[s['status']] ?? '${s['status']}') : (_groupStatus[p['status']]?.$1 ?? '${p['status']}');
    final tone = s != null ? shipmentTone('${s['status']}') : (_groupStatus[p['status']]?.$2 ?? Tone.neutral);
    return Box(
      onTap: () => context.push('/demandes/${p['id']}'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              CircleAvatar(
                radius: 14,
                backgroundColor: C.primarySoft,
                child: Text(
                  '${p['stop'] ?? p['position']}',
                  style: TextStyle(color: C.primary, fontWeight: FontWeight.w800, fontSize: 13),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  '${dr['label'] ?? ''}',
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          FittedBox(
            fit: BoxFit.scaleDown,
            child: Pill(label, tone: tone),
          ),
          const SizedBox(height: 4),
          Text(
            [if (dr['recipient'] != null) dr['recipient'], '${p['description'] ?? ''}', '${Fmt.xof(p['price_xof'])} · ${payLabels[p['payment_mode']] ?? ''}'].join(' · '),
            style: const TextStyle(color: C.muted, fontSize: 13),
          ),
          if (p['article'] != null) ...[
            const SizedBox(height: 4),
            Text(
              'Article ${Fmt.xof(p['article']['article_xof'])} · le destinataire remet ${Fmt.xof(p['article']['total_xof'])} · ${articleStatus[p['article']['status']] ?? ''}',
              style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13),
            ),
          ],
          if (p['delivery_code'] != null) ...[const SizedBox(height: 6), Text('Code de remise : ${p['delivery_code']}', style: const TextStyle(fontWeight: FontWeight.w800, letterSpacing: 2))],
        ],
      ),
    );
  }
}
