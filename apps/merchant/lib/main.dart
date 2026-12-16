import 'package:flutter/foundation.dart';
import 'package:flutter/semantics.dart';
import 'package:flutter_web_plugins/url_strategy.dart';
import 'package:material_ui/material_ui.dart';

import 'core/api.dart';
import 'core/app_config.dart';
import 'core/push.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'core/vehicles.dart';
import 'router.dart';

void main() {
  if (kIsWeb) usePathUrlStrategy();
  WidgetsFlutterBinding.ensureInitialized();
  // arbre d'accessibilité toujours actif sur le web : lecteurs d'écran et navigation clavier
  if (kIsWeb) SemanticsBinding.instance.ensureSemantics();
  final session = Session(Api());
  runApp(DonigoPro(session: session));
  session.restore();
  AppConfig.instance.start(session.api); // fonctions réglées depuis le tableau de bord
}

class DonigoPro extends StatefulWidget {
  const DonigoPro({super.key, required this.session});
  final Session session;

  @override
  State<DonigoPro> createState() => _DonigoProState();
}

class _DonigoProState extends State<DonigoPro> {
  late final router = buildRouter(widget.session);
  final messenger = GlobalKey<ScaffoldMessengerState>();
  bool registered = false;

  @override
  void initState() {
    super.initState();
    final s = widget.session;
    Push.onOpen = (d) => router.go(_target(d));
    Push.onForeground = (title, body, d) {
      s.setUnread(s.unread + 1);
      // déjà sur l'écran concerné (ex. contre-offre pendant la recherche) : il s'actualise seul, pas de bandeau qui masque l'écran
      if (router.routerDelegate.currentConfiguration.uri.toString() == _target(d)) return;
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
    final ready = s.stage == Stage.personal;
    if (ready && !registered) {
      registered = true;
      Push.register(s.api, '/sender/devices');
      VehicleCatalog.load(s.api);
    } else if (!ready && s.stage == Stage.out) {
      registered = false;
    }
  }

  /// Écran ouvert par une notification.
  String _target(Map<String, dynamic> d) {
    final link = '${d['link'] ?? ''}';
    return link.startsWith('s:/') ? link.substring(2) : '/alertes';
  }

  @override
  Widget build(BuildContext context) => SessionScope(
    session: widget.session,
    child: AppConfigScope(
      child: MaterialApp.router(
        title: 'Espace expéditeurs',
        debugShowCheckedModeBanner: false,
        theme: buildTheme(),
        builder: (c, child) => AppGate(child: child ?? const SizedBox.shrink()),
        routerConfig: router,
        scaffoldMessengerKey: messenger,
        locale: const Locale('fr'),
        supportedLocales: const [Locale('fr')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
      ),
    ),
  );
}
