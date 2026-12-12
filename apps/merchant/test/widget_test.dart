import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  test('Fmt : montants avec espace fine insécable, signe, zéro', () {
    expect(Fmt.xof(1250000).replaceAll(RegExp(r'\s'), ' '), '1 250 000 F CFA');
    expect(Fmt.int_(-500), '-500');
    expect(Fmt.int_(null), '0');
  });

  test('ApiError conserve code et champs', () {
    final e = ApiError(422, 'validation_failed', 'Données invalides', {'email': 'Requis'});
    expect(e.field('email'), 'Requis');
    expect(e.code, 'validation_failed');
  });

  testWidgets('Btn désactivé sans action, Pill et Alert rendus', (t) async {
    var n = 0;
    await t.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: Column(
            children: [
              Btn('Valider', onPressed: () => n++),
              const Btn('Inactif'),
              const Pill('Livré', tone: Tone.success),
              const Alert('Paiement indisponible', tone: Tone.warn),
            ],
          ),
        ),
      ),
    );
    await t.tap(find.text('Valider'));
    await t.tap(find.text('Inactif'), warnIfMissed: false);
    expect(n, 1);
    expect(find.text('Livré'), findsOneWidget);
    expect(find.text('Paiement indisponible'), findsOneWidget);
  });
}
