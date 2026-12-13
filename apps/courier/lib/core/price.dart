import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import 'theme.dart';
import 'ui.dart';

const priceStep = 100;

/// Prix pré-rempli d'une contre-offre : prix de l'expéditeur + 500, arrondi à la centaine.
int counterStart(num price) => (((price + 500) / priceStep).ceil()) * priceStep;

/// Net livreur, même calcul que le serveur : prix − commission (arrondie vers le bas).
int netOf(int price, num? pct) => price - (price * ((pct ?? 0) * 100).round()) ~/ 10000;

/// Contre-offre : feuille avec le prix pré-rempli, fond dégradé, montant centré, − / + de 100 F CFA.
/// Renvoie le prix choisi, ou null si annulé.
Future<int?> askCounterPrice(BuildContext context, Map offer) => showModalBottomSheet<int>(
  context: context,
  isScrollControlled: true,
  backgroundColor: Colors.white,
  shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(26))),
  builder: (_) => CounterSheet(offer: offer),
);

class CounterSheet extends StatefulWidget {
  const CounterSheet({super.key, required this.offer});
  final Map offer;
  @override
  State<CounterSheet> createState() => _CounterSheetState();
}

class _CounterSheetState extends State<CounterSheet> {
  late final int base = (widget.offer['price_xof'] as num).toInt();
  late final c = TextEditingController(text: '${counterStart(base)}')..addListener(() => setState(() {}));

  int get value => int.tryParse(c.text) ?? 0;
  bool get ok => value > base;

  void step(int d) {
    final next = value + d;
    final floor = base + priceStep;
    c.text = '${next < floor ? floor : next}';
  }

  @override
  void dispose() {
    c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Padding(
    padding: EdgeInsets.fromLTRB(20, 12, 20, 20 + MediaQuery.viewInsetsOf(context).bottom),
    child: SafeArea(
      top: false,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            width: 44,
            height: 5,
            decoration: BoxDecoration(color: C.border, borderRadius: BorderRadius.circular(3)),
          ),
          const SizedBox(height: 16),
          const Text(
            'Proposer un autre prix',
            style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800, color: C.text),
          ),
          const SizedBox(height: 6),
          Text(
            'Prix de l’expéditeur : ${Fmt.xof(base)}. Votre prix doit être supérieur ; l’expéditeur l’accepte ou non.',
            textAlign: TextAlign.center,
            style: const TextStyle(color: C.muted, fontSize: 13.5),
          ),
          const SizedBox(height: 18),
          PriceBox(
            controller: c,
            onStep: step,
            onDone: ok ? () => Navigator.pop(context, value) : null,
            error: c.text.isNotEmpty && !ok ? 'Indiquez un prix supérieur à ${Fmt.xof(base)}.' : null,
            help: ok ? 'Vous recevrez ${Fmt.xof(netOf(value, widget.offer['commission_pct'] as num?))} après commission.' : null,
            minusEnabled: value - priceStep > base,
          ),
          const SizedBox(height: 18),
          Btn('Envoyer ma proposition', icon: Icons.send, onPressed: ok ? () => Navigator.pop(context, value) : null),
          const SizedBox(height: 4),
          Btn('Annuler', kind: K.t, onPressed: () => Navigator.pop(context)),
        ],
      ),
    ),
  );
}

/// Champ prix : fond dégradé, montant centré, grand, gras, blanc ; − et + de part et d'autre.
class PriceBox extends StatelessWidget {
  const PriceBox({super.key, required this.controller, required this.onStep, this.onDone, this.help, this.error, this.minusEnabled = true});
  final TextEditingController controller;
  final void Function(int delta) onStep;
  final VoidCallback? onDone;
  final String? help;
  final String? error;
  final bool minusEnabled;

  @override
  Widget build(BuildContext context) => Column(
    children: [
      const Text(
        'Votre prix (F CFA)',
        style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14, color: C.text),
      ),
      const SizedBox(height: 8),
      Row(
        children: [
          PriceStepButton(add: false, onPressed: minusEnabled ? () => onStep(-priceStep) : null),
          const SizedBox(width: 10),
          Expanded(
            child: Container(
              height: 76,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                gradient: const LinearGradient(colors: [C.primary, C.heroEnd, C.plum], begin: Alignment.topLeft, end: Alignment.bottomRight, stops: [0, .65, 1]),
                borderRadius: BorderRadius.circular(20),
                border: error != null ? Border.all(color: C.error, width: 2) : null,
                boxShadow: [BoxShadow(color: C.primary.withValues(alpha: .3), blurRadius: 14, offset: const Offset(0, 6))],
              ),
              child: Semantics(
                label: 'Votre prix en francs CFA',
                child: TextField(
                  controller: controller,
                  keyboardType: TextInputType.number,
                  textInputAction: TextInputAction.done,
                  textAlign: TextAlign.center,
                  inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(8)],
                  cursorColor: Colors.white,
                  onSubmitted: (_) => onDone?.call(),
                  style: const TextStyle(color: Colors.white, fontSize: 34, fontWeight: FontWeight.w900, letterSpacing: .5),
                  decoration: const InputDecoration(
                    filled: false,
                    border: InputBorder.none,
                    enabledBorder: InputBorder.none,
                    focusedBorder: InputBorder.none,
                    errorBorder: InputBorder.none,
                    isDense: true,
                    contentPadding: EdgeInsets.zero,
                    hintText: '0',
                    hintStyle: TextStyle(color: Colors.white70, fontSize: 34, fontWeight: FontWeight.w900),
                  ),
                ),
              ),
            ),
          ),
          const SizedBox(width: 10),
          PriceStepButton(add: true, onPressed: () => onStep(priceStep)),
        ],
      ),
      if (error != null)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Text(
            error!,
            textAlign: TextAlign.center,
            style: const TextStyle(color: C.error, fontWeight: FontWeight.w600),
          ),
        ),
      if (help != null)
        Padding(
          padding: const EdgeInsets.only(top: 14),
          child: Text(
            help!,
            textAlign: TextAlign.center,
            style: const TextStyle(color: C.success, fontWeight: FontWeight.w700, fontSize: 14),
          ),
        ),
    ],
  );
}

class PriceStepButton extends StatelessWidget {
  const PriceStepButton({super.key, required this.add, this.onPressed});
  final bool add;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    final on = onPressed != null;
    return Semantics(
      button: true,
      enabled: on,
      label: add ? 'Augmenter de 100 F CFA' : 'Diminuer de 100 F CFA',
      excludeSemantics: true,
      child: Material(
        color: on ? C.primarySoft : C.border.withValues(alpha: .5),
        shape: const CircleBorder(),
        child: InkWell(
          customBorder: const CircleBorder(),
          onTap: onPressed,
          child: SizedBox(width: 48, height: 48, child: Icon(add ? Icons.add : Icons.remove, color: on ? C.primary : C.muted)),
        ),
      ),
    );
  }
}
