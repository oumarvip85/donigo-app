import 'package:flutter/foundation.dart';
import 'package:flutter/semantics.dart';
import 'package:flutter_web_plugins/url_strategy.dart';
import 'package:material_ui/material_ui.dart';

import 'core/api.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'router.dart';

void main() {
  if (kIsWeb) usePathUrlStrategy();
  WidgetsFlutterBinding.ensureInitialized();
  // arbre d'accessibilité toujours actif sur le web : lecteurs d'écran et navigation clavier
  if (kIsWeb) SemanticsBinding.instance.ensureSemantics();
  final session = Session(Api());
  runApp(DonigoPro(session: session));
  session.restore();
}

class DonigoPro extends StatefulWidget {
  const DonigoPro({super.key, required this.session});
  final Session session;

  @override
  State<DonigoPro> createState() => _DonigoProState();
}

class _DonigoProState extends State<DonigoPro> {
  late final router = buildRouter(widget.session);

  @override
  Widget build(BuildContext context) => SessionScope(
    session: widget.session,
    child: MaterialApp.router(
      title: 'Espace expéditeurs',
      debugShowCheckedModeBanner: false,
      theme: buildTheme(),
      routerConfig: router,
      locale: const Locale('fr'),
      supportedLocales: const [Locale('fr')],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
    ),
  );
}
