import 'package:donigo_livreur/core/app_config.dart';
import 'package:donigo_livreur/core/theme.dart';
import 'package:donigo_livreur/core/ui.dart';
import 'package:donigo_livreur/screens/navigate.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Boutons, bandeau et contacts réglés depuis le tableau de bord super administrateur.
void main() {
  tearDown(() => AppConfig.instance.reset());

  testWidgets('boutons : libellé réglé, bouton secondaire masqué, retour à l’origine', (t) async {
    AppConfig.instance.apply({
      'features': {},
      'buttons': {
        'mission_route': {'visible': true, 'label': 'Itinéraire', 'color': null},
        'mission_call': {'visible': false},
      },
    });
    await t.pumpWidget(
      AppConfigScope(
        child: MaterialApp(
          home: Scaffold(
            body: Column(
              children: [
                Btn('Suivre l’itinéraire', cfg: 'mission_route', onPressed: () {}),
                Btn('Appeler', cfg: 'mission_call', kind: K.o, onPressed: () {}),
              ],
            ),
          ),
        ),
      ),
    );
    expect(find.text('Itinéraire'), findsOneWidget);
    expect(find.text('Appeler'), findsNothing);
    AppConfig.instance.reset();
    await t.pump();
    expect(find.text('Suivre l’itinéraire'), findsOneWidget);
    expect(find.text('Appeler'), findsOneWidget);
  });

  testWidgets('bandeau : affiché puis fermé ; contacts du service client', (t) async {
    SharedPreferences.setMockInitialValues({});
    AppConfig.instance.apply({
      'features': {},
      'banner': {'text': 'Forte pluie : prudence sur la route', 'tone': 'info', 'id': 'b1'},
      'contacts': {'phone': '+2250700000000', 'whatsapp': null, 'email': 'aide@example.ci'},
    });
    await t.pumpWidget(
      AppConfigScope(
        child: MaterialApp(
          home: Scaffold(
            body: Column(
              children: [
                const AppBanner(),
                SupportContacts(builder: (c, a) => Column(children: [for (final x in a) Text(x.$1)])),
              ],
            ),
          ),
        ),
      ),
    );
    await t.pump();
    expect(find.text('Forte pluie : prudence sur la route'), findsOneWidget);
    expect(find.text('Appeler'), findsOneWidget);
    expect(find.text('E-mail'), findsOneWidget);
    expect(find.text('WhatsApp'), findsNothing);
    await t.tap(find.byKey(const Key('app-banner-close')));
    await t.pump();
    expect(find.byKey(const Key('app-banner')), findsNothing);
  });

  testWidgets('thème : couleur principale appliquée aux boutons, origine rétablie', (t) async {
    AppConfig.instance.apply({
      'features': {},
      'theme': {'primary': '#2458A6', 'bg': '#FFFFFF'},
    });
    expect(C.primary, const Color(0xFF2458A6));
    expect(C.bg, const Color(0xFFFFFFFF));
    await t.pumpWidget(
      AppConfigScope(
        child: MaterialApp(
          theme: buildTheme(),
          home: Scaffold(
            body: Btn('Suivre l’itinéraire', cfg: 'mission_route', kind: K.o, onPressed: () {}),
          ),
        ),
      ),
    );
    final rich = t.widget<RichText>(find.descendant(of: find.byType(Btn), matching: find.byType(RichText)).first);
    expect(rich.text.style?.color, const Color(0xFF2458A6)); // bouton secondaire : texte couleur principale
    expect(navGreenDark, isNot(const Color(0xFF35102E)));
    AppConfig.instance.reset();
    expect(C.primary, C.defaultPrimary);
    expect(navGreenDark, const Color(0xFF35102E));
  });
}
