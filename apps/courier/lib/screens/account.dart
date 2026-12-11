import 'package:file_picker/file_picker.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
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
    return Scaffold(
      appBar: AppBar(title: const Text('Compte')),
      body: PageBody(
        children: [
          Box(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('${me['name'] ?? ''}', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                Text('${me['email'] ?? ''} · ${me['phone'] ?? ''}', style: const TextStyle(color: C.muted)),
                const SizedBox(height: 8),
                Wrap(
                  spacing: 6,
                  runSpacing: 6,
                  children: [
                    Pill(me['independent'] == true ? 'Indépendant' : '${me['company'] ?? ''}', tone: Tone.primary),
                    Pill(
                      me['status'] == 'approved' ? 'Dossier validé' : 'Dossier en cours',
                      tone: me['status'] == 'approved' ? Tone.success : Tone.warn,
                    ),
                    if (me['rating'] != null) Pill('Note ${me['rating']}', tone: Tone.info),
                  ],
                ),
              ],
            ),
          ),
          const InvitationsBox(),
          const CompanyBox(),
          Box(
            onTap: () => context.push('/dossier'),
            child: const ListTile(
              contentPadding: EdgeInsets.zero,
              leading: Icon(Icons.badge_outlined),
              title: Text('Véhicule, zone et pièces'),
              subtitle: Text('Dossier de vérification et préférences de réservation'),
              trailing: Icon(Icons.chevron_right),
            ),
          ),
          Box(
            onTap: () => context.push('/notifications'),
            child: const ListTile(
              contentPadding: EdgeInsets.zero,
              leading: Icon(Icons.notifications_outlined),
              title: Text('Notifications'),
              trailing: Icon(Icons.chevron_right),
            ),
          ),
          const SizedBox(height: 8),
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
    final r = await act(
      context,
      () => s.api.multipart('/courier/documents', {'type': type}, [UploadFile('file', file.name, bytes)]),
      success: 'Pièce envoyée pour vérification.',
    );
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
          const H('Véhicule et zone'),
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
          const SizedBox(height: 16),
          H('Pièces justificatives', trailing: locked ? const Pill('Dossier validé', tone: Tone.success) : null),
          if (me['email_verified'] != true) const Alert('Vérifiez votre e-mail avant de déposer vos pièces.', tone: Tone.warn),
          const Text('PDF, JPG ou PNG. La photo du visage doit être nette et récente.', style: TextStyle(color: C.muted, fontSize: 13)),
          const SizedBox(height: 8),
          for (final t in shown)
            Builder(
              builder: (_) {
                final last = docs.cast<Map>().where((d) => d['type'] == t).firstOrNull;
                final st = docStatus[last?['status']];
                return Box(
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
          if (rows.isEmpty) return ListView(children: const [Empty(title: 'Aucune notification', icon: Icons.notifications_none)]);
          return PageBody(
            children: [
              for (final n in rows)
                Box(
                  color: n['read_at'] == null ? C.primarySoft : C.surface,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${n['title']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                      if (n['body'] != null) Text('${n['body']}'),
                      Text(Fmt.dt(n['created_at']), style: const TextStyle(color: C.muted, fontSize: 12)),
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
