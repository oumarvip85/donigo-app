import 'dart:async';

import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_tts/flutter_tts.dart';
import 'package:geolocator/geolocator.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/geo.dart';
import '../core/theme.dart';
import '../core/turns.dart';
import '../router.dart';

/// Navigation intégrée : carte aux couleurs DoniGo, position du livreur en direct et tracé routier réel
/// jusqu'au point de collecte ou de livraison, sans quitter l'application.
class NavigateScreen extends StatefulWidget {
  const NavigateScreen({super.key, required this.target, required this.label, required this.pickup, this.phone, this.contact, this.panel});
  final LatLng target;
  final String label;
  final bool pickup;
  final String? phone, contact;

  /// Panneau du bas fourni par l'écran de mission (étape, actions) ; sinon panneau contact.
  final Widget? panel;

  @override
  State<NavigateScreen> createState() => _NavigateScreenState();
}

class _NavigateScreenState extends State<NavigateScreen> {
  final map = MapController();
  GeoConfig? cfg;
  LatLng? me;
  double heading = 0, speedKmh = 0;
  RoadRoute? route;
  bool routeFailed = false, follow = true, ready = false, muted = false;
  String? gpsError;
  LatLng? _routeFrom;
  DateTime? _routeAt;
  StreamSubscription<Position>? _sub;
  FlutterTts? _tts;
  final _said = <String>{};

  @override
  void initState() {
    super.initState();
    _start();
  }

  @override
  void dispose() {
    _sub?.cancel();
    _tts?.stop().catchError((_) => null);
    super.dispose();
  }

  Future<void> _start() async {
    final api = context.session.api;
    cfg = await GeoConfig.load(api);
    if (mounted) setState(() {});
    try {
      if (!await Geolocator.isLocationServiceEnabled()) throw 'Localisation désactivée : activez le GPS.';
      var p = await Geolocator.checkPermission();
      if (p == LocationPermission.denied) p = await Geolocator.requestPermission();
      if (p == LocationPermission.denied || p == LocationPermission.deniedForever) throw 'Autorisez l’accès à votre position.';
      final first = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 20)),
      );
      _onFix(first);
      _sub = Geolocator.getPositionStream(locationSettings: const LocationSettings(accuracy: LocationAccuracy.bestForNavigation, distanceFilter: 5)).listen(_onFix, onError: (_) {});
    } catch (e) {
      if (mounted) setState(() => gpsError = e is String ? e : 'Position introuvable : vérifiez le GPS.');
    }
  }

  void _onFix(Position p) {
    if (!mounted) return;
    final pos = LatLng(p.latitude, p.longitude);
    setState(() {
      gpsError = null;
      me = pos;
      speedKmh = p.speed > 0 ? p.speed * 3.6 : 0;
      // cap GPS fiable seulement en mouvement ; à l'arrêt : direction à prendre sur le tracé (ou vers la destination)
      heading = p.speed >= 1.5 && p.heading >= 0 ? p.heading : navBearing(pos, route?.points, widget.target);
    });
    if (follow && ready) _camera(pos);
    _speak();
    // nouveau calcul : premier point, écart au tracé > 60 m, ou toutes les 45 s
    const d = Distance();
    final moved = _routeFrom == null ? double.infinity : d.as(LengthUnit.Meter, _routeFrom!, pos);
    final off = route == null ? 0.0 : d.as(LengthUnit.Meter, pos, route!.points[nearestIndex(pos, route!.points)]);
    final stale = _routeAt == null || DateTime.now().difference(_routeAt!).inSeconds > 45;
    if (off > 60 || moved > 400 || (stale && moved > 15) || route == null && !routeFailed) _fetch(pos);
  }

  Future<void> _fetch(LatLng from) async {
    _routeFrom = from;
    _routeAt = DateTime.now();
    final r = await RoadRoute.fetch(context.session.api, '/courier', from, widget.target);
    if (!mounted) return;
    setState(() {
      if (r != null) route = r;
      routeFailed = r == null && route == null;
      if (r != null && me != null) heading = navBearing(me!, r.points, widget.target);
    });
    if (follow && ready && me != null) _camera(me!);
  }

  /// Prochain virage devant le livreur (null sans tracé, sans virages fournis ou après le dernier virage).
  NextTurn? get turn => route == null || me == null ? null : nextTurn(me!, route!.points, route!.steps);

  /// Distance restante le long du tracé et durée estimée au prorata de la durée du fournisseur.
  (double, double)? get remaining {
    final r = route, p = me;
    if (r == null) return null;
    if (p == null) return (r.distanceM.toDouble(), r.durationS.toDouble());
    final m = alongRoute(p, r.points, nearestIndex(p, r.points), r.points.length - 1);
    return (m, r.distanceM > 0 ? r.durationS * m / r.distanceM : 0);
  }

  /// Guidage vocal de secours (synthèse vocale du téléphone) : une annonce ~250 m avant le virage, une au virage.
  Future<void> _speak() async {
    final t = turn;
    if (muted || t == null) return;
    final say = announcement(t, _said);
    if (say == null) return;
    try {
      final tts = _tts ??= FlutterTts();
      await tts.setLanguage('fr-FR');
      await tts.speak(say);
    } catch (_) {
      // pas de synthèse vocale sur ce téléphone : guidage visuel seul
    }
  }

  void _toggleMute() {
    setState(() => muted = !muted);
    if (muted) _tts?.stop().catchError((_) => null);
  }

  /// Vue « comme Google Maps » : carte orientée dans le sens de la marche, position du livreur dans le bas de l'écran.
  void _camera(LatLng pos, {double? zoom}) {
    final h = MediaQuery.sizeOf(context).height;
    map.rotate(-heading);
    map.move(pos, zoom ?? (map.camera.zoom < 15 ? 17.5 : map.camera.zoom), offset: Offset(0, h * navOffsetRatio));
  }

  void _recenter() {
    setState(() => follow = true);
    if (me != null) _camera(me!, zoom: 17.5);
  }

  void _overview() {
    setState(() => follow = false);
    map.rotate(0);
    final pts = [?me, widget.target, ...?route?.points];
    map.fitCamera(CameraFit.coordinates(coordinates: pts, padding: const EdgeInsets.fromLTRB(50, 190, 50, 260), maxZoom: 17));
  }

  @override
  Widget build(BuildContext context) {
    final c = cfg;
    final color = widget.pickup ? C.success : C.primary;
    final rem = remaining;
    final bottomH = widget.panel != null ? 200.0 : 170.0;
    return Scaffold(
      body: Stack(
        children: [
          if (c == null)
            ColoredBox(
              color: Color(0xFFF1F3F4),
              child: Center(child: CircularProgressIndicator(color: navGreen)),
            )
          else
            FlutterMap(
              mapController: map,
              options: MapOptions(
                initialCenter: widget.target,
                initialZoom: 15,
                minZoom: 6,
                maxZoom: 19,
                cameraConstraint: CameraConstraint.containCenter(bounds: ciBounds),
                interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
                backgroundColor: const Color(0xFFF1F3F4),
                onMapReady: () {
                  ready = true;
                  if (me != null) _camera(me!, zoom: 17.5);
                },
                onPositionChanged: (_, gesture) {
                  if (gesture && follow) setState(() => follow = false);
                },
              ),
              children: [
                MapTiles(c, plain: true),
                if (route != null)
                  PolylineLayer(
                    polylines: [
                      if (me != null && ahead.isNotEmpty)
                        Polyline(
                          points: [me!, ahead.first],
                          color: navBlue,
                          strokeWidth: 4,
                          pattern: StrokePattern.dashed(segments: const [8, 6]),
                        ),
                      // reste à parcourir : bleu « navigation » avec liseré foncé, comme Google Maps
                      Polyline(points: ahead, color: navBlueDark, strokeWidth: 13),
                      Polyline(points: ahead, color: navBlue, strokeWidth: 8),
                    ],
                  )
                else if (me != null)
                  PolylineLayer(
                    polylines: [
                      Polyline(
                        points: [me!, widget.target],
                        color: navBlue,
                        strokeWidth: 3.5,
                        pattern: StrokePattern.dashed(segments: const [10, 7]),
                      ),
                    ],
                  ),
                MarkerLayer(
                  markers: [
                    Marker(
                      point: widget.target,
                      width: 44,
                      height: 52,
                      alignment: Alignment.topCenter,
                      child: Icon(
                        Icons.location_on,
                        size: 48,
                        color: color,
                        shadows: const [Shadow(color: Colors.black38, blurRadius: 6)],
                      ),
                    ),
                    if (me != null)
                      Marker(
                        point: me!,
                        width: 52,
                        height: 52,
                        // chevron de navigation : pointe dans le sens de la marche (la carte tourne avec le cap)
                        child: Transform.rotate(
                          key: const Key('nav-chevron'),
                          angle: heading * 3.1415926 / 180,
                          child: Stack(
                            alignment: Alignment.center,
                            children: [
                              Icon(Icons.navigation, color: Colors.white, size: 50),
                              Icon(
                                Icons.navigation,
                                color: navBlue,
                                size: 38,
                                shadows: [Shadow(color: Colors.black38, blurRadius: 6)],
                              ),
                            ],
                          ),
                        ),
                      ),
                  ],
                ),
                Align(
                  alignment: Alignment.bottomRight,
                  child: Padding(
                    padding: EdgeInsets.only(bottom: bottomH + 8),
                    child: mapAttribution(c),
                  ),
                ),
              ],
            ),
          // bandeau du haut : prochain virage (pictogramme, distance, voie) puis le suivant, sinon destination
          Positioned(left: 0, right: 0, top: 0, child: SafeArea(child: _banner())),
          // commandes de carte à droite
          Positioned(
            right: 12,
            bottom: bottomH + 70,
            child: Column(
              children: [
                _fab(muted ? Icons.volume_off : Icons.volume_up, muted ? 'Activer le guidage vocal' : 'Couper le guidage vocal', _toggleMute),
                const SizedBox(height: 10),
                _fab(Icons.alt_route, 'Vue d’ensemble', _overview),
              ],
            ),
          ),
          // vitesse (GPS) ou bouton Recentrer quand la carte ne suit plus le livreur
          Positioned(
            left: 12,
            bottom: bottomH + 70,
            child: follow
                ? Container(
                    key: const Key('nav-speed'),
                    width: 54,
                    height: 54,
                    decoration: const BoxDecoration(
                      color: Colors.white,
                      shape: BoxShape.circle,
                      boxShadow: [BoxShadow(color: Colors.black26, blurRadius: 6)],
                    ),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Text('${speedKmh.round()}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 18, height: 1)),
                        const Text('km/h', style: TextStyle(fontSize: 10, color: C.muted)),
                      ],
                    ),
                  )
                : FilledButton.icon(
                    key: const Key('nav-recenter'),
                    style: FilledButton.styleFrom(backgroundColor: Colors.white, foregroundColor: navBlue, elevation: 3, shape: const StadiumBorder()),
                    onPressed: _recenter,
                    icon: const Icon(Icons.navigation, size: 18),
                    label: const Text('Recentrer', style: TextStyle(fontWeight: FontWeight.w700)),
                  ),
          ),
          // bas : temps restant, distance et heure d'arrivée, puis étape de mission (ou contact)
          Positioned(
            left: 0,
            right: 0,
            bottom: 0,
            child: widget.panel == null
                ? SafeArea(
                    top: false,
                    child: Column(mainAxisSize: MainAxisSize.min, children: [_etaBar(rem), _contact(color)]),
                  )
                // panneau de mission pleine largeur collé aux bords (il gère lui-même la barre système)
                : DecoratedBox(
                    decoration: const BoxDecoration(
                      color: Colors.white,
                      borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
                    ),
                    child: Column(mainAxisSize: MainAxisSize.min, children: [_etaBar(rem, flush: true), widget.panel!]),
                  ),
          ),
        ],
      ),
    );
  }

  Widget _banner() {
    final t = turn;
    final String big, small;
    final IconData icon;
    if (t != null) {
      icon = maneuverIcon(t.step.maneuver);
      big = turnDistance(t.distanceM);
      small = t.step.text.isEmpty ? widget.label : streetOf(t.step.text);
    } else {
      icon = route != null && (remaining?.$1 ?? 999) < 60 ? Icons.flag : Icons.straight;
      big = widget.pickup ? 'Vers la collecte' : 'Vers la livraison';
      small = widget.label;
    }
    final status = gpsError ?? (routeFailed ? 'Tracé routier indisponible : direction à vol d’oiseau.' : (route == null ? 'Calcul de l’itinéraire…' : null));
    return Padding(
      padding: const EdgeInsets.fromLTRB(10, 8, 10, 0),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            key: const Key('nav-banner'),
            padding: const EdgeInsets.fromLTRB(14, 12, 16, 12),
            decoration: BoxDecoration(
              color: navGreen,
              borderRadius: BorderRadius.circular(14),
              boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 10, offset: Offset(0, 3))],
            ),
            child: Row(
              children: [
                Icon(icon, key: const Key('nav-maneuver'), color: Colors.white, size: 44),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        big,
                        key: const Key('nav-turn-distance'),
                        style: const TextStyle(color: Colors.white, fontSize: 22, fontWeight: FontWeight.w800),
                      ),
                      Text(
                        small,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(color: Colors.white, fontSize: 19, fontWeight: FontWeight.w600, height: 1.15),
                      ),
                      if (status != null) Text(status, style: const TextStyle(color: Colors.white70, fontSize: 13)),
                    ],
                  ),
                ),
              ],
            ),
          ),
          if (t?.then != null)
            Container(
              key: const Key('nav-then'),
              margin: const EdgeInsets.only(top: 4, left: 4),
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
              decoration: BoxDecoration(color: navGreenDark, borderRadius: BorderRadius.circular(10)),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  const Text(
                    'Puis ',
                    style: TextStyle(color: Colors.white, fontWeight: FontWeight.w700, fontSize: 15),
                  ),
                  Icon(maneuverIcon(t!.then!.maneuver), color: Colors.white, size: 22),
                ],
              ),
            ),
        ],
      ),
    );
  }

  Widget _etaBar((double, double)? rem, {bool flush = false}) {
    final arrival = rem == null ? null : DateTime.now().add(Duration(seconds: rem.$2.round()));
    return Container(
      key: const Key('nav-eta-bar'),
      margin: flush ? EdgeInsets.zero : const EdgeInsets.fromLTRB(12, 0, 12, 0),
      padding: const EdgeInsets.fromLTRB(4, 4, 4, 0),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: flush ? const BorderRadius.vertical(top: Radius.circular(20)) : BorderRadius.circular(18),
        boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 8)],
      ),
      child: Row(
        children: [
          IconButton(tooltip: 'Retour à la mission (la mission continue)', icon: const Icon(Icons.close), onPressed: () => Navigator.of(context).maybePop()),
          Expanded(
            child: rem == null
                ? const Text('—', textAlign: TextAlign.center)
                : Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        fmtMinutes(rem.$2),
                        key: const Key('nav-eta-time'),
                        style: TextStyle(color: navGreenText, fontSize: 24, fontWeight: FontWeight.w800, height: 1.1),
                      ),
                      Text('${fmtMeters(rem.$1)} · ${arrival!.hour.toString().padLeft(2, '0')}:${arrival.minute.toString().padLeft(2, '0')}', style: const TextStyle(color: C.muted, fontSize: 14)),
                    ],
                  ),
          ),
          IconButton(
            tooltip: 'Vue d’ensemble',
            icon: Icon(Icons.alt_route, color: navBlue),
            onPressed: _overview,
          ),
        ],
      ),
    );
  }

  Widget _contact(Color color) => Container(
    margin: const EdgeInsets.all(12),
    padding: const EdgeInsets.all(14),
    decoration: BoxDecoration(
      color: C.surface,
      borderRadius: BorderRadius.circular(18),
      boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 10)],
    ),
    child: Row(
      children: [
        CircleAvatar(
          backgroundColor: widget.pickup ? C.successSoft : C.primarySoft,
          child: Icon(widget.pickup ? Icons.storefront_outlined : Icons.flag_outlined, color: color),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(widget.pickup ? 'Expéditeur' : 'Destinataire', style: const TextStyle(color: C.muted, fontSize: 12)),
              Text(
                widget.contact ?? '—',
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontWeight: FontWeight.w800),
              ),
            ],
          ),
        ),
        if (widget.phone != null)
          FilledButton.icon(
            style: FilledButton.styleFrom(backgroundColor: C.primary, foregroundColor: Colors.white, shape: const StadiumBorder()),
            onPressed: () => launchUrl(Uri.parse('tel:${widget.phone}')),
            icon: const Icon(Icons.call, size: 18),
            label: const Text('Appeler'),
          ),
      ],
    ),
  );

  /// Tracé restant devant le livreur (la partie déjà parcourue disparaît).
  List<LatLng> get ahead => route == null ? const [] : (me == null ? route!.points : remainingRoute(me!, route!.points));

  Widget _fab(IconData i, String tip, VoidCallback f) => Material(
    color: Colors.white,
    shape: const CircleBorder(),
    elevation: 3,
    child: IconButton(
      tooltip: tip,
      icon: Icon(i, color: Colors.black87),
      onPressed: f,
    ),
  );
}

/// Couleurs du guidage (lisibilité « GPS » : bandeau vert, tracé bleu), indépendantes de la teinte de marque.
// couleurs de guidage DoniGo, identiques au suivi côté client : bandeau prune, tracé prune sur liseré blanc
Color get navGreen => C.primary;
Color get navGreenText => C.primary;
Color get navBlue => C.primary;
// bandeau foncé : couleur principale assombrie (#35102E pour la prune d'origine)
Color get navGreenDark => C.primary == C.defaultPrimary ? const Color(0xFF35102E) : Color.lerp(C.primary, Colors.black, .28)!;
const navBlueDark = Colors.white;

String fmtMinutes(double s) {
  final m = (s / 60).ceil().clamp(1, 100000);
  return m < 60 ? '$m min' : '${m ~/ 60} h ${(m % 60).toString().padLeft(2, '0')}';
}

String fmtMeters(double m) => m < 1000 ? '${(m / 10).round() * 10} m' : '${(m / 1000).toStringAsFixed(1).replaceAll('.', ',')} km';

/// Part de la hauteur d'écran entre le centre de la carte et la position du livreur (vers le bas).
const navOffsetRatio = 0.28;

/// Direction à suivre (degrés, 0 = nord) : point du tracé situé ~40 m devant la position la plus proche, sinon la destination.
double navBearing(LatLng me, List<LatLng>? route, LatLng target) {
  const d = Distance();
  LatLng ahead = target;
  if (route != null && route.length > 1) {
    var best = 0;
    var bestD = double.infinity;
    for (var i = 0; i < route.length; i++) {
      final x = d.as(LengthUnit.Meter, me, route[i]);
      if (x < bestD) (bestD, best) = (x, i);
    }
    ahead = route.last;
    for (var i = best; i < route.length; i++) {
      if (d.as(LengthUnit.Meter, me, route[i]) >= 40) {
        ahead = route[i];
        break;
      }
    }
  }
  if (d.as(LengthUnit.Meter, me, ahead) < 1) return 0;
  return (d.bearing(me, ahead) + 360) % 360;
}

/// Tracé restant : à partir du point du tracé le plus proche du livreur.
List<LatLng> remainingRoute(LatLng me, List<LatLng> route) {
  if (route.length < 2) return route;
  const d = Distance();
  var best = 0;
  var bestD = double.infinity;
  for (var i = 0; i < route.length; i++) {
    final x = d.as(LengthUnit.Meter, me, route[i]);
    if (x < bestD) (bestD, best) = (x, i);
  }
  return best >= route.length - 1 ? [route.last, route.last] : route.sublist(best);
}
