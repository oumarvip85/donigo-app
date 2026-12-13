import 'package:material_ui/material_ui.dart';

import 'theme.dart';

/// Logo officiel DoniGo (kit « Le pli ») : fichier fourni, jamais retapé, recoloré ni animé.
class BrandLogo extends StatelessWidget {
  const BrandLogo({super.key, this.height = 30});
  final double height;

  @override
  Widget build(BuildContext context) => Image.asset('assets/brand/donigo-horizontal.png', key: const Key('logo'), height: height, semanticLabel: 'DoniGo', filterQuality: FilterQuality.medium);
}

/// Texte d'action de marque (« Suivre ») : magenta gras, statique.
class BrandText extends StatelessWidget {
  const BrandText(this.text, {super.key, this.size = 26});
  final String text;
  final double size;

  @override
  Widget build(BuildContext context) => Text(
    text,
    maxLines: 1,
    style: TextStyle(color: C.primary, fontWeight: FontWeight.w800, fontSize: size, letterSpacing: -.4),
  );
}
