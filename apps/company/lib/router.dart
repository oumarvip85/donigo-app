import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import 'core/session.dart';
import 'core/theme.dart';
import 'screens/account.dart';
import 'screens/auth.dart';
import 'screens/claims.dart';
import 'screens/couriers.dart';
import 'screens/home.dart';
import 'screens/map.dart';
import 'screens/missions.dart';

class SessionScope extends InheritedNotifier<Session> {
  const SessionScope({super.key, required Session session, required super.child}) : super(notifier: session);
  static Session of(BuildContext c) => c.dependOnInheritedWidgetOfExactType<SessionScope>()!.notifier!;
  static Session read(BuildContext c) => c.getInheritedWidgetOfExactType<SessionScope>()!.notifier!;
}

extension Ctx on BuildContext {
  Session get session => SessionScope.read(this);
}

GoRouter buildRouter(Session s) => GoRouter(
  initialLocation: '/accueil',
  refreshListenable: s,
  redirect: (c, st) {
    final loc = st.matchedLocation;
    switch (s.stage) {
      case Stage.loading:
        return loc == '/chargement' ? null : '/chargement';
      case Stage.out:
        return loc == '/connexion' ? null : '/connexion';
      case Stage.select:
        return loc == '/choix' ? null : '/choix';
      case Stage.app:
        if (loc == '/connexion' || loc == '/choix' || loc == '/chargement') return '/accueil';
        return null;
    }
  },
  routes: [
    GoRoute(path: '/chargement', builder: (c, st) => const RestoreScreen()),
    GoRoute(path: '/connexion', builder: (c, st) => const LoginScreen()),
    GoRoute(path: '/choix', builder: (c, st) => const SelectCompanyScreen()),
    StatefulShellRoute.indexedStack(
      builder: (c, st, shell) => HomeShell(shell: shell),
      branches: [
        StatefulShellBranch(
          routes: [GoRoute(path: '/accueil', builder: (c, st) => const HomeScreen())],
        ),
        StatefulShellBranch(
          routes: [
            GoRoute(
              path: '/missions',
              builder: (c, st) => MissionsScreen(tab: st.uri.queryParameters['onglet']),
            ),
          ],
        ),
        StatefulShellBranch(
          routes: [GoRoute(path: '/livreurs', builder: (c, st) => const CouriersScreen())],
        ),
        StatefulShellBranch(
          routes: [GoRoute(path: '/compte', builder: (c, st) => const AccountScreen())],
        ),
      ],
    ),
    GoRoute(
      path: '/missions/:id',
      builder: (c, st) => MissionScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/missions/:id/attribuer',
      builder: (c, st) => AssignScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/livreurs/:id',
      builder: (c, st) => CourierScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(path: '/reclamations', builder: (c, st) => const ClaimsScreen()),
    GoRoute(
      path: '/reclamations/:id',
      builder: (c, st) => ClaimScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(path: '/carte', builder: (c, st) => const FleetMapScreen()),
    GoRoute(path: '/notifications', builder: (c, st) => const NotificationsScreen()),
  ],
  errorBuilder: (c, st) => Scaffold(
    appBar: AppBar(title: const Text('Page introuvable')),
    body: Center(
      child: TextButton(onPressed: () => c.go('/accueil'), child: const Text("Retour à l'accueil")),
    ),
  ),
);

/// Barre basse : Accueil / Missions / Livreurs / Compte (onglets masqués selon les permissions), même style que les autres applications.
class HomeShell extends StatelessWidget {
  const HomeShell({super.key, required this.shell});
  final StatefulNavigationShell shell;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final tabs = [
      (0, Icons.home_outlined, Icons.home_rounded, 'Accueil', s.can('dashboard.read')),
      (1, Icons.inventory_2_outlined, Icons.inventory_2, 'Missions', s.can('missions.read')),
      (2, Icons.groups_outlined, Icons.groups, 'Livreurs', s.can('couriers.read')),
      (3, Icons.person_outline, Icons.person, 'Compte', true),
    ].where((t) => t.$5).toList();
    final cur = shell.currentIndex;
    return Scaffold(
      body: shell,
      bottomNavigationBar: Container(
        decoration: const BoxDecoration(
          color: C.surface,
          border: Border(top: BorderSide(color: C.border)),
          boxShadow: [BoxShadow(color: Color(0x0F000000), blurRadius: 10, offset: Offset(0, -2))],
        ),
        child: SafeArea(
          top: false,
          child: SizedBox(
            height: 64,
            child: Row(
              children: [
                for (final t in tabs)
                  Expanded(
                    child: Semantics(
                      selected: t.$1 == cur,
                      button: true,
                      label: t.$4,
                      child: InkWell(
                        onTap: () => shell.goBranch(t.$1, initialLocation: t.$1 == cur),
                        child: Column(
                          children: [
                            AnimatedContainer(
                              duration: const Duration(milliseconds: 200),
                              height: 3,
                              width: t.$1 == cur ? 36 : 0,
                              decoration: const BoxDecoration(
                                color: C.primary,
                                borderRadius: BorderRadius.vertical(bottom: Radius.circular(3)),
                              ),
                            ),
                            const Spacer(),
                            Badge(
                              isLabelVisible: t.$1 == 3 && s.unread > 0,
                              smallSize: 8,
                              backgroundColor: C.primary,
                              child: Icon(t.$1 == cur ? t.$3 : t.$2, size: 26, color: t.$1 == cur ? C.primary : C.muted),
                            ),
                            const SizedBox(height: 4),
                            ExcludeSemantics(
                              child: Text(
                                t.$4,
                                maxLines: 1,
                                style: TextStyle(fontSize: 12.5, fontWeight: t.$1 == cur ? FontWeight.w800 : FontWeight.w500, color: t.$1 == cur ? C.primary : C.muted),
                              ),
                            ),
                            const Spacer(),
                          ],
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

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
