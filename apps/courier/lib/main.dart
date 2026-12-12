import 'package:flutter/foundation.dart';
import 'package:flutter/semantics.dart';
import 'package:flutter_web_plugins/url_strategy.dart';
import 'package:material_ui/material_ui.dart';

import 'core/api.dart';
import 'core/push.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'router.dart';

void main() {
  if (kIsWeb) usePathUrlStrategy();
  WidgetsFlutterBinding.ensureInitialized();
  // arbre d'accessibilité toujours actif sur le web : lecteurs d'écran et navigation clavier
  if (kIsWeb) SemanticsBinding.instance.ensureSemantics();
  final session = Session(Api());
  runApp(DonigoLivreur(session: session));
  session.restore();
}

class DonigoLivreur extends StatefulWidget {
  const DonigoLivreur({super.key, required this.session});
  final Session session;

  @override
  State<DonigoLivreur> createState() => _DonigoLivreurState();
}

class _DonigoLivreurState extends State<DonigoLivreur> {
  late final router = buildRouter(widget.session);
  final messenger = GlobalKey<ScaffoldMessengerState>();
  bool registered = false;

  @override
  void initState() {
    super.initState();
    final s = widget.session;
    Push.onOpen = (d) => router.go(_target(d));
    Push.onForeground = (title, body, d) {
      messenger.currentState
        ?..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(
            content: Text([title, body].where((x) => x != null && x.isNotEmpty).join(' — ')),
            action: SnackBarAction(label: 'Voir', onPressed: () => router.go(_target(d))),
          ),
        );
    };
    s.addListener(_sync);
  }

  /// Enregistre le téléphone pour le push une fois connecté (une seule fois par session).
  void _sync() {
    final s = widget.session;
    final ready = s.stage == Stage.app;
    if (ready && !registered) {
      registered = true;
      Push.register(s.api, '/courier/devices');
    } else if (!ready && s.stage == Stage.out) {
      registered = false;
    }
  }

  /// Écran ouvert par une notification.
  String _target(Map<String, dynamic> d) {
    final link = '${d['link'] ?? ''}';
    if (link.startsWith('l:/')) return link.substring(2);
    return switch ('${d['type']}') {
      'offer' => '/accueil',
      'mission' || 'tour' => '/missions',
      _ => '/notifications',
    };
  }

  @override
  Widget build(BuildContext context) => SessionScope(
    session: widget.session,
    child: MaterialApp.router(
      title: 'Espace livreurs',
      debugShowCheckedModeBanner: false,
      theme: buildTheme(),
      routerConfig: router,
      scaffoldMessengerKey: messenger,
      locale: const Locale('fr'),
      supportedLocales: const [Locale('fr')],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
    ),
  );
}
