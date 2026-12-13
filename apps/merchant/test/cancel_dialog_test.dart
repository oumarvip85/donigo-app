import 'dart:io';

import 'package:donigo_pro/core/theme.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

/// Annulation d'une demande : boîte compacte, motifs suggérés (un toucher remplit le champ), motif facultatif.
void main() {
  // capture : flutter test --dart-define=SHOT=true --update-goldens (écrit test/shots/, non versionné)
  const shot = bool.fromEnvironment('SHOT');

  Future<(Future<String?>, BuildContext)> show(WidgetTester t) async {
    t.view.physicalSize = const Size(1080, 2340);
    t.view.devicePixelRatio = 2.6;
    addTearDown(t.view.reset);
    if (shot) {
      await t.runAsync(() async {
        for (final w in ['Regular', 'Medium', 'Bold', 'Black']) {
          final f = File('/opt/sdk/flutter/bin/cache/artifacts/material_fonts/Roboto-$w.ttf').readAsBytesSync();
          await (FontLoader('Roboto')..addFont(Future.value(ByteData.view(f.buffer)))).load();
        }
      });
    }
    late BuildContext ctx;
    await t.pumpWidget(
      MaterialApp(
        theme: buildTheme(),
        home: Builder(
          builder: (c) {
            ctx = c;
            return const Scaffold(body: SizedBox.expand());
          },
        ),
      ),
    );
    final f = askCancelReason(ctx);
    await t.pumpAndSettle();
    return (f, ctx);
  }

  testWidgets('boîte compacte : motif suggéré touché remplit le champ et est renvoyé', (t) async {
    final (f, _) = await show(t);
    final dialog = t.getRect(find.descendant(of: find.byKey(const Key('cancel-dialog')), matching: find.byType(Material)).first);
    expect(dialog.height, lessThan(t.view.physicalSize.height / t.view.devicePixelRatio * .6), reason: 'boîte compacte, pas pleine hauteur');
    for (final m in cancelReasons) {
      expect(find.text(m), findsOneWidget);
    }
    expect(find.text('Motif (facultatif)'), findsOneWidget);
    await t.tap(find.text('Prix trop élevé'));
    await t.pumpAndSettle();
    expect(t.widget<TextField>(find.byKey(const Key('cancel-reason'))).controller!.text, 'Prix trop élevé');
    if (shot) await expectLater(find.byType(MaterialApp), matchesGoldenFile('shots/annulation.png'));
    await t.tap(find.widgetWithText(FilledButton, 'Annuler la demande'));
    await t.pumpAndSettle();
    expect(await f, 'Prix trop élevé');
  });

  testWidgets('motif facultatif : confirmer sans rien saisir ; « Retour » renvoie null', (t) async {
    var (f, ctx) = await show(t);
    await t.tap(find.widgetWithText(FilledButton, 'Annuler la demande'));
    await t.pumpAndSettle();
    expect(await f, '');
    f = askCancelReason(ctx);
    await t.pumpAndSettle();
    await t.enterText(find.byKey(const Key('cancel-reason')), '  Adresse fausse ');
    await t.tap(find.text('Retour'));
    await t.pumpAndSettle();
    expect(await f, isNull);
  });
}
