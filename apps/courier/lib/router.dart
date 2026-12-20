import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import 'core/session.dart';
import 'core/theme.dart';
import 'screens/articles.dart';
import 'screens/group.dart';
import 'screens/account.dart';
import 'screens/auth.dart';
import 'screens/call.dart';
import 'screens/earnings.dart';
import 'screens/home.dart';
import 'screens/missions.dart';
import 'screens/reception.dart';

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
    GoRoute(path: '/chargement', builder: (c, st) => const RestoreScreen()),
    GoRoute(path: '/connexion', builder: (c, st) => const LoginScreen()),
    GoRoute(path: '/inscription', builder: (c, st) => const RegisterScreen()),
    GoRoute(path: '/verification', builder: (c, st) => const VerifyScreen()),
    StatefulShellRoute.indexedStack(
      builder: (c, st, shell) => HomeShell(shell: shell),
      branches: [
        StatefulShellBranch(
          routes: [GoRoute(path: '/accueil', builder: (c, st) => const HomeScreen())],
        ),
        StatefulShellBranch(
          routes: [GoRoute(path: '/missions', builder: (c, st) => const MissionsScreen())],
        ),
        StatefulShellBranch(
          routes: [GoRoute(path: '/gains', builder: (c, st) => const EarningsScreen())],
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
      path: '/envois/:id',
      builder: (c, st) => CourierGroupScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(path: '/dossier', builder: (c, st) => const DossierScreen()),
    GoRoute(path: '/notifications', builder: (c, st) => const NotificationsScreen()),
    GoRoute(path: '/appel', builder: (c, st) => const IncomingOfferScreen()),
    GoRoute(path: '/reception', builder: (c, st) => const ReceptionScreen()),
    GoRoute(path: '/articles', builder: (c, st) => const ArticlesScreen()),
  ],
  errorBuilder: (c, st) => Scaffold(
    appBar: AppBar(title: const Text('Page introuvable')),
    body: Center(
      child: TextButton(onPressed: () => c.go('/accueil'), child: const Text('Retour à l’accueil')),
    ),
  ),
);

/// Barre basse : Accueil (en ligne, offres) / Missions / Gains / Compte.
class HomeShell extends StatelessWidget {
  const HomeShell({super.key, required this.shell});
  final StatefulNavigationShell shell;

  @override
  Widget build(BuildContext context) {
    const tabs = [
      (Icons.home_outlined, Icons.home_rounded, 'Accueil'),
      (Icons.route_outlined, Icons.route, 'Missions'),
      (Icons.account_balance_wallet_outlined, Icons.account_balance_wallet, 'Gains'),
      (Icons.person_outline, Icons.person, 'Compte'),
    ];
    final active = SessionScope.of(context).activeMission != null;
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
                for (var i = 0; i < tabs.length; i++)
                  Expanded(
                    child: Semantics(
                      selected: i == shell.currentIndex,
                      button: true,
                      label: tabs[i].$3,
                      child: InkWell(
                        onTap: () => shell.goBranch(i, initialLocation: i == shell.currentIndex),
                        child: Column(
                          children: [
                            AnimatedContainer(
                              duration: const Duration(milliseconds: 200),
                              height: 3,
                              width: i == shell.currentIndex ? 36 : 0,
                              decoration: BoxDecoration(
                                color: C.primary,
                                borderRadius: BorderRadius.vertical(bottom: Radius.circular(3)),
                              ),
                            ),
                            const Spacer(),
                            Badge(
                              isLabelVisible: i == 1 && active,
                              smallSize: 8,
                              backgroundColor: C.primary,
                              child: Icon(i == shell.currentIndex ? tabs[i].$2 : tabs[i].$1, size: 26, color: i == shell.currentIndex ? C.primary : C.muted),
                            ),
                            const SizedBox(height: 4),
                            ExcludeSemantics(
                              child: Text(
                                tabs[i].$3,
                                maxLines: 1,
                                style: TextStyle(fontSize: 12.5, fontWeight: i == shell.currentIndex ? FontWeight.w800 : FontWeight.w500, color: i == shell.currentIndex ? C.primary : C.muted),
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
              if (issue == null) CircularProgressIndicator(color: C.primary) else Icon(Icons.cloud_off_outlined, size: 48, color: C.primary),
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
