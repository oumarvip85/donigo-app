import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'dashboard.dart';

// ---------- B18 ----------
class AccountScreen extends StatefulWidget {
  const AccountScreen({super.key});
  @override
  State<AccountScreen> createState() => _AccountScreenState();
}

class _AccountScreenState extends State<AccountScreen> {
  static const labels = {
    'notify_shipment': 'Suivi des colis',
    'notify_incident': 'Incidents et échecs de livraison',
    'notify_invoice': 'Factures émises et réglées',
    'notify_cod': 'Encaissements et reversements',
    'notify_support': 'Réponses de l’assistance',
    'email_summary': 'Résumé quotidien par e-mail',
  };
  Map<String, dynamic>? prefs;
  bool saving = false;

  Future<void> toggle(String k, bool v) async {
    final s = context.session;
    final before = Map<String, dynamic>.from(prefs!);
    setState(() {
      prefs![k] = v;
      saving = true;
    });
    final body = {
      for (final key in labels.keys) key: prefs![key] == true,
      'language': 'fr',
    };
    final r = await act(
      context,
      () => s.api.put('/merchant/preferences', body),
    );
    if (!mounted) return;
    setState(() {
      saving = false;
      if (r == null) prefs = before;
    });
    if (r != null) s.user['preferences'] = Map<String, dynamic>.from(prefs!);
  }

  Widget link(IconData i, String t, String path, {String? sub}) => ListTile(
    leading: Icon(i, color: C.primaryDark),
    title: Text(t),
    subtitle: sub == null ? null : Text(sub),
    trailing: const Icon(Icons.chevron_right),
    onTap: () => context.push(path),
  );

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final u = s.user, o = s.org;
    prefs ??= Map<String, dynamic>.from((u['preferences'] as Map?) ?? const {});
    return Scaffold(
      appBar: AppBar(title: const Text('Compte'), actions: const [Bell()]),
      body: PageBody(
        children: [
          Box(
            child: Row(
              children: [
                CircleAvatar(
                  radius: 24,
                  backgroundColor: C.primarySoft,
                  child: Text(
                    '${o['name'] ?? '?'}'.substring(0, 1).toUpperCase(),
                    style: const TextStyle(
                      color: C.primaryDark,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        '${o['name'] ?? ''}',
                        style: const TextStyle(
                          fontSize: 17,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      Text(
                        '${u['name']} · ${u['role']}',
                        style: const TextStyle(color: C.muted),
                      ),
                      Text(
                        '${u['email']}',
                        style: const TextStyle(color: C.muted, fontSize: 12),
                      ),
                    ],
                  ),
                ),
                IconButton(
                  tooltip: 'Modifier mon profil',
                  icon: const Icon(Icons.edit_outlined),
                  onPressed: () => context.push('/profil'),
                ),
              ],
            ),
          ),
          if (((s.me?['organizations'] as int?) ?? 1) > 1)
            Btn(
              'Changer d’organisation',
              kind: K.o,
              icon: Icons.swap_horiz,
              onPressed: () async {
                if (await confirm(
                  context,
                  title: 'Changer d’organisation ?',
                  body: 'Vous serez déconnecté ; reconnectez-vous puis choisissez l’organisation.',
                  ok: 'Continuer',
                  danger: false,
                ))
                  await s.logout();
              },
            ),
          const H('Transporteurs'),
          Box(
            padding: EdgeInsets.zero,
            child: Column(
              children: [
                for (final c in s.carriers)
                  ListTile(
                    title: Text('${c['name']}'),
                    subtitle: Text(
                      [
                        if (c['terms'] != null)
                          c['terms']['billing_mode'] == 'invoice'
                              ? 'Sur facture · plafond ${Fmt.xof(c['terms']['credit_limit_xof'])}'
                              : 'Prépayé',
                        if (c['terms'] != null &&
                            c['terms']['cod_enabled'] == true)
                          'COD activé',
                        if (c['reason'] != null) '${c['reason']}',
                      ].join(' · '),
                    ),
                    trailing: Pill(
                      {
                            'approved': 'Actif',
                            'pending': 'En attente',
                            'rejected': 'Refusé',
                            'suspended': 'Suspendu',
                          }[c['status']] ??
                          '${c['status']}',
                      tone:
                          {
                            'approved': Tone.success,
                            'pending': Tone.warn,
                            'rejected': Tone.error,
                            'suspended': Tone.error,
                          }[c['status']] ??
                          Tone.neutral,
                    ),
                  ),
              ],
            ),
          ),
          const H('Gestion'),
          Box(
            padding: EdgeInsets.zero,
            child: Column(
              children: [
                if (s.can('team.read'))
                  link(Icons.group_outlined, 'Équipe', '/equipe'),
                if (s.can('billing.manage'))
                  link(
                    Icons.business_outlined,
                    'Informations de facturation',
                    '/facturation',
                  ),
                if (s.can('invoices.read'))
                  link(Icons.bar_chart, 'Dépenses', '/depenses'),
                if (s.can('cod.read'))
                  link(
                    Icons.payments_outlined,
                    'Encaissements',
                    '/encaissements',
                  ),
                if (s.can('payouts.read'))
                  link(
                    Icons.account_balance_wallet_outlined,
                    'Fonds et reversements',
                    '/reversements',
                  ),
                link(
                  Icons.notifications_none,
                  'Notifications',
                  '/notifications',
                  sub: s.unread > 0 ? '${s.unread} non lue(s)' : null,
                ),
                if (s.can('support.use'))
                  link(Icons.support_agent, 'Assistance', '/assistance'),
              ],
            ),
          ),
          const H('Préférences de notification'),
          Box(
            padding: EdgeInsets.zero,
            child: Column(
              children: [
                for (final e in labels.entries)
                  SwitchListTile(
                    title: Text(e.value),
                    value: prefs![e.key] == true,
                    onChanged: saving ? null : (v) => toggle(e.key, v),
                  ),
              ],
            ),
          ),
          const Text(
            'Langue : français. Les notifications push et SMS ne sont pas encore disponibles ; les alertes arrivent dans l’application et par e-mail.',
            style: TextStyle(color: C.muted, fontSize: 12),
          ),
          const SizedBox(height: 16),
          Btn(
            'Se déconnecter',
            kind: K.r,
            icon: Icons.logout,
            onPressed: () async {
              if (await confirm(
                context,
                title: 'Se déconnecter ?',
                body: 'Vous devrez saisir à nouveau vos identifiants.',
                ok: 'Se déconnecter',
              ))
                await s.logout();
            },
          ),
        ],
      ),
    );
  }
}

// ---------- B17 ----------
class NotificationsScreen extends StatefulWidget {
  const NotificationsScreen({super.key});
  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  String type = '';
  bool unreadOnly = false;
  final key = GlobalKey<LoaderState>();
  static const types = {
    '': 'Toutes',
    'incident': 'Incidents',
    'invoice': 'Factures',
    'cod': 'Fonds',
    'support': 'Assistance',
    'relation': 'Compte',
  };
  static const icons = {
    'incident': Icons.report_problem_outlined,
    'invoice': Icons.receipt_long_outlined,
    'cod': Icons.payments_outlined,
    'support': Icons.support_agent,
    'relation': Icons.handshake_outlined,
  };

  Future<void> markAll() async {
    final s = context.session;
    final r = await act(
      context,
      () => s.api.post('/merchant/notifications/read', {}),
      success: 'Tout est marqué comme lu.',
    );
    if (r != null) {
      s.setUnread(0);
      key.currentState?.reload();
    }
  }

  Future<void> open(Map n) async {
    final s = context.session;
    if (n['read_at'] == null) {
      try {
        await s.api.post('/merchant/notifications/read', {'id': n['id']});
        s.setUnread((s.unread - 1).clamp(0, 1 << 30));
      } catch (_) {}
    }
    final l = '${n['link'] ?? ''}';
    if (!mounted) return;
    const known = [
      '/colis/',
      '/factures/',
      '/assistance/',
      '/encaissements',
      '/reversements',
      '/compte',
    ];
    if (l.isNotEmpty && known.any(l.startsWith)) {
      l == '/compte' ? context.go(l) : await context.push(l);
    }
    key.currentState?.reload();
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: const Text('Notifications'),
        actions: [
          TextButton(
            onPressed: s.unread > 0 ? markAll : null,
            child: const Text('Tout marquer lu'),
          ),
        ],
      ),
      body: Loader(
        key: key,
        load: () async {
          final d = await s.api.get('/merchant/notifications', {
            'type': type,
            if (unreadOnly) 'unread': 1,
            'per_page': 50,
          });
          s.setUnread(d['unread'] as int);
          return d;
        },
        builder: (c, d, reload) {
          final rows = (d['data'] as List).cast<Map>();
          return PageBody(
            children: [
              Chips<String>(
                items: types,
                value: type,
                onChanged: (v) {
                  setState(() => type = v);
                  key.currentState?.reload();
                },
              ),
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                title: const Text('Non lues uniquement'),
                value: unreadOnly,
                onChanged: (v) {
                  setState(() => unreadOnly = v);
                  key.currentState?.reload();
                },
              ),
              if (rows.isEmpty)
                const Empty(
                  title: 'Aucune notification',
                  icon: Icons.notifications_none,
                ),
              for (final n in rows)
                Box(
                  color: n['read_at'] == null ? C.primarySoft : C.surface,
                  onTap: () => open(n),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Icon(
                        icons[n['type']] ?? Icons.notifications_none,
                        color: n['type'] == 'incident'
                            ? C.error
                            : C.primaryDark,
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${n['title']}',
                              style: TextStyle(
                                fontWeight: n['read_at'] == null
                                    ? FontWeight.w700
                                    : FontWeight.w500,
                              ),
                            ),
                            if (n['body'] != null) Text('${n['body']}'),
                            Text(
                              Fmt.dt(n['created_at']),
                              style: const TextStyle(
                                color: C.muted,
                                fontSize: 12,
                              ),
                            ),
                          ],
                        ),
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

// ---------- Profil ----------
class ProfileScreen extends StatefulWidget {
  const ProfileScreen({super.key});
  @override
  State<ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends State<ProfileScreen> {
  late final name = TextEditingController(
    text: '${context.session.user['name'] ?? ''}',
  );
  late final phone = TextEditingController(
    text: '${context.session.user['phone'] ?? ''}',
  );
  Map<String, String> fields = {};
  bool busy = false;

  Future<void> save() async {
    final s = context.session;
    setState(() {
      busy = true;
      fields = {};
    });
    final body = {
      'name': name.text.trim(),
      'phone': phone.text.replaceAll(' ', '').isEmpty
          ? null
          : phone.text.replaceAll(' ', ''),
    };
    final r = await act(
      context,
      () => s.api.put('/merchant/profile', body),
      success: 'Profil enregistré.',
      onError: (e) => setState(() => fields = e.fields),
    );
    if (!mounted) return;
    setState(() => busy = false);
    if (r != null) {
      await s.reload();
      if (mounted) back(context, '/compte');
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Mon profil')),
    body: PageBody(
      bottom: Btn('Enregistrer', loading: busy, onPressed: busy ? null : save),
      children: [
        Field(
          'Nom complet',
          controller: name,
          required: true,
          error: fields['name'],
        ),
        Field(
          'Téléphone',
          controller: phone,
          keyboard: TextInputType.phone,
          hint: '+225XXXXXXXXXX',
          error: fields['phone'],
        ),
        KV('E-mail', '${context.session.user['email'] ?? ''}'),
        const Text(
          'Pour changer d’e-mail ou de mot de passe, utilisez « Mot de passe oublié » sur l’écran de connexion.',
          style: TextStyle(color: C.muted, fontSize: 12),
        ),
      ],
    ),
  );
}
