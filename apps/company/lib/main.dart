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
  if (kIsWeb) SemanticsBinding.instance.ensureSemantics();
  final session = Session(Api());
  runApp(DonigoEntreprise(session: session));
  session.restore();
}

class DonigoEntreprise extends StatefulWidget {
  const DonigoEntreprise({super.key, required this.session});
  final Session session;

  @override
  State<DonigoEntreprise> createState() => _DonigoEntrepriseState();
}

class _DonigoEntrepriseState extends State<DonigoEntreprise> {
  late final router = buildRouter(widget.session);

  @override
  Widget build(BuildContext context) => SessionScope(
    session: widget.session,
    child: MaterialApp.router(
      title: 'Donigo Entreprise',
      debugShowCheckedModeBanner: false,
      theme: buildTheme(),
      routerConfig: router,
      locale: const Locale('fr'),
      supportedLocales: const [Locale('fr')],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
    ),
  );
}
