import 'package:file_picker/file_picker.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'company.dart';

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
                        style: const TextStyle(color: C.primary, fontSize: 22, fontWeight: FontWeight.w800),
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
              MenuTile(Icons.notifications_outlined, 'Notifications', subtitle: 'Missions, dossier, messages de la plateforme', onTap: () => context.push('/notifications')),
              const Divider(height: 1),
              MenuTile(Icons.account_balance_wallet_outlined, 'Mes gains', subtitle: 'Jour, semaine, mois et commission due', onTap: () => context.go('/gains')),
            ],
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
      () => s.api.put('/courier/profile', {'vehicle': vehicle, 'zone': zone.text.trim(), 'accepts_bookings': bookings}),
      success: 'Profil enregistré.',
      onError: (e) => fields = e.fields,
    );
    if (r is Map) s.setMe(r['me'] as Map);
    if (mounted) setState(() => saving = false);
  }

  Future<void> upload(String type) async {
    final s = context.session;
    final f = await FilePicker.pickFiles(type: FileType.custom, allowedExtensions: ['pdf', 'jpg', 'jpeg', 'png']);
    if (f.isEmpty || !mounted) return;
    final file = f.first;
    final bytes = await file.readAsBytes();
    if (!mounted) return;
    setState(() => uploading = type);
    final r = await act(context, () => s.api.multipart('/courier/documents', {'type': type}, [UploadFile('file', file.name, bytes)]), success: 'Pièce envoyée pour vérification.');
    if (r is Map) s.setMe(r['me'] as Map);
    if (mounted) setState(() => uploading = null);
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final me = s.me;
    final types = (me['doc_types'] as Map?) ?? {};
    final required = ((me['required_documents'] as List?) ?? []).cast<String>();
    final missing = ((me['missing_documents'] as List?) ?? []).cast<String>();
    final docs = (me['documents'] as List?) ?? [];
    final locked = me['status'] == 'approved';
    final shown = {...required, ...types.keys.cast<String>().where((t) => t == 'selfie')};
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
              Select<String>(
                'Véhicule',
                items: ((me['vehicles'] as Map?) ?? {}).map((k, v) => MapEntry('$k', '$v')),
                value: vehicle,
                required: true,
                error: fields['vehicle'],
                onChanged: (v) => setState(() => vehicle = v),
              ),
              Field('Zone habituelle (commune)', controller: zone, required: true, hint: 'Ex. Cocody', error: fields['zone']),
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                value: bookings,
                activeThumbColor: C.primary,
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
              const Text('PDF, JPG ou PNG. La photo du visage doit être nette et récente.', style: TextStyle(color: C.muted, fontSize: 13)),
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
                              last == null ? 'Déposer' : 'Remplacer',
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
                          child: const Icon(Icons.notifications_outlined, color: C.primary, size: 20),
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
                            decoration: const BoxDecoration(color: C.primary, shape: BoxShape.circle),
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
