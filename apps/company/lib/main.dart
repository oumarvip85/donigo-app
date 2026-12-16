import 'package:flutter/foundation.dart';
import 'package:flutter/semantics.dart';
import 'package:flutter_web_plugins/url_strategy.dart';
import 'package:material_ui/material_ui.dart';

import 'core/app_config.dart';
import 'core/api.dart';
import 'core/push.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'core/vehicles.dart';
import 'router.dart';
import 'screens/account.dart';

void main() {
  if (kIsWeb) usePathUrlStrategy();
  WidgetsFlutterBinding.ensureInitialized();
  if (kIsWeb) SemanticsBinding.instance.ensureSemantics();
  final session = Session(Api());
  runApp(DonigoEntreprise(session: session));
  session.restore();
  AppConfig.instance.start(session.api); // fonctions réglées depuis le tableau de bord
}

class DonigoEntreprise extends StatefulWidget {
  const DonigoEntreprise({super.key, required this.session});
  final Session session;

  @override
  State<DonigoEntreprise> createState() => _DonigoEntrepriseState();
}

class _DonigoEntrepriseState extends State<DonigoEntreprise> {
  late final router = buildRouter(widget.session);
  final messenger = GlobalKey<ScaffoldMessengerState>();
  bool registered = false;

  @override
  void initState() {
    super.initState();
    final s = widget.session;
    Push.onOpen = (d) => router.go(_target(d));
    Push.onForeground = (title, body, d) {
      s.refreshUnread();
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
      Push.register(s.api, Session.t('/devices'));
      VehicleCatalog.load(s.api);
    } else if (!ready && s.stage == Stage.out) {
      registered = false;
    }
  }

  /// Écran ouvert par une notification.
  String _target(Map<String, dynamic> d) {
    return appLink(d['link'] as String?) ?? '/notifications';
  }

  @override
  Widget build(BuildContext context) => SessionScope(
    session: widget.session,
    child: AppConfigScope(
      child: MaterialApp.router(
        title: 'DoniGo Entreprise',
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
