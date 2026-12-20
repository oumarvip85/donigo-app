import 'dart:typed_data';

import 'package:file_picker/file_picker.dart';
import 'package:go_router/go_router.dart';
import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/city.dart';
import '../core/api.dart';
import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'company.dart';

/// D51 : véhicules du tableau de bord (image + libellé) ; le véhicule actuel reste affiché s'il a été retiré du catalogue.
List<Map> vehicleChoices(Map me) {
  final list = ((me['vehicle_types'] as List?) ?? const []).whereType<Map>().toList();
  final cur = me['vehicle'];
  if (cur != null && !list.any((v) => v['value'] == cur)) list.add({'value': cur, 'label': (me['vehicles'] as Map?)?[cur] ?? cur, 'image_url': null});
  return list;
}

/// Choix du véhicule par image (catalogue du super administrateur).
class VehiclePicker extends StatelessWidget {
  const VehiclePicker({super.key, required this.types, required this.value, required this.onChanged, this.error});
  final List<Map> types;
  final String? value;
  final String? error;
  final ValueChanged<String> onChanged;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      const Padding(
        padding: EdgeInsets.only(bottom: 8),
        child: Text('Véhicule *', style: TextStyle(fontWeight: FontWeight.w700)),
      ),
      if (types.isEmpty) const Text('Aucun type de véhicule disponible pour le moment.', style: TextStyle(color: C.muted)),
      Wrap(
        spacing: 8,
        runSpacing: 8,
        children: [
          for (final v in types)
            Semantics(
              button: true,
              selected: value == v['value'],
              label: '${v['label']}',
              child: InkWell(
                borderRadius: BorderRadius.circular(14),
                onTap: () => onChanged('${v['value']}'),
                child: Container(
                  width: 96,
                  padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 6),
                  decoration: BoxDecoration(
                    color: value == v['value'] ? C.primarySoft : C.surface,
                    borderRadius: BorderRadius.circular(14),
                    border: Border.all(color: value == v['value'] ? C.primary : C.border, width: value == v['value'] ? 2 : 1),
                  ),
                  child: Column(
                    children: [
                      VehicleImage(v['image_url'] as String?, size: 44),
                      const SizedBox(height: 4),
                      Text(
                        '${v['label']}',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 12.5),
                      ),
                    ],
                  ),
                ),
              ),
            ),
        ],
      ),
      if (error != null)
        Padding(
          padding: const EdgeInsets.only(top: 6),
          child: Text(error!, style: const TextStyle(color: C.error, fontSize: 12.5)),
        ),
    ],
  );
}

/// Image du véhicule venant du tableau de bord ; pictogramme neutre si absente ou hors ligne.
class VehicleImage extends StatelessWidget {
  const VehicleImage(this.url, {super.key, this.size = 44});
  final String? url;
  final double size;

  @override
  Widget build(BuildContext context) {
    final fallback = SizedBox(
      width: size,
      height: size,
      child: Icon(Icons.local_shipping_outlined, size: size * .6, color: C.muted),
    );
    if (url == null) return fallback;
    return Image.network(url!, width: size, height: size, fit: BoxFit.contain, excludeFromSemantics: true, errorBuilder: (_, _, _) => fallback);
  }
}

const docStatus = {'pending': ('En vérification', Tone.info), 'approved': ('Validée', Tone.success), 'rejected': ('Refusée', Tone.error), 'correction': ('À refaire', Tone.warn)};

/// Compte : identité, dossier, réservations, notifications, déconnexion.
class AccountScreen extends StatelessWidget {
  const AccountScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final me = s.me;
    final ok = me['status'] == 'approved';
    final vehicles = (me['vehicles'] as Map?) ?? {};
    return Scaffold(
      appBar: AppBar(
        title: const Text('Mon compte', style: TextStyle(fontWeight: FontWeight.w800)),
      ),
      body: PageBody(
        children: [
          HeroBanner(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Container(
                      width: 60,
                      height: 60,
                      alignment: Alignment.center,
                      decoration: BoxDecoration(
                        color: Colors.white,
                        shape: BoxShape.circle,
                        border: Border.all(color: Colors.white54, width: 3),
                      ),
                      child: Text(
                        initials('${me['name'] ?? ''}'),
                        style: TextStyle(color: C.primary, fontSize: 22, fontWeight: FontWeight.w800),
                      ),
                    ),
                    const SizedBox(width: 14),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('${me['name'] ?? ''}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                          Text(fmtPhone(me['phone']), style: const TextStyle(fontWeight: FontWeight.w600)),
                          Text('${me['email'] ?? ''}', style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
                        ],
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 14),
                Wrap(
                  spacing: 6,
                  runSpacing: 6,
                  children: [
                    _tag(ok ? Icons.verified : Icons.hourglass_top, ok ? 'Dossier validé' : 'Dossier en cours'),
                    _tag(Icons.business_outlined, me['independent'] == true ? 'Indépendant' : '${me['company'] ?? ''}'),
                    if (me['vehicle'] != null) _tag(Icons.two_wheeler, '${vehicles[me['vehicle']] ?? me['vehicle']}'),
                    if (me['rating'] != null) _tag(Icons.star_rounded, '${'${me['rating']}'.replaceAll('.', ',')}/5'),
                  ],
                ),
              ],
            ),
          ),
          const InvitationsBox(),
          const CompanyBox(),
          ProCard(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
            children: [
              MenuTile(Icons.badge_outlined, 'Véhicule, zone et pièces', subtitle: 'Dossier de vérification et réservations', onTap: () => context.push('/dossier')),
              const Divider(height: 1),
              if (((me['cities'] as List?) ?? const []).isNotEmpty) ...[
                MenuTile(
                  key: const Key('account-city'),
                  Icons.location_city_outlined,
                  'Ville',
                  subtitle: '${me['city'] ?? 'À choisir'}',
                  onTap: () async {
                    final c = await pickCity(context, me['cities'] as List, me['city'] as String?);
                    if (c == null || c == me['city'] || !context.mounted) return;
                    await act(context, () => s.setCity(c), success: 'Ville enregistrée.');
                  },
                ),
                const Divider(height: 1),
              ],
              MenuTile(Icons.phonelink_ring_outlined, 'Réception des commandes', subtitle: 'Alertes, zones, notifications, test', onTap: () => context.push('/reception')),
              const Divider(height: 1),
              MenuTile(Icons.notifications_outlined, 'Notifications', subtitle: 'Missions, dossier, messages de la plateforme', onTap: () => context.push('/notifications')),
              const Divider(height: 1),
              MenuTile(Icons.account_balance_wallet_outlined, 'Mes gains', subtitle: 'Jour, semaine, mois et commission due', onTap: () => context.go('/gains')),
              const Divider(height: 1),
              MenuTile(Icons.storefront_outlined, 'Sommes à remettre aux vendeurs', subtitle: 'Prix des articles payés à la livraison', onTap: () => context.push('/articles')),
            ],
          ),
          // contacts du service client réglés depuis le tableau de bord
          SupportContacts(
            builder: (c, actions) => ProCard(
              key: const Key('support-contacts'),
              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
              children: [for (final a in actions) MenuTile(a.$2, 'Service client : ${a.$1}', onTap: () => SupportContacts.open(a.$3))],
            ),
          ),
          const SizedBox(height: 4),
          Btn(
            'Se déconnecter',
            kind: K.o,
            icon: Icons.logout,
            onPressed: () async {
              if (await confirm(context, title: 'Se déconnecter ?', body: 'Vous passerez hors ligne et ne recevrez plus de demandes.', ok: 'Se déconnecter')) {
                await s.logout();
              }
            },
          ),
        ],
      ),
    );
  }

  static Widget _tag(IconData i, String t) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
    decoration: BoxDecoration(color: Colors.white.withValues(alpha: .18), borderRadius: BorderRadius.circular(20)),
    child: Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Icon(i, size: 14, color: Colors.white),
        const SizedBox(width: 4),
        Text(
          t,
          style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w800),
        ),
      ],
    ),
  );
}

/// Dossier : véhicule, zone, réservations acceptées, pièces justificatives.
class DossierScreen extends StatefulWidget {
  const DossierScreen({super.key});
  @override
  State<DossierScreen> createState() => _DossierScreenState();
}

class _DossierScreenState extends State<DossierScreen> {
  String? vehicle;
  late final zone = TextEditingController(text: '${context.session.me['zone'] ?? ''}');
  late final plate = TextEditingController(text: '${context.session.me['plate_number'] ?? ''}');
  bool bookings = false, saving = false;
  String? uploading;
  Map<String, String> fields = {};

  @override
  void initState() {
    super.initState();
    final me = context.session.me;
    vehicle = me['vehicle'] as String?;
    bookings = me['accepts_bookings'] == true;
  }

  Future<void> save() async {
    final s = context.session;
    setState(() {
      saving = true;
      fields = {};
    });
    final r = await act(
      context,
      () => s.api.put('/courier/profile', {'vehicle': vehicle, 'zone': zone.text.trim(), 'accepts_bookings': bookings, if (_req(s.me)?['plate'] == true) 'plate_number': plate.text.trim()}),
      success: 'Profil enregistré.',
      onError: (e) => fields = e.fields,
    );
    if (r is Map) s.setMe(r['me'] as Map);
    if (mounted) setState(() => saving = false);
  }

  /// Exigences du véhicule choisi (pièces, libellés, plaque), même avant l'enregistrement du profil.
  Map? _req(Map me) => vehicle == null ? null : ((me['requirements'] as Map?)?[vehicle] as Map?);

  /// Selfie : caméra frontale ; photo du véhicule : appareil photo ; autres pièces : PDF ou image.
  Future<void> upload(String type) async {
    final s = context.session;
    String? name;
    Uint8List? bytes;
    if (type == 'selfie' || type == 'vehicle_photo') {
      XFile? x;
      try {
        x = await ImagePicker().pickImage(source: ImageSource.camera, preferredCameraDevice: type == 'selfie' ? CameraDevice.front : CameraDevice.rear, maxWidth: 1600, imageQuality: 85);
      } catch (_) {
        if (mounted) toast(context, 'Appareil photo indisponible : autorisez l’accès à la caméra dans les réglages du téléphone.', error: true);
        return;
      }
      if (x == null) return;
      name = type == 'selfie' ? 'selfie.jpg' : 'vehicule.jpg';
      bytes = await x.readAsBytes();
    } else {
      final f = await FilePicker.pickFiles(type: FileType.custom, allowedExtensions: ['pdf', 'jpg', 'jpeg', 'png']);
      if (f.isEmpty) return;
      name = f.first.name;
      bytes = await f.first.readAsBytes();
    }
    if (!mounted) return;
    setState(() => uploading = type);
    final r = await act(context, () => s.api.multipart('/courier/documents', {'type': type}, [UploadFile('file', name!, bytes!)]), success: 'Pièce envoyée pour vérification.');
    if (r is Map) s.setMe(r['me'] as Map);
    if (mounted) setState(() => uploading = null);
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final me = s.me;
    // pièces et champs exigés selon le véhicule choisi (affichés dès le choix, avant l'enregistrement)
    final req = _req(me);
    final types = (req?['labels'] as Map?) ?? (me['doc_types'] as Map?) ?? {};
    final required = ((req?['documents'] as List?) ?? (vehicle == null ? const [] : (me['required_documents'] as List?) ?? const [])).cast<String>();
    final docs = (me['documents'] as List?) ?? [];
    final missing = required.where((t) => !docs.cast<Map>().any((d) => d['type'] == t && (d['status'] == 'pending' || d['status'] == 'approved'))).toList();
    final locked = me['status'] == 'approved';
    final shown = required;
    final needsPlate = req?['plate'] == true;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Mon dossier'),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/compte')),
      ),
      body: PageBody(
        children: [
          if (me['last_decision_reason'] != null && !locked) Alert('Demande de la plateforme : ${me['last_decision_reason']}', tone: Tone.warn),
          ProCard(
            title: 'Véhicule et zone',
            icon: Icons.two_wheeler,
            children: [
              VehiclePicker(types: vehicleChoices(me), value: vehicle, error: fields['vehicle'], onChanged: (v) => setState(() => vehicle = v)),
              if (needsPlate)
                Field('Numéro de plaque d’immatriculation', key: const Key('plate'), controller: plate, required: true, hint: 'Ex. 1234 AB 01', error: fields['plate_number'], enabled: !locked),
              Field('Zone habituelle (commune)', controller: zone, required: true, hint: 'Ex. Cocody', error: fields['zone']),
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                value: bookings,
                onChanged: (v) => setState(() => bookings = v),
                title: const Text('Accepter les réservations'),
                subtitle: const Text('Recevoir aussi les demandes programmées (rappel avant l’heure prévue).'),
              ),
              Btn('Enregistrer', loading: saving, onPressed: save),
            ],
          ),
          ProCard(
            title: 'Pièces justificatives',
            icon: Icons.badge_outlined,
            trailing: locked ? const Pill('Validé', tone: Tone.success) : null,
            children: [
              if (me['email_verified'] != true) const Alert('Vérifiez votre e-mail avant de déposer vos pièces.', tone: Tone.warn),
              if (vehicle == null)
                const Text('Choisissez d’abord votre véhicule : les pièces exigées en dépendent.', style: TextStyle(color: C.muted, fontSize: 13))
              else
                const Text('Documents : PDF, JPG ou PNG. Selfie et photo du véhicule : pris avec l’appareil photo du téléphone.', style: TextStyle(color: C.muted, fontSize: 13)),
              const SizedBox(height: 8),
              for (final t in shown)
                Builder(
                  builder: (_) {
                    final last = docs.cast<Map>().where((d) => d['type'] == t).firstOrNull;
                    final st = docStatus[last?['status']];
                    return Container(
                      margin: const EdgeInsets.only(top: 8),
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(color: C.bg, borderRadius: BorderRadius.circular(12)),
                      child: Row(
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text('${types[t] ?? t}${required.contains(t) ? ' *' : ''}', style: const TextStyle(fontWeight: FontWeight.w600)),
                                const SizedBox(height: 4),
                                if (st != null) Pill(st.$1, tone: st.$2) else Text(missing.contains(t) ? 'Manquante' : 'Facultative', style: const TextStyle(color: C.muted)),
                                if (last?['note'] != null) Text('${last!['note']}', style: const TextStyle(color: C.error, fontSize: 12)),
                              ],
                            ),
                          ),
                          if (!locked)
                            Btn(
                              t == 'selfie' || t == 'vehicle_photo' ? (last == null ? 'Prendre' : 'Reprendre') : (last == null ? 'Déposer' : 'Remplacer'),
                              small: true,
                              full: false,
                              kind: last == null ? K.p : K.o,
                              loading: uploading == t,
                              onPressed: uploading == null && me['email_verified'] == true ? () => upload(t) : null,
                            ),
                        ],
                      ),
                    );
                  },
                ),
            ],
          ),
        ],
      ),
    );
  }
}

class NotificationsScreen extends StatelessWidget {
  const NotificationsScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final api = context.session.api;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Notifications'),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/accueil')),
      ),
      body: Loader(
        load: () async {
          final r = await api.get('/courier/notifications');
          if (((r as Map)['unread'] ?? 0) > 0) {
            try {
              await api.post('/courier/notifications/read');
            } on ApiError catch (_) {}
          }
          return r;
        },
        builder: (c, d, reload) {
          final rows = (d['data'] as List?) ?? [];
          if (rows.isEmpty) {
            return ListView(
              children: const [Empty(title: 'Aucune notification', icon: Icons.notifications_none)],
            );
          }
          return PageBody(
            children: [
              for (final n in rows)
                ProCard(
                  color: n['read_at'] == null ? C.primarySoft : C.surface,
                  padding: const EdgeInsets.all(14),
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Container(
                          width: 38,
                          height: 38,
                          decoration: BoxDecoration(color: n['read_at'] == null ? C.surface : C.primarySoft, borderRadius: BorderRadius.circular(10)),
                          child: Icon(Icons.notifications_outlined, color: C.primary, size: 20),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${n['title']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                              if (n['body'] != null) Padding(padding: const EdgeInsets.only(top: 2), child: Text('${n['body']}')),
                              const SizedBox(height: 4),
                              Text(Fmt.dt(n['created_at']), style: const TextStyle(color: C.muted, fontSize: 12)),
                            ],
                          ),
                        ),
                        if (n['read_at'] == null)
                          Container(
                            width: 8,
                            height: 8,
                            margin: const EdgeInsets.only(top: 6),
                            decoration: BoxDecoration(color: C.primary, shape: BoxShape.circle),
                          ),
                      ],
                    ),
                  ],
                ),
            ],
          );
        },
      ),
    );
  }
}
