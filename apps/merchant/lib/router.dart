import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import 'core/session.dart';
import 'core/theme.dart';
import 'screens/auth.dart';
import 'screens/groups.dart';
import 'screens/requests.dart';
import 'screens/sender.dart';

class SessionScope extends InheritedNotifier<Session> {
  const SessionScope({super.key, required Session session, required super.child}) : super(notifier: session);
  static Session of(BuildContext c) => c.dependOnInheritedWidgetOfExactType<SessionScope>()!.notifier!;
  static Session read(BuildContext c) => c.getInheritedWidgetOfExactType<SessionScope>()!.notifier!;
}

extension Ctx on BuildContext {
  Session get session => SessionScope.read(this);
}

const _public = ['/connexion', '/inscription'];

/// Application Particuliers et petits commerçants : inscription simple, espace d'expédition personnel uniquement.
GoRouter buildRouter(Session s) => GoRouter(
  initialLocation: '/expedier',
  refreshListenable: s,
  redirect: (c, st) {
    final loc = st.matchedLocation;
    switch (s.stage) {
      case Stage.loading:
        return loc == '/chargement' ? null : '/chargement';
      case Stage.out:
        return _public.contains(loc) ? null : '/connexion';
      case Stage.onboarding:
        return loc == '/inscription' ? null : '/inscription';
      case Stage.personal:
        return _public.contains(loc) || loc == '/chargement' ? '/expedier' : null;
    }
  },
  routes: [
    GoRoute(path: '/chargement', builder: (c, st) => const RestoreScreen()),
    GoRoute(path: '/connexion', builder: (c, st) => const LoginScreen()),
    GoRoute(path: '/inscription', builder: (c, st) => const RegisterScreen()),
    GoRoute(path: '/expedier', builder: (c, st) => const SenderHomeScreen()),
    GoRoute(
      path: '/demandes/nouvelle',
      builder: (c, st) => NewRequestScreen(from: st.uri.queryParameters['depuis'], vehicle: st.uri.queryParameters['vehicule'], station: st.uri.queryParameters['type'] == 'gare'),
    ),
    GoRoute(path: '/groupes/nouveau', builder: (c, st) => const GroupRequestScreen()),
    GoRoute(
      path: '/groupes/:id',
      builder: (c, st) => GroupScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/demandes/:id',
      builder: (c, st) => RequestScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/demandes/:id/messages',
      builder: (c, st) => ChatScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/demandes/:id/avis',
      builder: (c, st) => ReviewScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/demandes/:id/relivraison',
      builder: (c, st) => RetryScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/demandes/:id/reclamation',
      builder: (c, st) => NewClaimScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/livraisons',
      builder: (c, st) => DeliveriesScreen(q: st.uri.queryParameters['q']),
    ),
    GoRoute(path: '/alertes', builder: (c, st) => const SenderNotificationsScreen()),
    GoRoute(path: '/moncompte', builder: (c, st) => const SenderAccountScreen()),
    GoRoute(path: '/moncompte/profil', builder: (c, st) => const ProfileEditScreen()),
    GoRoute(path: '/moncompte/parametres', builder: (c, st) => const SenderSettingsScreen()),
    GoRoute(path: '/moncompte/recus', builder: (c, st) => const ReceiptsScreen()),
    GoRoute(
      path: '/moncompte/:kind',
      builder: (c, st) => InfoScreen(kind: st.pathParameters['kind']!),
    ),
    GoRoute(
      path: '/adresses',
      builder: (c, st) => AddressesScreen(pick: st.uri.queryParameters['choisir'] == '1'),
    ),
    GoRoute(path: '/adresses/nouvelle', builder: (c, st) => const AddressEditScreen()),
    GoRoute(
      path: '/adresses/:id',
      builder: (c, st) => AddressEditScreen(initial: st.extra as Map?),
    ),
    GoRoute(
      path: '/destinataires',
      builder: (c, st) => RecipientsScreen(pick: st.uri.queryParameters['choisir'] == '1'),
    ),
    GoRoute(path: '/destinataires/nouveau', builder: (c, st) => const RecipientEditScreen()),
    GoRoute(
      path: '/destinataires/:id',
      builder: (c, st) => RecipientEditScreen(initial: st.extra as Map?),
    ),
    GoRoute(path: '/reclamations', builder: (c, st) => const ClaimsScreen()),
    GoRoute(
      path: '/reclamations/:id',
      builder: (c, st) => ClaimScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/aide',
      builder: (c, st) => HelpScreen(section: st.uri.queryParameters['section']),
    ),
    GoRoute(
      path: '/aide/nouvelle',
      builder: (c, st) => SenderNewTicketScreen(request: st.uri.queryParameters['demande'], subject: st.uri.queryParameters['sujet']),
    ),
    GoRoute(
      path: '/aide/discussions/:id',
      builder: (c, st) => SenderTicketScreen(id: st.pathParameters['id']!),
    ),
  ],
  errorBuilder: (c, st) => Scaffold(
    appBar: AppBar(title: const Text('Page introuvable')),
    body: Center(
      child: TextButton(onPressed: () => c.go('/expedier'), child: const Text("Retour à l'accueil")),
    ),
  ),
);

/// Écran de restauration de session : jamais d'écran de connexion provisoire ; en cas de réseau, serveur
/// ou coffre indisponible, la session est conservée et l'utilisateur peut réessayer.
class RestoreScreen extends StatelessWidget {
  const RestoreScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final issue = s.restoreIssue;
    return Scaffold(
      body: Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (issue == null) const CircularProgressIndicator(color: C.primary) else const Icon(Icons.cloud_off_outlined, size: 48, color: C.primary),
              const SizedBox(height: 20),
              Text(
                issue == null ? 'Restauration de votre session…' : 'Votre session est conservée.',
                textAlign: TextAlign.center,
                style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16),
              ),
              if (issue != null) ...[
                const SizedBox(height: 8),
                Text(
                  '$issue\nNouvel essai automatique.',
                  textAlign: TextAlign.center,
                  style: const TextStyle(color: C.muted),
                ),
                const SizedBox(height: 20),
                FilledButton(
                  style: FilledButton.styleFrom(backgroundColor: C.primary, foregroundColor: Colors.white),
                  onPressed: s.retryNow,
                  child: const Text('Réessayer'),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}
