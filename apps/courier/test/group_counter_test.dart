import 'package:donigo_livreur/core/price.dart';
import 'package:donigo_livreur/core/ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

/// Envoi groupé : contre-offre colis par colis, certains colis laissés au prix de l'expéditeur.
void main() {
  testWidgets('contre-offre par colis : un seul colis augmenté, les autres inchangés', (t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    final offer = {
      'price_xof': 2800,
      'commission_pct': 10,
      'group': {
        'count': 2,
        'stops': [
          {'id': 'R1', 'commune': 'Yopougon', 'price_xof': 1500},
          {'id': 'R2', 'commune': 'Adjamé', 'price_xof': 1300},
        ],
      },
    };
    Map<String, int>? out;
    await t.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (c) => TextButton(onPressed: () async => out = await askGroupCounter(c, offer), child: const Text('ouvrir')),
        ),
      ),
    );
    await t.tap(find.text('ouvrir'));
    await t.pumpAndSettle();
    expect(find.text('Proposer vos prix colis par colis'), findsOneWidget);
    Btn send() => t.widget<Btn>(find.byKey(const Key('group-counter-send')));
    expect(send().onPressed, isNull); // aucun colis augmenté
    expect(t.widget<PriceStepButton>(find.byKey(const Key('minus-0'))).onPressed, isNull); // jamais sous le prix de l'expéditeur
    await t.tap(find.byKey(const Key('plus-1')));
    await t.pump();
    await t.tap(find.byKey(const Key('plus-1')));
    await t.pump();
    expect(find.textContaining(RegExp(r'Total : 3.000 F CFA')), findsOneWidget);
    expect(send().onPressed, isNotNull);
    send().onPressed!();
    await t.pumpAndSettle();
    expect(out, {'R1': 1500, 'R2': 1500});
  });
}
