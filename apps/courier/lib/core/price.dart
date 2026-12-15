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

/// Envoi groupé : contre-offre colis par colis. Chaque colis part du prix de l'expéditeur ; le livreur augmente ceux qu'il veut.
/// Renvoie les prix par colis (identifiant de la demande → prix), ou null si annulé.
Future<Map<String, int>?> askGroupCounter(BuildContext context, Map offer) => showModalBottomSheet<Map<String, int>>(
  context: context,
  isScrollControlled: true,
  backgroundColor: Colors.white,
  shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(26))),
  builder: (_) => GroupCounterSheet(offer: offer),
);

class GroupCounterSheet extends StatefulWidget {
  const GroupCounterSheet({super.key, required this.offer});
  final Map offer;
  @override
  State<GroupCounterSheet> createState() => _GroupCounterSheetState();
}

class _GroupCounterSheetState extends State<GroupCounterSheet> {
  late final List<Map> stops = (((widget.offer['group'] as Map?)?['stops'] as List?) ?? const []).cast<Map>();
  late final Map<String, int> base = {for (final s in stops) '${s['id']}': (s['price_xof'] as num).toInt()};
  late final Map<String, int> prices = Map.of(base);

  int get total => prices.values.fold(0, (a, b) => a + b);
  int get baseTotal => base.values.fold(0, (a, b) => a + b);
  bool get ok => total > baseTotal;

  @override
  Widget build(BuildContext context) => SafeArea(
    top: false,
    child: ConstrainedBox(
      constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * .88),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const SizedBox(height: 12),
          Container(
            width: 44,
            height: 5,
            decoration: BoxDecoration(color: C.border, borderRadius: BorderRadius.circular(3)),
          ),
          const SizedBox(height: 16),
          const Text(
            'Proposer vos prix colis par colis',
            style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800, color: C.text),
          ),
          const Padding(
            padding: EdgeInsets.fromLTRB(20, 6, 20, 8),
            child: Text(
              'Augmentez les colis de votre choix ; les autres restent au prix de l’expéditeur. Il voit le prix de chaque colis.',
              textAlign: TextAlign.center,
              style: TextStyle(color: C.muted, fontSize: 13.5),
            ),
          ),
          Flexible(
            child: ListView(shrinkWrap: true, padding: const EdgeInsets.symmetric(horizontal: 20), children: [for (var i = 0; i < stops.length; i++) _row(i)]),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 10, 20, 16),
            child: Column(
              children: [
                Text(
                  'Total : ${Fmt.xof(total)}',
                  key: const Key('group-counter-total'),
                  style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w900),
                ),
                Text(
                  ok
                      ? 'Vous recevrez ${Fmt.xof(netOf(total, widget.offer['commission_pct'] as num?))} après commission.'
                      : 'Augmentez au moins un colis (total de l’expéditeur : ${Fmt.xof(baseTotal)}).',
                  textAlign: TextAlign.center,
                  style: TextStyle(color: ok ? C.success : C.muted, fontWeight: FontWeight.w700, fontSize: 13.5),
                ),
                const SizedBox(height: 12),
                Btn('Envoyer ma proposition', key: const Key('group-counter-send'), icon: Icons.send, onPressed: ok ? () => Navigator.pop(context, Map.of(prices)) : null),
                Btn('Annuler', kind: K.t, onPressed: () => Navigator.pop(context)),
              ],
            ),
          ),
        ],
      ),
    ),
  );

  Widget _row(int i) {
    final s = stops[i], id = '${s['id']}';
    final v = prices[id]!, b = base[id]!;
    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.fromLTRB(12, 8, 8, 8),
      decoration: BoxDecoration(
        color: v > b ? C.primarySoft : C.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: v > b ? C.primary : C.border),
      ),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Colis ${i + 1} · ${s['commune'] ?? '—'}',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
                Text('Expéditeur : ${Fmt.xof(b)}', style: const TextStyle(color: C.muted, fontSize: 12.5)),
              ],
            ),
          ),
          PriceStepButton(add: false, key: Key('minus-$i'), onPressed: v > b ? () => setState(() => prices[id] = v - priceStep < b ? b : v - priceStep) : null),
          SizedBox(
            width: 92,
            child: FittedBox(
              fit: BoxFit.scaleDown,
              child: Text(
                Fmt.xof(v),
                key: Key('price-$i'),
                style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 16),
              ),
            ),
          ),
          PriceStepButton(add: true, key: Key('plus-$i'), onPressed: () => setState(() => prices[id] = v + priceStep)),
        ],
      ),
    );
  }
}
