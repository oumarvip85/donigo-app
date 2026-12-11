import 'dart:async';

import 'package:flutter/services.dart';
import 'package:latlong2/latlong.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/files.dart';
import '../core/geo.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'sender.dart';

const _reqStatus = {
  'searching': ('Recherche d’un livreur', Tone.warn),
  'matched': ('Livreur trouvé', Tone.success),
  'expired': ('Aucun livreur trouvé', Tone.neutral),
  'cancelled': ('Annulée', Tone.error),
};
const _shipStatus = shipStatusFr;
const _veh = {'foot': 'À pied', 'bike': 'Vélo', 'moto': 'Moto', 'car': 'Voiture', 'van': 'Camionnette'};
const _pay = {'cash_pickup': 'Espèces à la collecte', 'cash_delivery': 'Espèces à la livraison', 'prepaid': 'Payé en ligne'};

String _dist(num? m) => m == null ? '—' : (m < 1000 ? '${m.round()} m' : '${(m / 1000).toStringAsFixed(1).replaceAll('.', ',')} km');

Future<void> _open(BuildContext context, String url) async {
  if (!await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication) && context.mounted) {
    toast(context, 'Impossible d’ouvrir le lien.', error: true);
  }
}

/// Accueil expéditeur (C06) : envoyer un colis, suivre une livraison, livraison en cours, dernières demandes.
class SenderHomeScreen extends StatelessWidget {
  const SenderHomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final personal = s.stage.name == 'personal';
    final track = TextEditingController();
    return Scaffold(
      appBar: AppBar(
        automaticallyImplyLeading: false,
        title: Text(personal ? 'Bonjour ${s.user['first_name'] ?? s.user['name'] ?? ''}' : 'Livreur à la demande'),
        leading: personal ? null : IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/aujourdhui')),
        actions: [
          IconButton(tooltip: 'Notifications', icon: const Icon(Icons.notifications_outlined), onPressed: () => context.push('/alertes')),
          IconButton(tooltip: 'Aide', icon: const Icon(Icons.help_outline), onPressed: () => context.push('/aide')),
        ],
      ),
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
          return PageBody(
            children: [
              Container(
                margin: const EdgeInsets.only(bottom: 12),
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  gradient: const LinearGradient(colors: [C.plum, C.heroEnd]),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Où souhaitez-vous envoyer votre colis ?',
                      style: TextStyle(color: Colors.white, fontSize: 20, fontWeight: FontWeight.w800),
                    ),
                    const SizedBox(height: 4),
                    const Text('Proposez votre prix : les livreurs disponibles les plus proches reçoivent la demande, acceptent ou proposent un autre prix.', style: TextStyle(color: Colors.white)),
                    const SizedBox(height: 12),
                    if (cfg['open'] == true)
                      Btn('Envoyer un colis', icon: Icons.add, onPressed: () => context.push('/demandes/nouvelle'))
                    else
                      const Alert('Service de livreurs à la demande pas encore ouvert. Revenez bientôt.', tone: Tone.info),
                  ],
                ),
              ),
              Row(
                children: [
                  Expanded(
                    child: TextField(
                      controller: track,
                      decoration: const InputDecoration(labelText: 'Suivre un envoi (référence)', prefixIcon: Icon(Icons.search)),
                      onSubmitted: (v) => v.trim().isEmpty ? null : context.push('/livraisons?q=${Uri.encodeComponent(v.trim())}'),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Btn('Suivre', kind: K.o, full: false, onPressed: () => track.text.trim().isEmpty ? null : context.push('/livraisons?q=${Uri.encodeComponent(track.text.trim())}')),
                ],
              ),
              const SizedBox(height: 8),
              if (active.isNotEmpty) ...[H('En cours (${active.length})'), for (final r in active.take(3)) DeliveryTile(r)],
              Row(
                children: [
                  const Expanded(child: H('Dernières demandes')),
                  if (rows.isNotEmpty) TextButton(onPressed: () => context.go('/livraisons'), child: const Text('Voir toutes')),
                ],
              ),
              if (rows.isEmpty)
                Empty(
                  title: 'Aucune livraison',
                  text: 'Vos envois apparaîtront ici avec leur suivi.',
                  icon: Icons.local_shipping_outlined,
                  action: cfg['open'] == true ? Btn('Envoyer mon premier colis', full: false, onPressed: () => context.push('/demandes/nouvelle')) : null,
                ),
              for (final r in rows.where((x) => !active.any((y) => y['id'] == x['id'])).take(5)) DeliveryTile(r),
            ],
          );
        },
      ),
    );
  }
}

/// Nouvelle demande : collecte (position GPS), livraison, colis, moment, prix proposé, paiement.
class NewRequestScreen extends StatefulWidget {
  const NewRequestScreen({super.key, this.from});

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
    ])
      k: TextEditingController(),
  };
  Map? cfg;
  Object? loadErr;
  String size = 'small', pay = 'cash_delivery';
  bool fragile = false, later = false, busy = false, locating = false, code = false, remember = false;
  int step = 0;
  String? vehicle = 'moto';
  GeoConfig? geo;
  String? category;
  double? dLat, dLng;
  double? lat, lng;
  int? accuracy;
  DateTime? when;
  Map<String, String> fields = {};
  String? err;

  @override
  void initState() {
    super.initState();
    final u = context.session.user;
    c['pickup_contact']!.text = '${u['name'] ?? ''}';
    c['pickup_phone']!.text = '${u['phone'] ?? '+225'}';
    load();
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
          lat = (p['lat'] as num?)?.toDouble();
          lng = (p['lng'] as num?)?.toDouble();
          c['dropoff_label']!.text = '${d['label']}';
          c['dropoff_commune']!.text = '${d['commune']}';
          c['recipient_name']!.text = '${d['recipient'] ?? ''}';
          c['recipient_phone']!.text = _local('${d['phone'] ?? ''}');
          if (prev['vehicle_type'] != null) vehicle = '${prev['vehicle_type']}';
          c['dropoff_notes']!.text = '${d['notes'] ?? ''}';
          dLat = (d['lat'] as num?)?.toDouble();
          dLng = (d['lng'] as num?)?.toDouble();
          c['parcel_description']!.text = '${pa['description'] ?? ''}';
          size = '${pa['size'] ?? 'small'}';
          fragile = pa['fragile'] == true;
          category = (prev['content'] as Map?)?['category'] as String?;
          code = prev['delivery_code_required'] == true;
        }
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
    lat = (a['lat'] as num?)?.toDouble();
    lng = (a['lng'] as num?)?.toDouble();
    accuracy = null;
  }

  void useDropoff(Map a) {
    c['dropoff_label']!.text = [a['address'], if (a['landmark'] != null) a['landmark']].join(', ');
    c['dropoff_commune']!.text = '${a['commune']}';
    if (a['notes'] != null) c['dropoff_notes']!.text = '${a['notes']}';
    dLat = (a['lat'] as num?)?.toDouble();
    dLng = (a['lng'] as num?)?.toDouble();
  }

  void useRecipient(Map r) {
    c['recipient_name']!.text = '${r['name']}';
    c['recipient_phone']!.text = _local('${r['phone']}');
    if (r['address'] != null) c['dropoff_label']!.text = [r['address'], if (r['landmark'] != null) r['landmark']].join(', ');
    if (r['commune'] != null) c['dropoff_commune']!.text = '${r['commune']}';
    if (r['notes'] != null) c['dropoff_notes']!.text = '${r['notes']}';
    if (r['address'] != null) {
      dLat = (r['lat'] as num?)?.toDouble();
      dLng = (r['lng'] as num?)?.toDouble();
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
  Future<void> autoLocate(Map? home) async {
    setState(() => locating = true);
    try {
      final p = await locateMe(context.session.api);
      if (mounted && c['pickup_label']!.text.isEmpty) setState(() => setPickup(p));
    } catch (e) {
      if (!mounted) return;
      if (home != null && c['pickup_label']!.text.isEmpty) {
        setState(() => usePickup(home));
      } else {
        toast(context, '$e', error: true);
      }
    } finally {
      if (mounted) setState(() => locating = false);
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
  }

  Place? _current(String k, double? la, double? ln) =>
      c['${k}_label']!.text.isEmpty ? null : Place(title: c['${k}_label']!.text, commune: c['${k}_commune']!.text, lat: la ?? 0, lng: ln ?? 0, notes: c['${k}_notes']!.text);

  Future<void> pickPickup() async {
    final p = await pickPlace(context, context.session.api, title: 'Lieu de collecte', initial: _current('pickup', lat, lng), confirm: 'Confirmer la collecte');
    if (p != null) setState(() => setPickup(p));
  }

  Future<void> pickDropoff() async {
    final cur = _current('dropoff', dLat, dLng);
    final p = await pickPlace(
      context,
      context.session.api,
      title: 'Lieu de livraison',
      initial: cur,
      near: lat != null ? LatLng(lat!, lng!) : null,
      search: cur == null,
      confirm: 'Confirmer la livraison',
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
    if (later && when == null) return setState(() => err = 'Choisissez la date et l’heure de collecte.');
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
        'scheduled_at': later ? when!.toUtc().toIso8601String() : null,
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
        if (k.any((x) => x.startsWith('pickup_l') || x.startsWith('pickup_c') && x != 'pickup_contact' || x.startsWith('dropoff_l') || x.startsWith('dropoff_c') || x == 'vehicle_type')) {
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

  static const _vehImg = {'bike': 'assets/vehicles/bike.png', 'moto': 'assets/vehicles/moto.png', 'car': 'assets/vehicles/car.png', 'van': 'assets/vehicles/van.png'};
  List get _vehicles => (cfg?['vehicles'] as List?) ?? const [];
  String get _vehLabel => '${_vehicles.cast<Map?>().firstWhere((v) => v?['value'] == vehicle, orElse: () => null)?['label'] ?? ''}';
  String get _recipientPhone => '+225${c['recipient_phone']!.text.replaceAll(RegExp(r'\D'), '')}';

  void next() {
    if (step == 0) {
      if (c['pickup_label']!.text.isEmpty) return setState(() => err = 'Choisissez le lieu de collecte.');
      if (c['dropoff_label']!.text.isEmpty) return setState(() => err = 'Choisissez le lieu de livraison.');
      if (vehicle == null) return setState(() => err = 'Choisissez le type de véhicule.');
    } else if (step == 1) {
      final e = <String, String>{};
      if (c['recipient_phone']!.text.replaceAll(RegExp(r'\D'), '').length != 10) e['recipient_phone'] = 'Saisissez les 10 chiffres du numéro.';
      if (c['parcel_description']!.text.trim().isEmpty) e['parcel_description'] = 'Indiquez la nature du colis.';
      if (e.isNotEmpty) return setState(() => fields = e);
    }
    setState(() {
      err = null;
      fields = {};
      step++;
    });
  }

  void prev() => step == 0 ? back(context, '/expedier') : setState(() => (step--, err = null));

  Future<void> editContact() async {
    final n = TextEditingController(text: c['pickup_contact']!.text), t = TextEditingController(text: c['pickup_phone']!.text);
    final ok = await showDialog<bool>(
      context: context,
      builder: (x) => AlertDialog(
        title: const Text('Remis au livreur par'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Field('Nom', controller: n, required: true),
            Field('Téléphone', controller: t, required: true, keyboard: TextInputType.phone),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Annuler')),
          FilledButton(onPressed: () => Navigator.pop(x, true), child: const Text('Valider')),
        ],
      ),
    );
    if (ok == true) setState(() => (c['pickup_contact']!.text = n.text.trim(), c['pickup_phone']!.text = t.text.trim()));
  }

  Widget _vehicleCard(Map v) {
    final sel = vehicle == v['value'];
    return Expanded(
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 4),
        child: InkWell(
          borderRadius: BorderRadius.circular(14),
          onTap: () => setState(() => (vehicle = '${v['value']}', err = null)),
          child: AnimatedContainer(
            duration: const Duration(milliseconds: 150),
            padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 4),
            decoration: BoxDecoration(
              color: sel ? C.primarySoft : C.surface,
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: sel ? C.primary : C.border, width: sel ? 2 : 1),
            ),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                if (_vehImg[v['value']] != null) Image.asset(_vehImg[v['value']]!, width: 56, height: 56, excludeFromSemantics: true),
                const SizedBox(height: 4),
                FittedBox(
                  fit: BoxFit.scaleDown,
                  child: Text(
                    '${v['label']}',
                    style: TextStyle(fontWeight: sel ? FontWeight.w800 : FontWeight.w600, color: sel ? C.primaryDark : C.text),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  /// Rappel compact des étapes précédentes, avec retour pour modifier.
  Widget _recap({bool full = false}) => Box(
    padding: const EdgeInsets.fromLTRB(12, 8, 4, 8),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            if (_vehImg[vehicle] != null) Image.asset(_vehImg[vehicle]!, width: 36, height: 36),
            const SizedBox(width: 8),
            Expanded(
              child: Text(_vehLabel, style: const TextStyle(fontWeight: FontWeight.w800)),
            ),
            TextButton(onPressed: () => setState(() => step = 0), child: const Text('Modifier')),
          ],
        ),
        _mini(C.success, c['pickup_label']!.text, c['pickup_commune']!.text),
        _mini(C.primary, c['dropoff_label']!.text, c['dropoff_commune']!.text),
        if (full) ...[
          const Divider(),
          Row(
            children: [
              Expanded(
                child: Text([if (c['recipient_name']!.text.trim().isNotEmpty) c['recipient_name']!.text.trim(), _recipientPhone].join(' · '), style: const TextStyle(fontWeight: FontWeight.w600)),
              ),
              TextButton(onPressed: () => setState(() => step = 1), child: const Text('Modifier')),
            ],
          ),
          Text([c['parcel_description']!.text.trim(), if (fragile) 'fragile'].join(' · '), style: const TextStyle(color: C.muted)),
        ],
        Row(
          children: [
            const Icon(Icons.person_outline, size: 16, color: C.muted),
            const SizedBox(width: 4),
            Expanded(
              child: Text(
                'Remis par ${c['pickup_contact']!.text} · ${c['pickup_phone']!.text}',
                style: TextStyle(color: fields['pickup_contact'] != null || fields['pickup_phone'] != null ? C.error : C.muted, fontSize: 13),
              ),
            ),
            TextButton(onPressed: editContact, child: const Text('Changer')),
          ],
        ),
      ],
    ),
  );

  Widget _mini(Color col, String t, String sub) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 3),
    child: Row(
      children: [
        Container(
          width: 10,
          height: 10,
          decoration: BoxDecoration(color: col, shape: BoxShape.circle),
        ),
        const SizedBox(width: 10),
        Expanded(child: Text(sub.isEmpty ? t : '$t · $sub', maxLines: 1, overflow: TextOverflow.ellipsis)),
      ],
    ),
  );

  Widget _payTile(String value, String label, bool available) => CheckboxListTile(
    contentPadding: EdgeInsets.zero,
    controlAffinity: ListTileControlAffinity.leading,
    activeColor: C.primary,
    value: pay == value,
    onChanged: available ? (v) => setState(() => pay = value) : null,
    title: Text(label),
    subtitle: available ? null : const Text('Indisponible pour le moment'),
  );

  List<Widget> _step0() => [
    if (geo?.available == true) ...[RouteMap(cfg: geo!, from: lat != null ? LatLng(lat!, lng!) : null, to: dLat != null ? LatLng(dLat!, dLng!) : null, height: 190), const SizedBox(height: 8)],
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
            caption: 'Livraison',
            text: c['dropoff_label']!.text.isEmpty ? 'Où livrer le colis ?' : c['dropoff_label']!.text,
            sub: c['dropoff_commune']!.text,
            error: fields['dropoff_label'] ?? fields['dropoff_commune'] ?? fields['dropoff_lat'],
            onTap: pickDropoff,
          ),
        ],
      ),
    ),
    const H('Type de véhicule'),
    Row(children: [for (final v in _vehicles) _vehicleCard(v as Map)]),
    if (fields['vehicle_type'] != null) Text(fields['vehicle_type']!, style: const TextStyle(color: C.error)),
    const Padding(
      padding: EdgeInsets.only(top: 6),
      child: Text('Seuls les livreurs équipés de ce véhicule reçoivent la demande.', style: TextStyle(color: C.muted, fontSize: 13)),
    ),
  ];

  List<Widget> _step1() => [
    _recap(),
    _section('Destinataire'),
    Align(
      alignment: Alignment.centerLeft,
      child: TextButton.icon(
        icon: const Icon(Icons.people_outline, size: 18),
        label: const Text('Choisir un destinataire enregistré'),
        onPressed: () async {
          final r = await context.push<Map>('/destinataires?choisir=1');
          if (r != null) setState(() => useRecipient(r));
        },
      ),
    ),
    Field('Nom du destinataire (facultatif)', controller: c['recipient_name'], error: fields['recipient_name']),
    Field(
      'Téléphone du destinataire',
      controller: c['recipient_phone'],
      required: true,
      prefix: '+225',
      keyboard: TextInputType.phone,
      hint: '07 00 00 00 00',
      formatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(10)],
      error: fields['recipient_phone'],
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
    Field('Nature du colis (contenu)', controller: c['parcel_description'], required: true, hint: 'Ex. 2 chemises, un dossier', error: fields['parcel_description']),
    Align(
      alignment: Alignment.centerLeft,
      child: TextButton.icon(onPressed: restrictions, icon: const Icon(Icons.block, size: 18), label: const Text('Voir les objets interdits')),
    ),
  ];

  List<Widget> _step2() {
    final modes = {for (final m in (cfg!['payment_modes'] as List)) '${m['value']}': m as Map};
    return [
      _recap(full: true),
      _section('Votre prix'),
      Field(
        'Prix proposé (F CFA)',
        controller: c['price'],
        required: true,
        keyboard: TextInputType.number,
        formatters: [FilteringTextInputFormatter.digitsOnly],
        help: cfg!['min_price_xof'] != null ? 'Minimum ${Fmt.xof(cfg!['min_price_xof'])}. Un livreur peut accepter ou proposer un autre prix.' : 'Un livreur peut accepter ou proposer un autre prix.',
        error: fields['proposed_price_xof'],
      ),
      _section('Paiement en espèces'),
      _payTile('cash_pickup', 'Payer à la collecte', modes['cash_pickup']?['available'] == true),
      _payTile('cash_delivery', 'Payer à la livraison', modes['cash_delivery']?['available'] == true),
      if (modes['prepaid']?['available'] == true) _payTile('prepaid', '${modes['prepaid']!['label']}', true),
      if (fields['payment_mode'] != null) Text(fields['payment_mode']!, style: const TextStyle(color: C.error)),
      _section('Quand ?'),
      SegmentedButton<bool>(
        segments: const [
          ButtonSegment(value: false, label: Text('Maintenant')),
          ButtonSegment(value: true, label: Text('Programmer')),
        ],
        selected: {later},
        onSelectionChanged: (v) => setState(() => later = v.first),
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
    final title = widget.from != null ? 'Réexpédier' : 'Envoyer un colis';
    return PopScope(
      canPop: step == 0,
      onPopInvokedWithResult: (did, _) {
        if (!did) prev();
      },
      child: Scaffold(
        appBar: AppBar(
          title: Text(cfg == null ? title : '$title · ${step + 1}/3'),
          leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: prev),
        ),
        body: cfg == null
            ? (loadErr != null ? ErrorView(loadErr!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
            : PageBody(
                key: ValueKey(step),
                bottom: step < 2 ? Btn('Suivant', onPressed: locating && step == 0 ? null : next) : Btn(later ? 'Réserver un livreur' : 'Chercher un livreur', loading: busy, onPressed: submit),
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

/// Suivi d'une demande : recherche, contre-offres, livreur attribué, code de collecte, étapes.
class RequestScreen extends StatefulWidget {
  const RequestScreen({super.key, required this.id});
  final String id;
  @override
  State<RequestScreen> createState() => _RequestScreenState();
}

class _RequestScreenState extends State<RequestScreen> {
  Map? d;
  Object? error;
  Timer? _poll;
  bool busy = false;

  @override
  void initState() {
    super.initState();
    load();
    _poll = Timer.periodic(const Duration(seconds: 5), (_) {
      final st = d?['status'];
      final ship = (d?['shipment'] as Map?)?['status'];
      if (st == 'searching' || (st == 'matched' && !['DELIVERED', 'CANCELLED', 'RETURNED'].contains(ship))) load();
    });
  }

  @override
  void dispose() {
    _poll?.cancel();
    super.dispose();
  }

  Future<void> load() async {
    try {
      final r = await context.session.api.get('/sender/requests/${widget.id}') as Map;
      if (mounted)
        setState(() {
          d = r['data'] as Map;
          error = null;
        });
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<void> post(String path, Map body, String ok) async {
    setState(() => busy = true);
    final r = await act(context, () => context.session.api.post('/sender/requests/${widget.id}$path', body), success: ok);
    if (r is Map && r['data'] is Map && mounted) setState(() => d = r['data'] as Map);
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
    final ctl = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (x) => AlertDialog(
        title: const Text('Annuler la demande ?'),
        content: Field('Motif', controller: ctl, hint: 'Ex. plus besoin'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(x, false), child: const Text('Retour')),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: C.error),
            onPressed: () => Navigator.pop(x, true),
            child: const Text('Annuler la demande'),
          ),
        ],
      ),
    );
    if (ok == true && mounted) await post('/cancel', {'reason': ctl.text.trim()}, 'Demande annulée.');
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(d == null ? 'Demande' : '${d!['reference']}'),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/expedier')),
      ),
      body: d == null
          ? (error != null ? ErrorView(error!, onRetry: load) : const Padding(padding: EdgeInsets.all(16), child: Skeleton()))
          : RefreshIndicator(color: C.primary, onRefresh: load, child: _body(d!)),
    );
  }

  Widget _body(Map d) {
    final st = d['status'];
    final s = d['shipment'] as Map?;
    final courier = d['courier'] as Map?;
    final search = d['search'] as Map?;
    final counters = (d['counters'] as List?) ?? [];
    final after = d['after_sale'] as Map?;
    final rs = _reqStatus[st];
    return PageBody(
      bottom: st == 'searching' || st == 'expired' || (st == 'matched' && ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'].contains(s?['status']))
          ? Row(
              children: [
                if (st != 'matched')
                  Expanded(
                    child: Btn(st == 'expired' ? 'Relancer' : 'Augmenter le prix', kind: K.p, loading: busy, onPressed: raise),
                  ),
                if (st != 'matched') const SizedBox(width: 10),
                Expanded(
                  child: Btn('Annuler', kind: K.o, onPressed: busy ? null : cancel),
                ),
              ],
            )
          : null,
      children: [
        if (error != null) Alert('$error', tone: Tone.warn),
        Row(
          children: [
            Expanded(
              child: Text('${d['pickup']['commune']} – ${d['dropoff']['commune']}', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
            ),
            if (s != null) Pill(_shipStatus[s['status']] ?? '${s['status']}', tone: shipmentTone('${s['status']}')) else if (rs != null) Pill(rs.$1, tone: rs.$2),
          ],
        ),
        if (d['mode'] == 'scheduled') Padding(padding: const EdgeInsets.only(top: 6), child: Alert('Collecte programmée le ${Fmt.dt(d['scheduled_at'])}.')),
        const SizedBox(height: 10),
        if (st == 'searching') ...[
          Box(
            color: C.warnSoft,
            child: Row(
              children: [
                const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 3, color: C.warn)),
                const SizedBox(width: 12),
                Expanded(
                  child: Semantics(
                    liveRegion: true,
                    child: Text(
                      'Recherche en cours : ${search?['couriers_contacted'] ?? 0} livreur(s) contacté(s)${(search?['declined'] ?? 0) > 0 ? ', ${search!['declined']} refus' : ''}. Fin de la recherche à ${Fmt.time(search?['expires_at'])}.',
                    ),
                  ),
                ),
              ],
            ),
          ),
          if (counters.isNotEmpty) const H('Propositions de livreurs'),
          for (final o in counters)
            Box(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('${o['courier']['name']} propose ${Fmt.xof(o['price_xof'])}', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                  Text(
                    [
                      _veh[o['courier']['vehicle']] ?? o['courier']['vehicle'],
                      if (o['courier']['rating'] != null) 'note ${o['courier']['rating']}',
                      '${o['courier']['missions'] ?? 0} course(s)',
                      'à ${_dist(o['distance_m'])}',
                      'valable jusqu’à ${Fmt.time(o['expires_at'])}',
                    ].join(' · '),
                    style: const TextStyle(color: C.muted),
                  ),
                  const SizedBox(height: 8),
                  Btn('Accepter ${Fmt.xof(o['price_xof'])}', kind: K.g, loading: busy, onPressed: () => post('/counters/${o['id']}/accept', {}, 'Proposition acceptée : le livreur arrive.')),
                ],
              ),
            ),
        ],
        if (st == 'expired') const Alert('Aucun livreur n’a accepté à ce prix. Relancez avec un prix plus élevé ou réessayez plus tard.', tone: Tone.warn),
        if (st == 'cancelled') Alert('Demande annulée${d['cancel_reason'] != null ? ' : ${d['cancel_reason']}' : ''}.', tone: Tone.error),
        if (s != null && s['pickup_code'] != null)
          Box(
            color: C.primarySoft,
            child: Column(
              children: [
                const Text('Code de collecte à donner au livreur', style: TextStyle(color: C.plum)),
                const SizedBox(height: 6),
                Text(
                  '${s['pickup_code']}',
                  semanticsLabel: 'Code ${'${s['pickup_code']}'.split('').join(' ')}',
                  style: const TextStyle(fontSize: 32, fontWeight: FontWeight.w800, letterSpacing: 6),
                ),
                const Text('Ne le communiquez qu’au livreur venu récupérer le colis.', style: TextStyle(color: C.muted, fontSize: 12)),
              ],
            ),
          ),
        if (d['delivery_code'] != null)
          Box(
            color: C.infoSoft,
            child: Column(
              children: [
                const Text('Code de remise à transmettre au destinataire', style: TextStyle(color: C.plum)),
                const SizedBox(height: 6),
                Text(
                  '${d['delivery_code']}',
                  semanticsLabel: 'Code de remise ${'${d['delivery_code']}'.split('').join(' ')}',
                  style: const TextStyle(fontSize: 28, fontWeight: FontWeight.w800, letterSpacing: 6),
                ),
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
                    if (await ask(context, 'Retour à l’expéditeur ?', 'Le livreur rapporte le colis à l’adresse de collecte. Cette décision est définitive.', ok: 'Demander le retour')) {
                      if (mounted) await post('/attempt', {'decision': 'return'}, 'Retour demandé au livreur.');
                    }
                  },
                ),
                TextButton(
                  onPressed: () => context.push('/aide/nouvelle?demande=${widget.id}&sujet=${Uri.encodeComponent('Tentative échouée ${s?['reference'] ?? ''}')}'),
                  child: const Text('Contacter l’assistance'),
                ),
              ],
            ),
          ),
        if (s != null && s['status'] == 'RESCHEDULED') Alert('Nouvelle tentative prévue le ${Fmt.dt(s['due_at'])}.', tone: Tone.info),
        if (s != null && ['RETURN_PENDING', 'RETURNING'].contains(s['status'])) const Alert('Le livreur rapporte le colis à l’adresse de collecte. Préparez-vous à le récupérer.', tone: Tone.warn),
        if (s != null && s['status'] == 'RETURNED') const Alert('Colis rapporté à l’adresse de collecte.', tone: Tone.neutral),
        if (courier != null)
          Box(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('Votre livreur', style: TextStyle(color: C.muted)),
                Text('${courier['name']}', style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w700)),
                Text([_veh[courier['vehicle']] ?? courier['vehicle'], if (courier['rating'] != null) 'note ${courier['rating']}'].where((x) => x != null).join(' · ')),
                if (courier['distance_to_pickup_m'] != null) Text('À ${_dist(courier['distance_to_pickup_m'])} du point de collecte'),
                if (courier['position'] != null) Text('Position mise à jour à ${Fmt.time(courier['position']['recorded_at'])}', style: const TextStyle(color: C.muted, fontSize: 12)),
                const SizedBox(height: 8),
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    if (courier['phone'] != null) Btn('Appeler', icon: Icons.call, full: false, small: true, onPressed: () => _open(context, 'tel:${courier['phone']}')),
                    if (after?['chat']?['available'] == true || ((after?['chat']?['unread'] ?? 0) as num) > 0)
                      Badge(
                        isLabelVisible: ((after?['chat']?['unread'] ?? 0) as num) > 0,
                        label: Text('${after?['chat']?['unread'] ?? 0}'),
                        child: Btn(
                          'Message',
                          icon: Icons.chat_bubble_outline,
                          kind: K.o,
                          full: false,
                          small: true,
                          onPressed: () async {
                            await context.push('/demandes/${widget.id}/messages');
                            await load();
                          },
                        ),
                      ),
                    if (courier['position'] != null)
                      Btn(
                        'Voir sur la carte',
                        icon: Icons.map_outlined,
                        kind: K.o,
                        full: false,
                        small: true,
                        onPressed: () => _open(context, 'https://www.google.com/maps/search/?api=1&query=${courier['position']['lat']},${courier['position']['lng']}'),
                      ),
                  ],
                ),
              ],
            ),
          ),
        Box(
          child: Column(
            children: [
              KV('Collecte', '${d['pickup']['label']}, ${d['pickup']['commune']}'),
              KV('Livraison', '${d['dropoff']['label']}, ${d['dropoff']['commune']}'),
              KV('Destinataire', [if (d['dropoff']['recipient'] != null) d['dropoff']['recipient'], d['dropoff']['phone']].join(' · ')),
              if (d['vehicle_label'] != null) KV('Véhicule', '${d['vehicle_label']}'),
              KV('Colis', [d['content']?['category_label'], d['parcel']['description'], if (d['parcel']['fragile'] == true) 'fragile'].where((x) => x != null).join(' · ')),
              if (d['content']?['declared_value_xof'] != null) KV('Valeur déclarée', Fmt.xof(d['content']['declared_value_xof'])),
              KV(d['agreed_price_xof'] != null ? 'Prix convenu' : 'Prix proposé', Fmt.xof(d['agreed_price_xof'] ?? d['proposed_price_xof']), bold: true),
              KV('Paiement', '${_pay[d['payment_mode']] ?? d['payment_mode']}${s?['payment_status'] == 'paid' ? ' · réglé' : ''}'),
            ],
          ),
        ),
        if (after != null && s?['status'] == 'DELIVERED') ...[
          const H('Preuve de remise'),
          Box(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('Livré le ${Fmt.dt(s?['delivered_at'])}${d['dropoff']['recipient'] != null ? ' à ${d['dropoff']['recipient']}' : ''}', style: const TextStyle(fontWeight: FontWeight.w700)),
                if ((after['proofs'] as List).any((p) => p['type'] == 'otp')) const Text('Code de remise validé.', style: TextStyle(color: C.success)),
                const SizedBox(height: 8),
                for (final p in (after['proofs'] as List).where((p) => p['has_file'] == true && p['stage'] == 'delivery'))
                  AuthImage('/sender/requests/${widget.id}/proofs/${p['id']}', label: 'Photo de remise'),
                if (!(after['proofs'] as List).any((p) => p['has_file'] == true)) const Text('Aucune photo disponible.', style: TextStyle(color: C.muted)),
              ],
            ),
          ),
        ],
        if (after != null && s?['status'] == 'RETURNED')
          for (final p in (after['proofs'] as List).where((p) => p['has_file'] == true && p['stage'] == 'return'))
            AuthImage('/sender/requests/${widget.id}/proofs/${p['id']}', label: 'Photo du retour'),
        if (after != null && after['review'] != null)
          Box(child: Text('Votre note : ${'★' * (after['review']['rating'] as num).toInt()}${after['review']['comment'] != null ? '\n${after['review']['comment']}' : ''}')),
        if (after != null) ...[
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              if (after['can_review'] == true)
                Btn(
                  'Noter le livreur',
                  icon: Icons.star_outline,
                  full: false,
                  onPressed: () async {
                    await context.push('/demandes/${widget.id}/avis');
                    await load();
                  },
                ),
              if (after['receipt_available'] == true)
                Btn(
                  'Télécharger le reçu',
                  icon: Icons.receipt_long_outlined,
                  kind: K.o,
                  full: false,
                  onPressed: () async {
                    final f = await act(context, () => context.session.api.download('/sender/requests/${widget.id}/receipt'));
                    if (f != null) await openDownload(f);
                  },
                ),
              if (after['claim'] != null)
                Btn('Réclamation ${after['claim']['reference']}', icon: Icons.gavel_outlined, kind: K.o, full: false, onPressed: () => context.push('/reclamations/${after['claim']['id']}')),
              if (after['can_claim'] == true) Btn('Signaler un problème', icon: Icons.report_outlined, kind: K.t, full: false, onPressed: () => context.push('/demandes/${widget.id}/reclamation')),
            ],
          ),
          const SizedBox(height: 8),
        ],
        Wrap(
          spacing: 8,
          children: [
            if (['cancelled', 'expired'].contains(st) || ['DELIVERED', 'RETURNED', 'CANCELLED'].contains(s?['status']))
              TextButton.icon(onPressed: () => context.push('/demandes/nouvelle?depuis=${widget.id}'), icon: const Icon(Icons.replay), label: const Text('Réexpédier')),
            TextButton.icon(
              onPressed: () => context.push('/aide/nouvelle?demande=${widget.id}&sujet=${Uri.encodeComponent('Livraison ${s?['reference'] ?? d['reference']}')}'),
              icon: const Icon(Icons.support_agent),
              label: const Text('Aide'),
            ),
          ],
        ),
        if (s != null) ...[
          const H('Suivi'),
          for (final e in ((s['events'] as List?) ?? []).reversed)
            ListTile(
              dense: true,
              contentPadding: EdgeInsets.zero,
              leading: const Icon(Icons.circle, size: 10, color: C.primary),
              title: Text(_shipStatus[e['to_status']] ?? '${e['to_status'] ?? e['type']}'),
              subtitle: Text([Fmt.dt(e['occurred_at']), if (e['note'] != null) '${e['note']}'].join(' · ')),
            ),
        ],
      ],
    );
  }
}
