import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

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
          Box(
            child: Row(
              children: [
                CircleAvatar(radius: 26, backgroundColor: C.primarySoft, child: Text('${u['name'] ?? '?'}'.characters.first, style: const TextStyle(fontSize: 20, color: C.primaryDark))),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${u['name'] ?? ''}', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                      Text('${u['email'] ?? ''}', style: const TextStyle(color: C.muted)),
                      Text('${u['role'] ?? ''} · ${s.company['name'] ?? ''}', style: const TextStyle(color: C.muted)),
                    ],
                  ),
                ),
              ],
            ),
          ),
          Box(
            padding: EdgeInsets.zero,
            child: Column(
              children: [
                ListTile(leading: const Icon(Icons.notifications_outlined, color: C.primary), title: const Text('Notifications'), trailing: const Icon(Icons.chevron_right), onTap: () => context.push('/notifications')),
                if (s.can('claims.read'))
                  ListTile(leading: const Icon(Icons.gavel_outlined, color: C.primary), title: const Text('Réclamations'), trailing: const Icon(Icons.chevron_right), onTap: () => context.push('/reclamations')),
                ListTile(
                  leading: const Icon(Icons.open_in_new, color: C.primary),
                  title: const Text('Espace web des entreprises'),
                  subtitle: const Text('Tarifs, zones, équipe, facturation, invitations et vérification des livreurs'),
                  onTap: () => openWeb(context, '/pro/connexion'),
                ),
              ],
            ),
          ),
          if (others)
            Btn('Changer d’entreprise', kind: K.o, icon: Icons.swap_horiz, onPressed: () async {
              if (await confirm(context, title: 'Changer d’entreprise', body: 'Vous serez déconnecté puis pourrez choisir une autre entreprise.', ok: 'Continuer', danger: false)) {
                await s.logout();
              }
            }),
          Btn('Se déconnecter', kind: K.o, icon: Icons.logout, onPressed: () async {
            if (await confirm(context, title: 'Se déconnecter', body: 'Vous devrez saisir à nouveau votre e-mail et votre mot de passe.', ok: 'Se déconnecter')) {
              await s.logout();
            }
          }),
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
        load: () => s.api.get(Session.t('/notifications')),
        builder: (context, d, reload) {
          final rows = (d['data'] as List?) ?? const [];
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
                Box(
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
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${n['title']}', style: const TextStyle(fontWeight: FontWeight.w700)),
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
