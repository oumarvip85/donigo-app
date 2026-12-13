import 'package:material_ui/material_ui.dart';

import 'theme.dart';

/// Texte de marque (« DoniGo », « Suivre ») : magenta gras italique, reflet lumineux qui passe en boucle.
/// Animation coupée si l'utilisateur a demandé moins d'animations, et dans les tests ([animate] = false).
class BrandText extends StatefulWidget {
  const BrandText(this.text, {super.key, this.size = 30});
  final String text;
  final double size;

  /// Désactivé dans les tests de widgets (animation infinie).
  static bool animate = true;

  @override
  State<BrandText> createState() => _BrandTextState();
}

class _BrandTextState extends State<BrandText> with SingleTickerProviderStateMixin {
  late final AnimationController a = AnimationController(vsync: this, duration: const Duration(milliseconds: 2600));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final on = BrandText.animate && !(MediaQuery.maybeDisableAnimationsOf(context) ?? false);
    if (on && !a.isAnimating) a.repeat();
    if (!on) a.stop();
  }

  @override
  void dispose() {
    a.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final t = Text(
      widget.text,
      maxLines: 1,
      style: TextStyle(color: Colors.white, fontWeight: FontWeight.w900, fontStyle: FontStyle.italic, fontSize: widget.size, letterSpacing: -.8),
    );
    return AnimatedBuilder(
      animation: a,
      builder: (_, child) {
        final x = -1.5 + a.value * 3; // le reflet traverse le mot de gauche à droite
        return ShaderMask(
          blendMode: BlendMode.srcIn,
          shaderCallback: (r) =>
              LinearGradient(colors: const [C.primary, C.primary, Color(0xFFFF8BDF), C.primary, C.primary], stops: [0, (x - .35).clamp(0, 1), x.clamp(0, 1), (x + .35).clamp(0, 1), 1]).createShader(r),
          child: child,
        );
      },
      child: t,
    );
  }
}
