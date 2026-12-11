import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import 'core/session.dart';
import 'core/theme.dart';
import 'screens/account.dart';
import 'screens/auth.dart';
import 'screens/batches.dart';
import 'screens/batch_flow.dart';
import 'screens/dashboard.dart';
import 'screens/finance.dart';
import 'screens/money.dart';
import 'screens/requests.dart';
import 'screens/send.dart';
import 'screens/sender.dart';
import 'screens/shipment.dart';
import 'screens/support.dart';
import 'screens/team.dart';

class SessionScope extends InheritedNotifier<Session> {
  const SessionScope({
    super.key,
    required Session session,
    required super.child,
  }) : super(notifier: session);
  static Session of(BuildContext c) =>
      c.dependOnInheritedWidgetOfExactType<SessionScope>()!.notifier!;
  static Session read(BuildContext c) =>
      c.getInheritedWidgetOfExactType<SessionScope>()!.notifier!;
}

extension Ctx on BuildContext {
  Session get session => SessionScope.read(this);
}

const _public = ['/connexion', '/inscription'];

/// Espace expéditeur (place de marché, phase C) : accessible au particulier et au membre autorisé d'une organisation.
const _senderPrefixes = ['/expedier', '/demandes', '/livraisons', '/alertes', '/moncompte', '/adresses', '/destinataires', '/reclamations', '/aide'];
bool _isSender(String loc) => _senderPrefixes.any((p) => loc == p || loc.startsWith('$p/'));

GoRouter buildRouter(Session s) => GoRouter(
  initialLocation: '/aujourdhui',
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
      case Stage.select:
        return loc == '/choix' ? null : '/choix';
      case Stage.personal:
        // espace expéditeur particulier : demandes ouvertes + ouverture facultative d'un compte professionnel
        if (_isSender(loc) || loc == '/inscription') return null;
        return '/expedier';
      case Stage.app:
        if (s.pending &&
            loc != '/inscription' &&
            loc != '/compte' &&
            !loc.startsWith('/assistance') &&
            !_isSender(loc) &&
            loc != '/profil')
          return '/inscription';
        if (_public.contains(loc) && !(loc == '/inscription' && s.pending) ||
            _isSender(loc) && !s.can('shipments.create') ||
            loc == '/choix' ||
            loc == '/chargement')
          return '/aujourdhui';
        return null;
    }
  },
  routes: [
    GoRoute(
      path: '/chargement',
      builder: (c, st) => const Scaffold(
        body: Center(child: CircularProgressIndicator(color: C.primary)),
      ),
    ),
    GoRoute(path: '/connexion', builder: (c, st) => const LoginScreen()),
    GoRoute(path: '/inscription', builder: (c, st) => const RegisterScreen()),
    GoRoute(path: '/choix', builder: (c, st) => const SelectOrgScreen()),
    StatefulShellRoute.indexedStack(
      builder: (c, st, shell) => HomeShell(shell: shell),
      branches: [
        StatefulShellBranch(
          routes: [
            GoRoute(
              path: '/aujourdhui',
              builder: (c, st) => const DashboardScreen(),
            ),
          ],
        ),
        StatefulShellBranch(
          routes: [
            GoRoute(path: '/lots', builder: (c, st) => const BatchesScreen()),
          ],
        ),
        StatefulShellBranch(
          routes: [
            GoRoute(
              path: '/factures',
              builder: (c, st) => const InvoicesScreen(),
            ),
          ],
        ),
        StatefulShellBranch(
          routes: [
            GoRoute(path: '/compte', builder: (c, st) => const AccountScreen()),
          ],
        ),
      ],
    ),
    GoRoute(path: '/lots/nouveau', builder: (c, st) => const NewBatchScreen()),
    GoRoute(
      path: '/lots/:id',
      builder: (c, st) => BatchScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/lots/:id/verification',
      builder: (c, st) => BatchReviewScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/lots/:id/ligne/:no',
      builder: (c, st) => LineEditScreen(
        id: st.pathParameters['id']!,
        no: int.parse(st.pathParameters['no']!),
      ),
    ),
    GoRoute(
      path: '/lots/:id/devis',
      builder: (c, st) => QuoteScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/lots/:id/creneau',
      builder: (c, st) => SlotScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/lots/:id/reserve',
      builder: (c, st) => BookedScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/colis/:id',
      builder: (c, st) => ShipmentScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(
      path: '/etiquettes',
      builder: (c, st) => LabelsScreen(
        batch: st.uri.queryParameters['lot'],
        ids: st.uri.queryParameters['colis']?.split(','),
      ),
    ),
    GoRoute(
      path: '/envoyer',
      builder: (c, st) =>
          SendScreen(draft: st.uri.queryParameters['brouillon']),
    ),
    GoRoute(path: '/expedier', builder: (c, st) => const SenderHomeScreen()),
    GoRoute(path: '/demandes/nouvelle', builder: (c, st) => NewRequestScreen(from: st.uri.queryParameters['depuis'])),
    GoRoute(path: '/demandes/:id', builder: (c, st) => RequestScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/demandes/:id/messages', builder: (c, st) => ChatScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/demandes/:id/avis', builder: (c, st) => ReviewScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/demandes/:id/relivraison', builder: (c, st) => RetryScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/demandes/:id/reclamation', builder: (c, st) => NewClaimScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/livraisons', builder: (c, st) => DeliveriesScreen(q: st.uri.queryParameters['q'])),
    GoRoute(path: '/alertes', builder: (c, st) => const SenderNotificationsScreen()),
    GoRoute(path: '/moncompte', builder: (c, st) => const SenderAccountScreen()),
    GoRoute(path: '/moncompte/profil', builder: (c, st) => const ProfileEditScreen()),
    GoRoute(path: '/moncompte/parametres', builder: (c, st) => const SenderSettingsScreen()),
    GoRoute(path: '/moncompte/recus', builder: (c, st) => const ReceiptsScreen()),
    GoRoute(path: '/moncompte/:kind', builder: (c, st) => InfoScreen(kind: st.pathParameters['kind']!)),
    GoRoute(path: '/adresses', builder: (c, st) => AddressesScreen(pick: st.uri.queryParameters['choisir'] == '1')),
    GoRoute(path: '/adresses/nouvelle', builder: (c, st) => const AddressEditScreen()),
    GoRoute(path: '/adresses/:id', builder: (c, st) => AddressEditScreen(initial: st.extra as Map?)),
    GoRoute(path: '/destinataires', builder: (c, st) => RecipientsScreen(pick: st.uri.queryParameters['choisir'] == '1')),
    GoRoute(path: '/destinataires/nouveau', builder: (c, st) => const RecipientEditScreen()),
    GoRoute(path: '/destinataires/:id', builder: (c, st) => RecipientEditScreen(initial: st.extra as Map?)),
    GoRoute(path: '/reclamations', builder: (c, st) => const ClaimsScreen()),
    GoRoute(path: '/reclamations/:id', builder: (c, st) => ClaimScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/aide', builder: (c, st) => HelpScreen(section: st.uri.queryParameters['section'])),
    GoRoute(path: '/aide/nouvelle', builder: (c, st) => SenderNewTicketScreen(request: st.uri.queryParameters['demande'], subject: st.uri.queryParameters['sujet'])),
    GoRoute(path: '/aide/discussions/:id', builder: (c, st) => SenderTicketScreen(id: st.pathParameters['id']!)),
    GoRoute(path: '/equipe', builder: (c, st) => const TeamScreen()),
    GoRoute(
      path: '/factures/:id',
      builder: (c, st) => InvoiceScreen(id: st.pathParameters['id']!),
    ),
    GoRoute(path: '/depenses', builder: (c, st) => const ExpensesScreen()),
    GoRoute(path: '/facturation', builder: (c, st) => const BillingScreen()),
    GoRoute(
      path: '/notifications',
      builder: (c, st) => const NotificationsScreen(),
    ),
    GoRoute(path: '/profil', builder: (c, st) => const ProfileScreen()),
    GoRoute(path: '/encaissements', builder: (c, st) => const CodScreen()),
    GoRoute(path: '/reversements', builder: (c, st) => const PayoutsScreen()),
    GoRoute(path: '/assistance', builder: (c, st) => const SupportScreen()),
    GoRoute(
      path: '/assistance/nouveau',
      builder: (c, st) =>
          NewTicketScreen(shipment: st.uri.queryParameters['colis']),
    ),
    GoRoute(
      path: '/assistance/:id',
      builder: (c, st) => TicketScreen(id: st.pathParameters['id']!),
    ),
  ],
  errorBuilder: (c, st) => Scaffold(
    appBar: AppBar(title: const Text('Page introuvable')),
    body: Center(
      child: TextButton(
        onPressed: () => c.go('/aujourdhui'),
        child: const Text("Retour à l'accueil"),
      ),
    ),
  ),
);

/// Barre basse professionnelle : Aujourd'hui / Lots / Factures / Compte.
class HomeShell extends StatelessWidget {
  const HomeShell({super.key, required this.shell});
  final StatefulNavigationShell shell;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final tabs = [
      (Icons.today_outlined, Icons.today, "Aujourd'hui", true),
      (
        Icons.inventory_2_outlined,
        Icons.inventory_2,
        'Lots',
        s.can('shipments.read'),
      ),
      (
        Icons.receipt_long_outlined,
        Icons.receipt_long,
        'Factures',
        s.can('invoices.read'),
      ),
      (Icons.person_outline, Icons.person, 'Compte', true),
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
              color: st.contains(WidgetState.selected)
                  ? C.primaryDark
                  : C.muted,
              fontWeight: st.contains(WidgetState.selected)
                  ? FontWeight.w700
                  : FontWeight.w500,
            ),
          ),
        ),
        child: NavigationBar(
          selectedIndex: shell.currentIndex,
          onDestinationSelected: (i) {
            if (!tabs[i].$4) return;
            shell.goBranch(i, initialLocation: i == shell.currentIndex);
          },
          destinations: [
            for (final t in tabs)
              NavigationDestination(
                icon: Icon(t.$1, color: t.$4 ? C.muted : C.disabled),
                selectedIcon: Icon(t.$2, color: C.primary),
                label: t.$3,
                enabled: t.$4,
                tooltip: t.$4
                    ? null
                    : '${t.$3} : accès non autorisé pour votre rôle',
              ),
          ],
        ),
      ),
    );
  }
}
