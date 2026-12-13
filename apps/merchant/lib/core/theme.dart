import 'package:material_ui/material_ui.dart';

/// Jetons de la charte (spécification §couleurs). Magenta réservé aux actions et états actifs.
class C {
  static const primary = Color(0xFFD10AA4);
  static const primaryDark = Color(0xFFAA087F);
  static const primarySoft = Color(0xFFFCE8F6);
  static const plum = Color(0xFF30132F);
  static const heroEnd = Color(0xFF9B087D);
  static const bg = Color(0xFFF5F6FA);
  static const surface = Color(0xFFFFFFFF);
  static const text = Color(0xFF191B26);
  static const muted = Color(0xFF626777);
  static const border = Color(0xFFE1E4EC);
  static const disabled = Color(0xFFE9EAF0);
  static const success = Color(0xFF087D5D);
  static const successSoft = Color(0xFFE0F5EC);
  static const warn = Color(0xFF805500);
  static const warnSoft = Color(0xFFFFF2CC);
  static const error = Color(0xFFB42336);
  static const errorSoft = Color(0xFFFDE8EC);
  static const info = Color(0xFF2458A6);
  static const infoSoft = Color(0xFFEAF1FF);
  static const switchOff = Color(0xFFB8BDCA);
  // Séries de graphiques (palette validée en phase D)
  static const series = [Color(0xFFD10AA4), Color(0xFFB86E00), Color(0xFF2458A6), Color(0xFF8A8F9C)];
}

/// Dégradé de marque des boutons roses (comme le champ prix) : magenta → prune, en diagonale.
const brandGradient = LinearGradient(colors: [C.primary, C.heroEnd, C.plum], begin: Alignment.topLeft, end: Alignment.bottomRight, stops: [0, .65, 1]);

/// Fond dégradé d'un bouton rose (découpé à la forme du bouton) ; désactivé, fond gris habituel.
Widget gradientBackground(BuildContext context, Set<WidgetState> states, Widget? child) => states.contains(WidgetState.disabled)
    ? (child ?? const SizedBox.shrink())
    : DecoratedBox(
        decoration: const BoxDecoration(gradient: brandGradient),
        child: child,
      );

/// Fond uni (boutons rouges, blancs…) : annule le dégradé du thème.
Widget plainBackground(BuildContext context, Set<WidgetState> states, Widget? child) => child ?? const SizedBox.shrink();

ThemeData buildTheme() {
  final scheme = ColorScheme.fromSeed(seedColor: C.primary, primary: C.primaryDark, surface: C.surface, error: C.error);
  OutlineInputBorder b(Color c, [double w = 1]) => OutlineInputBorder(
    borderRadius: BorderRadius.circular(10),
    borderSide: BorderSide(color: c, width: w),
  );
  return ThemeData(
    colorScheme: scheme,
    scaffoldBackgroundColor: C.bg,
    fontFamily: 'Roboto',
    appBarTheme: const AppBarTheme(
      backgroundColor: C.surface,
      foregroundColor: C.text,
      elevation: 0,
      scrolledUnderElevation: 0.5,
      centerTitle: false,
      titleTextStyle: TextStyle(color: C.text, fontSize: 18, fontWeight: FontWeight.w700),
    ),
    textTheme: const TextTheme(
      bodyMedium: TextStyle(color: C.text, fontSize: 15),
      bodySmall: TextStyle(color: C.muted, fontSize: 13),
    ),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: C.surface,
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 16),
      border: b(C.border),
      enabledBorder: b(C.border),
      focusedBorder: b(C.primary, 2),
      errorBorder: b(C.error),
      focusedErrorBorder: b(C.error, 2),
      disabledBorder: b(C.disabled),
      errorMaxLines: 3,
    ),
    switchTheme: SwitchThemeData(
      thumbColor: const WidgetStatePropertyAll(Colors.white),
      trackColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? C.primary : C.switchOff),
      trackOutlineColor: const WidgetStatePropertyAll(Colors.transparent),
    ),
    checkboxTheme: CheckboxThemeData(fillColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? C.primary : null)),
    snackBarTheme: const SnackBarThemeData(behavior: SnackBarBehavior.floating),
    dividerTheme: const DividerThemeData(color: C.border, space: 1),
    // boutons pleins roses : dégradé de marque
    filledButtonTheme: const FilledButtonThemeData(style: ButtonStyle(backgroundBuilder: gradientBackground)),
  );
}
