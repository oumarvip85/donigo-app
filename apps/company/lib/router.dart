import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import 'core/session.dart';
import 'core/theme.dart';
import 'screens/account.dart';
import 'screens/auth.dart';
import 'screens/claims.dart';
import 'screens/couriers.dart';
import 'screens/home.dart';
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
    GoRoute(
      path: '/chargement',
      builder: (c, st) => const Scaffold(body: Center(child: CircularProgressIndicator(color: C.primary))),
    ),
    GoRoute(path: '/connexion', builder: (c, st) => const LoginScreen()),
    GoRoute(path: '/choix', builder: (c, st) => const SelectCompanyScreen()),
    StatefulShellRoute.indexedStack(
      builder: (c, st, shell) => HomeShell(shell: shell),
      branches: [
        StatefulShellBranch(routes: [GoRoute(path: '/accueil', builder: (c, st) => const HomeScreen())]),
        StatefulShellBranch(routes: [GoRoute(path: '/missions', builder: (c, st) => MissionsScreen(tab: st.uri.queryParameters['onglet']))]),
        StatefulShellBranch(routes: [GoRoute(path: '/livreurs', builder: (c, st) => const CouriersScreen())]),
        StatefulShellBranch(routes: [GoRoute(path: '/compte', builder: (c, st) => const AccountScreen())]),
      ],
    ),
    GoRoute(path: '/missions/:id', builder: (c, st) => MissionScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/missions/:id/attribuer', builder: (c, st) => AssignScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/livreurs/:id', builder: (c, st) => CourierScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/reclamations', builder: (c, st) => const ClaimsScreen()),
    GoRoute(path: '/reclamations/:id', builder: (c, st) => ClaimScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/notifications', builder: (c, st) => const NotificationsScreen()),
  ],
  errorBuilder: (c, st) => Scaffold(
    appBar: AppBar(title: const Text('Page introuvable')),
    body: Center(child: TextButton(onPressed: () => c.go('/accueil'), child: const Text("Retour à l'accueil"))),
  ),
);

/// Barre basse : Aujourd'hui / Missions / Livreurs / Compte (onglets masqués selon les permissions).
class HomeShell extends StatelessWidget {
  const HomeShell({super.key, required this.shell});
  final StatefulNavigationShell shell;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final tabs = [
      (0, Icons.today_outlined, Icons.today, "Aujourd'hui", s.can('dashboard.read')),
      (1, Icons.local_shipping_outlined, Icons.local_shipping, 'Missions', s.can('missions.read')),
      (2, Icons.groups_outlined, Icons.groups, 'Livreurs', s.can('couriers.read')),
      (3, Icons.person_outline, Icons.person, 'Compte', true),
    ].where((t) => t.$5).toList();
    final sel = tabs.indexWhere((t) => t.$1 == shell.currentIndex);
    return Scaffold(
      body: shell,
      bottomNavigationBar: NavigationBar(
        backgroundColor: C.surface,
        indicatorColor: C.primarySoft,
        selectedIndex: sel < 0 ? tabs.length - 1 : sel,
        onDestinationSelected: (i) => shell.goBranch(tabs[i].$1, initialLocation: tabs[i].$1 == shell.currentIndex),
        destinations: [
          for (final t in tabs) NavigationDestination(icon: Icon(t.$2), selectedIcon: Icon(t.$3, color: C.primaryDark), label: t.$4),
        ],
      ),
    );
  }
}
