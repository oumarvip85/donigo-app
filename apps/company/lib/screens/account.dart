import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/pro.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'auth.dart';

class AccountScreen extends StatelessWidget {
  const AccountScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final u = s.user;
    final others = ((u['companies'] as List?) ?? const []).length > 1;
    return Scaffold(
      appBar: AppBar(title: const Text('Compte')),
      body: PageBody(
        children: [
          HeroBanner(
            child: Row(
              children: [
                Avatar('${u['name'] ?? ''}', size: 60, onPink: true),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${u['name'] ?? ''}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                      Text('${u['email'] ?? ''}', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w500)),
                      const SizedBox(height: 8),
                      Wrap(
                        spacing: 6,
                        runSpacing: 6,
                        children: [
                          if (u['role'] != null) PinkTag('${u['role']}', icon: Icons.verified_user_outlined),
                          PinkTag('${s.company['name'] ?? ''}', icon: Icons.apartment),
                        ],
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          ProCard(
            title: 'Suivi',
            icon: Icons.dashboard_outlined,
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
            children: [
              MenuTile(
                Icons.notifications_outlined,
                'Notifications',
                subtitle: s.unread > 0 ? '${s.unread} non lue(s)' : 'Tout est lu',
                badge: s.unread,
                onTap: () async {
                  await context.push('/notifications');
                },
              ),
              if (s.can('dashboard.read') && AppConfig.on('company_map', context)) ...[
                const Divider(height: 1),
                MenuTile(Icons.map_outlined, 'Carte en direct', subtitle: 'Livreurs et missions en cours', onTap: () => context.push('/carte')),
              ],
              if (s.can('claims.read') && AppConfig.on('company_claims', context)) ...[
                const Divider(height: 1),
                MenuTile(Icons.gavel_outlined, 'Réclamations', subtitle: 'Demandes des clients', onTap: () => context.push('/reclamations')),
              ],
            ],
          ),
          ProCard(
            title: 'Administration',
            icon: Icons.settings_outlined,
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
            children: [
              MenuTile(
                Icons.open_in_new,
                'Espace web des entreprises',
                subtitle: 'Tarifs, zones, équipe, facturation, invitations et vérification des livreurs',
                onTap: () => openWeb(context, '/pro/connexion'),
              ),
            ],
          ),
          // contacts du service client réglés depuis le tableau de bord
          SupportContacts(
            builder: (c, actions) => ProCard(
              key: const Key('support-contacts'),
              title: 'Service client DoniGo',
              icon: Icons.support_agent,
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
              children: [for (final a in actions) MenuTile(a.$2, a.$1, onTap: () => SupportContacts.open(a.$3))],
            ),
          ),
          if (others) ...[
            Btn(
              'Changer d’entreprise',
              kind: K.o,
              icon: Icons.swap_horiz,
              onPressed: () async {
                if (await confirm(context, title: 'Changer d’entreprise', body: 'Vous serez déconnecté puis pourrez choisir une autre entreprise.', ok: 'Continuer', danger: false)) {
                  await s.logout();
                }
              },
            ),
            const SizedBox(height: 8),
          ],
          Btn(
            'Se déconnecter',
            kind: K.o,
            icon: Icons.logout,
            onPressed: () async {
              if (await confirm(context, title: 'Se déconnecter', body: 'Vous devrez saisir à nouveau votre e-mail et votre mot de passe.', ok: 'Se déconnecter')) {
                await s.logout();
              }
            },
          ),
        ],
      ),
    );
  }
}

/// Liens de notification de la console web (« /missions/… », « /reclamations/… ») ouverts dans l'application si l'écran existe.
String? appLink(String? link) {
  if (link == null) return null;
  final m = RegExp(r'^/(?:pro/)?(missions|reclamations|livreurs)/([A-Za-z0-9-]+)$').firstMatch(link);
  return m == null ? null : '/${m.group(1)}/${m.group(2)}';
}

class NotificationsScreen extends StatelessWidget {
  const NotificationsScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/accueil')),
        title: const Text('Notifications'),
      ),
      body: Loader(
        load: () async {
          final d = await s.api.get(Session.t('/notifications')) as Map;
          final n = (d['unread'] as num?)?.toInt() ?? 0;
          if (n != s.unread) Future.microtask(s.refreshUnread);
          return d;
        },
        builder: (context, d, reload) {
          final rows = (d['data'] as List?) ?? const [];
          s.refreshUnread();
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              if ((d['unread'] ?? 0) > 0)
                Align(
                  alignment: Alignment.centerRight,
                  child: TextButton(
                    onPressed: () async {
                      await act(context, () => s.api.post(Session.t('/notifications/read')));
                      reload();
                    },
                    child: const Text('Tout marquer comme lu'),
                  ),
                ),
              if (rows.isEmpty) const Empty(title: 'Aucune notification', icon: Icons.notifications_none),
              for (final n in rows)
                ProCard(
                  padding: const EdgeInsets.all(14),
                  color: n['read_at'] == null ? C.primarySoft : C.surface,
                  onTap: () async {
                    if (n['read_at'] == null) await act(context, () => s.api.post(Session.t('/notifications/read'), {'id': n['id']}));
                    final link = n['link'] as String?;
                    final to = appLink(link);
                    if (to != null && context.mounted) {
                      await context.push(to);
                    } else if (link != null && link.startsWith('/pro/') && context.mounted) {
                      await openWeb(context, link);
                    }
                    reload();
                  },
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Container(
                          width: 40,
                          height: 40,
                          decoration: BoxDecoration(color: n['read_at'] == null ? C.primary : C.primarySoft, borderRadius: BorderRadius.circular(12)),
                          child: Icon(_icon('${n['type']}'), color: n['read_at'] == null ? Colors.white : C.primary, size: 20),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${n['title']}', style: const TextStyle(fontWeight: FontWeight.w800)),
                              if (n['body'] != null) ...[const SizedBox(height: 2), Text('${n['body']}')],
                              const SizedBox(height: 4),
                              Text(Fmt.dt(n['created_at']), style: const TextStyle(color: C.muted, fontSize: 12)),
                            ],
                          ),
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

IconData _icon(String type) => switch (type) {
  final t when t.contains('claim') => Icons.gavel_outlined,
  final t when t.contains('incident') => Icons.report_problem_outlined,
  final t when t.contains('courier') => Icons.delivery_dining,
  final t when t.contains('mission') || t.contains('shipment') => Icons.inventory_2_outlined,
  final t when t.contains('invoice') || t.contains('payout') || t.contains('payment') => Icons.receipt_long_outlined,
  _ => Icons.notifications_outlined,
};
