import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import 'core/session.dart';
import 'core/theme.dart';
import 'screens/account.dart';
import 'screens/auth.dart';
import 'screens/earnings.dart';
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

const _public = ['/connexion', '/inscription'];

GoRouter buildRouter(Session s) => GoRouter(
  initialLocation: '/accueil',
  refreshListenable: s,
  redirect: (c, st) {
    final loc = st.matchedLocation;
    switch (s.stage) {
      case Stage.loading:
        return loc == '/chargement' ? null : '/chargement';
      case Stage.out:
        return _public.contains(loc) ? null : '/connexion';
      case Stage.verify:
        return loc == '/verification' ? null : '/verification';
      case Stage.app:
        if (_public.contains(loc) || loc == '/verification' || loc == '/chargement') return '/accueil';
        return null;
    }
  },
  routes: [
    GoRoute(path: '/chargement', builder: (c, st) => const Scaffold(body: Center(child: CircularProgressIndicator(color: C.primary)))),
    GoRoute(path: '/connexion', builder: (c, st) => const LoginScreen()),
    GoRoute(path: '/inscription', builder: (c, st) => const RegisterScreen()),
    GoRoute(path: '/verification', builder: (c, st) => const VerifyScreen()),
    StatefulShellRoute.indexedStack(
      builder: (c, st, shell) => HomeShell(shell: shell),
      branches: [
        StatefulShellBranch(routes: [GoRoute(path: '/accueil', builder: (c, st) => const HomeScreen())]),
        StatefulShellBranch(routes: [GoRoute(path: '/missions', builder: (c, st) => const MissionsScreen())]),
        StatefulShellBranch(routes: [GoRoute(path: '/gains', builder: (c, st) => const EarningsScreen())]),
        StatefulShellBranch(routes: [GoRoute(path: '/compte', builder: (c, st) => const AccountScreen())]),
      ],
    ),
    GoRoute(path: '/missions/:id', builder: (c, st) => MissionScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/dossier', builder: (c, st) => const DossierScreen()),
    GoRoute(path: '/notifications', builder: (c, st) => const NotificationsScreen()),
  ],
  errorBuilder: (c, st) => Scaffold(
    appBar: AppBar(title: const Text('Page introuvable')),
    body: Center(child: TextButton(onPressed: () => c.go('/accueil'), child: const Text('Retour à l’accueil'))),
  ),
);

/// Barre basse : Accueil (en ligne, offres) / Missions / Gains / Compte.
class HomeShell extends StatelessWidget {
  const HomeShell({super.key, required this.shell});
  final StatefulNavigationShell shell;

  @override
  Widget build(BuildContext context) {
    const tabs = [
      (Icons.radar_outlined, Icons.radar, 'Accueil'),
      (Icons.route_outlined, Icons.route, 'Missions'),
      (Icons.payments_outlined, Icons.payments, 'Gains'),
      (Icons.person_outline, Icons.person, 'Compte'),
    ];
    return Scaffold(
      body: shell,
      bottomNavigationBar: NavigationBarTheme(
        data: NavigationBarThemeData(
          backgroundColor: C.surface,
          indicatorColor: C.primarySoft,
          height: 64,
          labelTextStyle: WidgetStateProperty.resolveWith(
            (st) => TextStyle(
              fontSize: 12,
              color: st.contains(WidgetState.selected) ? C.primaryDark : C.muted,
              fontWeight: st.contains(WidgetState.selected) ? FontWeight.w700 : FontWeight.w500,
            ),
          ),
        ),
        child: NavigationBar(
          selectedIndex: shell.currentIndex,
          onDestinationSelected: (i) => shell.goBranch(i, initialLocation: i == shell.currentIndex),
          destinations: [
            for (final t in tabs)
              NavigationDestination(icon: Icon(t.$1, color: C.muted), selectedIcon: Icon(t.$2, color: C.primary), label: t.$3),
          ],
        ),
      ),
    );
  }
}
