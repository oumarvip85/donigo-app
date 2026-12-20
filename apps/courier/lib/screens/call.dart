import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_config.dart';
import '../core/api.dart';
import '../core/call.dart';
import '../core/price.dart';
import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'home.dart';

/// Écran « appel entrant » : nouvelle demande d'expédition, sonnerie en cours, réponse en un geste.
class IncomingOfferScreen extends StatefulWidget {
  const IncomingOfferScreen({super.key});
  @override
  State<IncomingOfferScreen> createState() => _IncomingOfferScreenState();
}

class _IncomingOfferScreenState extends State<IncomingOfferScreen> with SingleTickerProviderStateMixin {
  late final pulse = AnimationController(vsync: this, duration: const Duration(milliseconds: 1400))..repeat();
  Map? offer;
  Duration skew = Duration.zero;
  bool loading = true, busy = false;
  String? error;
  Timer? tick;

  @override
  void initState() {
    super.initState();
    OfferCall.showing = true;
    OfferCall.idle = false;
    OfferCall.reload = _load;
    _load();
    tick = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted || offer == null) return;
      // D49 : la demande est diffusée à tous ; dès qu'un autre livreur l'accepte, elle disparaît ici (vérification toutes les 3 s)
      if (t.tick % 3 == 0 && !busy) _recheck();
      if (left <= 0) {
        OfferCall.stop();
        OfferCall.idle = true;
        setState(() => offer = null);
      } else {
        setState(() {});
      }
    });
  }

  @override
  void dispose() {
    tick?.cancel();
    pulse.dispose();
    OfferCall.showing = false;
    OfferCall.idle = false;
    if (OfferCall.reload == _load) OfferCall.reload = null;
    OfferCall.stop();
    super.dispose();
  }

  int get left {
    final exp = DateTime.tryParse('${offer?['expires_at']}');
    if (exp == null) return 0;
    return exp.difference(DateTime.now().toUtc().add(skew)).inSeconds.clamp(0, 99999);
  }

  Future<void> _load() async {
    error = null;
    try {
      final r = await context.session.api.get('/courier/offers') as Map;
      final st = DateTime.tryParse('${r['server_time']}');
      if (st != null) skew = st.difference(DateTime.now().toUtc());
      final list = ((r['data'] as List?) ?? const []).cast<Map>().where((o) => o['status'] != 'countered').toList();
      for (final o in list) {
        OfferCall.seen.add('${o['id']}');
      }
      // l'offre touchée dans sa notification, sinon la plus récente encore valide
      list.sort((a, b) => '${b['expires_at']}'.compareTo('${a['expires_at']}'));
      final want = OfferCall.focus;
      OfferCall.focus = null;
      // offre touchée mais expirée ou prise entre-temps : on le dit, sans substituer une autre demande
      offer = want != null ? list.where((o) => '${o['id']}' == want).firstOrNull : list.firstOrNull;
      if (want != null) OfferCall.clearOffer(want);
      if (offer == null || left <= 0) {
        offer = null;
        OfferCall.stop();
      }
    } on ApiError catch (e) {
      error = e.message;
      OfferCall.stop();
    }
    OfferCall.idle = offer == null; // écran sans offre active : la prochaine demande sonne et s'affiche ici
    if (mounted) setState(() => loading = false);
  }

  Future<void> _recheck() async {
    final id = offer?['id'];
    try {
      final r = await context.session.api.get('/courier/offers') as Map;
      final still = ((r['data'] as List?) ?? const []).cast<Map>().any((o) => o['id'] == id && o['status'] != 'countered');
      if (!still && mounted && offer?['id'] == id && !busy) {
        OfferCall.stop();
        OfferCall.idle = true;
        setState(() => offer = null);
      }
    } catch (_) {}
  }

  void _close() {
    OfferCall.stop();
    back(context, '/accueil');
  }

  /// Contre-offre depuis l'écran d'appel : feuille prix (pré-rempli, − / +), envoi direct, retour à l'accueil.
  Future<void> _counter() async {
    final o = offer;
    if (o == null) return;
    await OfferCall.stop();
    if (!mounted) return;
    if (o['group'] != null) {
      // envoi groupé : prix colis par colis
      final prices = await askGroupCounter(context, o);
      if (prices == null || !mounted) return;
      return _answer('counter', null, prices);
    }
    final price = await askCounterPrice(context, o);
    if (price == null || !mounted) return;
    await _answer('counter', price);
  }

  Future<void> _answer(String action, [int? price, Map<String, int>? prices]) async {
    final o = offer;
    if (o == null) return;
    final api = context.session.api;
    setState(() => busy = true);
    await OfferCall.stop();
    OfferCall.clearOffer('${o['id']}');
    try {
      final r = await api.post('/courier/offers/${o['id']}', {'action': action, 'price_xof': ?price, 'prices': ?prices}) as Map;
      if (!mounted) return;
      if (action == 'accept') {
        toast(context, 'Course acceptée : rendez-vous au point de collecte.');
        final m = r['mission'];
        m != null ? context.go('/missions/$m') : context.go('/accueil');
      } else {
        toast(context, action == 'counter' ? 'Contre-offre envoyée à l’expéditeur.' : 'Demande refusée.');
        _close();
      }
    } on ApiError catch (e) {
      if (!mounted) return;
      toast(context, e.message, error: true);
      setState(() => busy = false);
      _load();
    }
  }

  @override
  Widget build(BuildContext context) {
    final o = offer;
    final p = (o?['parcel'] as Map?) ?? const {};
    return PopScope(
      onPopInvokedWithResult: (_, _) => OfferCall.stop(),
      child: Scaffold(
        body: Container(
          width: double.infinity,
          decoration: BoxDecoration(
            gradient: LinearGradient(colors: [C.plum, C.heroEnd, C.primary], begin: Alignment.bottomCenter, end: Alignment.topCenter),
          ),
          child: SafeArea(
            child: DefaultTextStyle.merge(
              style: onPink,
              child: loading
                  ? const Center(child: CircularProgressIndicator(color: Colors.white))
                  : o == null
                  ? _gone()
                  // carte de détails toujours entière : l'animation se réduit d'abord ; sur un très petit écran, tout l'écran défile
                  : LayoutBuilder(
                      builder: (context, box) {
                        final small = box.maxHeight < 720; // très petit écran : défilement plutôt qu'une carte coupée
                        final col = Column(
                          children: [
                            Align(
                              alignment: Alignment.topRight,
                              child: IconButton(
                                tooltip: 'Fermer',
                                onPressed: _close,
                                icon: const Icon(Icons.close, color: Colors.white),
                              ),
                            ),
                            Text(
                              o['group'] != null
                                  ? 'Envoi groupé : ${(o['group'] as Map)['count']} livraisons'
                                  : isStation(o)
                                  ? '$stationTitle${o['mode'] == 'scheduled' ? ' (réservation)' : ''}'
                                  : (o['mode'] == 'scheduled' ? 'Réservation proposée' : 'Nouvelle demande'),
                              style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w600),
                            ),
                            if (isStation(o))
                              Text(
                                stationDest(o),
                                key: const Key('call-station'),
                                style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w700),
                              ),
                            const SizedBox(height: 4),
                            Text(Fmt.xof(o['price_xof']), style: const TextStyle(fontSize: 38, fontWeight: FontWeight.w800)),
                            Text('Vous recevez ${Fmt.xof(o['net_xof'])}', style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600)),
                            // animation masquée sur petit écran : la carte de détails reste entière
                            if (small)
                              const SizedBox(height: 16)
                            else
                              Flexible(
                                child: FittedBox(
                                  fit: BoxFit.scaleDown,
                                  child: Padding(padding: const EdgeInsets.symmetric(vertical: 22), child: _ripple()),
                                ),
                              ),
                            Padding(
                              padding: const EdgeInsets.symmetric(horizontal: 20),
                              child: Container(
                                padding: const EdgeInsets.all(16),
                                decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(18)),
                                child: DefaultTextStyle.merge(
                                  style: const TextStyle(color: C.text, fontWeight: FontWeight.w400),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      RouteStops(dense: true, fromCaption: pickupCaption(o), from: '${o['pickup_commune'] ?? '—'}', toCaption: dropoffCaption(o), to: '${o['dropoff_commune'] ?? '—'}'),
                                      const SizedBox(height: 10),
                                      Text(
                                        [
                                          if (o['mode'] == 'scheduled') 'Le ${Fmt.dt(o['scheduled_at'])}',
                                          sizeLabels[p['size']],
                                          if (p['fragile'] == true) 'Fragile',
                                          if (o['group'] == null) payLabels[o['payment_mode']],
                                          stationNote(o),
                                          groupNote(o),
                                          articleNote(o),
                                        ].whereType<String>().join(' · '),
                                        style: const TextStyle(color: C.muted, fontSize: 13),
                                      ),
                                    ],
                                  ),
                                ),
                              ),
                            ),
                            const SizedBox(height: 12),
                            if (AppConfig.on('counter_offer', context)) _counterButton(),
                            const Spacer(),
                            Text('Répondez dans ${left ~/ 60}:${(left % 60).toString().padLeft(2, '0')}', style: const TextStyle(fontSize: 15)),
                            const SizedBox(height: 18),
                            Row(
                              mainAxisAlignment: MainAxisAlignment.spaceEvenly,
                              children: [
                                _round(
                                  Icons.call_end,
                                  AppConfig.label('offer_decline', 'Refuser', context),
                                  AppConfig.color('offer_decline') ?? C.error,
                                  busy ? null : () => _answer('decline'),
                                  fg: AppConfig.onColor('offer_decline'),
                                ),
                                _round(
                                  Icons.check,
                                  AppConfig.label('offer_accept', 'Accepter', context),
                                  AppConfig.color('offer_accept') ?? C.success,
                                  busy ? null : () => _answer('accept'),
                                  fg: AppConfig.onColor('offer_accept'),
                                ),
                              ],
                            ),
                            const SizedBox(height: 28),
                          ],
                        );
                        return small
                            ? SingleChildScrollView(
                                child: ConstrainedBox(
                                  constraints: BoxConstraints(minHeight: box.maxHeight),
                                  child: IntrinsicHeight(child: col),
                                ),
                              )
                            : col;
                      },
                    ),
            ),
          ),
        ),
      ),
    );
  }

  /// « Proposer un autre prix » : pastille à fond blanc, texte noir gras, sous la carte du trajet.
  Widget _counterButton() => Padding(
    padding: const EdgeInsets.symmetric(horizontal: 20),
    child: Container(
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(30),
        boxShadow: [BoxShadow(color: Colors.black.withValues(alpha: .18), blurRadius: 12, offset: const Offset(0, 5))],
      ),
      child: Material(
        type: MaterialType.transparency,
        child: InkWell(
          borderRadius: BorderRadius.circular(30),
          onTap: busy ? null : _counter,
          child: SizedBox(
            height: 56,
            width: double.infinity,
            child: FittedBox(
              fit: BoxFit.scaleDown,
              child: Row(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  Icon(Icons.sell_outlined, color: AppConfig.color('offer_counter') ?? Colors.black),
                  const SizedBox(width: 10),
                  Text(
                    AppConfig.label('offer_counter', 'Proposer un autre prix', context),
                    style: TextStyle(color: AppConfig.color('offer_counter') ?? Colors.black, fontWeight: FontWeight.w900, fontSize: 17),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    ),
  );

  Widget _gone() => Center(
    child: Padding(
      padding: const EdgeInsets.all(24),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.timer_off_outlined, color: Colors.white, size: 56),
          const SizedBox(height: 12),
          Text(error ?? 'Demande expirée ou déjà prise par un autre livreur.', textAlign: TextAlign.center, style: const TextStyle(fontSize: 18)),
          const SizedBox(height: 20),
          TextButton(
            style: TextButton.styleFrom(backgroundColor: Colors.white, foregroundColor: C.primary, minimumSize: const Size(200, 48)),
            onPressed: _close,
            child: const Text('Retour à l’accueil', style: TextStyle(fontWeight: FontWeight.w800)),
          ),
        ],
      ),
    ),
  );

  Widget _ripple() => SizedBox(
    width: 150,
    height: 150,
    child: AnimatedBuilder(
      animation: pulse,
      builder: (_, _) => Stack(
        alignment: Alignment.center,
        children: [
          for (final k in [0.0, 0.5])
            Builder(
              builder: (_) {
                final v = (pulse.value + k) % 1;
                return Container(
                  width: 80 + 70 * v,
                  height: 80 + 70 * v,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: Colors.white.withValues(alpha: .25 * (1 - v)),
                  ),
                );
              },
            ),
          Container(
            width: 84,
            height: 84,
            decoration: const BoxDecoration(color: Colors.white, shape: BoxShape.circle),
            child: Icon(Icons.delivery_dining, color: C.primary, size: 46),
          ),
        ],
      ),
    ),
  );

  Widget _round(IconData icon, String label, Color color, VoidCallback? onTap, {Color? fg}) => Column(
    children: [
      Semantics(
        button: true,
        label: label,
        child: Material(
          color: color,
          shape: const CircleBorder(),
          elevation: 6,
          child: InkWell(
            customBorder: const CircleBorder(),
            onTap: onTap,
            child: SizedBox(width: 74, height: 74, child: Icon(icon, color: fg ?? Colors.white, size: 34)),
          ),
        ),
      ),
      const SizedBox(height: 8),
      ExcludeSemantics(child: Text(label, style: const TextStyle(fontSize: 15))),
    ],
  );
}
