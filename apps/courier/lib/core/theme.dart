import 'package:material_ui/material_ui.dart';

/// Jetons de la charte (spécification §couleurs). Magenta réservé aux actions et états actifs.
class C {
  // couleur principale : prune DoniGo #4A1640 (remplace le magenta ; aplats, plus de dégradés roses)
  static Color primary = const Color(0xFF4A1640);
  static Color primaryDark = const Color(0xFF4A1640);
  static Color primarySoft = const Color(0xFFF1EBF0); // teinte claire neutre (remplace le rose pâle)
  static Color plum = const Color(0xFF4A1640);
  static Color heroEnd = const Color(0xFF4A1640);
  static Color bg = const Color(0xFFF5F6FA);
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
  // Couleurs d'origine (thème réglable depuis le tableau de bord : couleur principale et fond des écrans)
  static const defaultPrimary = Color(0xFF4A1640);
  static const defaultPrimarySoft = Color(0xFFF1EBF0);
  static const defaultBg = Color(0xFFF5F6FA);

  /// Applique le thème réglé (null = couleur d'origine). La teinte claire suit la couleur principale.
  static bool applyTheme({Color? primary, Color? bg}) {
    final p = primary ?? defaultPrimary, b = bg ?? defaultBg;
    if (p == C.primary && b == C.bg) return false;
    C.primary = C.primaryDark = C.plum = C.heroEnd = p;
    C.primarySoft = p == defaultPrimary ? defaultPrimarySoft : Color.lerp(Colors.white, p, .09)!;
    C.bg = b;
    return true;
  }

  // Séries de graphiques (palette validée en phase D)
  static const series = [Color(0xFF4A1640), Color(0xFFB86E00), Color(0xFF2458A6), Color(0xFF8A8F9C)];
}

/// Fond des boutons principaux : prune DoniGo uni (#4A1640).
LinearGradient get brandGradient => LinearGradient(colors: [C.primary, C.primary]);

/// Fond prune d'un bouton principal (découpé à la forme du bouton) ; désactivé, fond gris habituel.
/// Le fond est désormais la couleur du bouton (découpée à sa forme pilule) : ce constructeur ne peint plus rien.
Widget gradientBackground(BuildContext context, Set<WidgetState> states, Widget? child) => child ?? const SizedBox.shrink();

/// Fond uni (boutons rouges, blancs…) : annule le dégradé du thème.
Widget plainBackground(BuildContext context, Set<WidgetState> states, Widget? child) => child ?? const SizedBox.shrink();

ThemeData buildTheme() {
  final scheme = ColorScheme.fromSeed(seedColor: C.primary, primary: C.primaryDark, surface: C.surface, error: C.error, surfaceTint: Colors.transparent);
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
    // boîtes de dialogue et feuilles : fond blanc, sans teinte
    dialogTheme: const DialogThemeData(backgroundColor: Colors.white, surfaceTintColor: Colors.transparent),
    bottomSheetTheme: const BottomSheetThemeData(backgroundColor: Colors.white, surfaceTintColor: Colors.transparent),
    // boutons pleins : prune uni
    filledButtonTheme: FilledButtonThemeData(
      style: ButtonStyle(backgroundColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.disabled) ? C.disabled : C.primary), shape: const WidgetStatePropertyAll(StadiumBorder())),
    ),
    // boutons à contour : forme pilule, contour prune épais (modèle « Plusieurs colis »)
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: ButtonStyle(
        foregroundColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.disabled) ? C.muted : C.primaryDark),
        side: WidgetStateProperty.resolveWith((s) => BorderSide(color: s.contains(WidgetState.disabled) ? C.border : C.primaryDark, width: 2)),
        shape: const WidgetStatePropertyAll(StadiumBorder()),
      ),
    ),
    elevatedButtonTheme: ElevatedButtonThemeData(style: ElevatedButton.styleFrom(shape: const StadiumBorder())),
  );
}
