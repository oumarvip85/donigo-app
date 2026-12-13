import 'dart:async';

import 'package:flutter_map/flutter_map.dart';
import 'package:geolocator/geolocator.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/geo.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// Navigation intégrée : carte aux couleurs DoniGo, position du livreur en direct et tracé routier réel
/// jusqu'au point de collecte ou de livraison, sans quitter l'application.
class NavigateScreen extends StatefulWidget {
  const NavigateScreen({super.key, required this.target, required this.label, required this.pickup, this.phone, this.contact});
  final LatLng target;
  final String label;
  final bool pickup;
  final String? phone, contact;

  @override
  State<NavigateScreen> createState() => _NavigateScreenState();
}

class _NavigateScreenState extends State<NavigateScreen> {
  final map = MapController();
  GeoConfig? cfg;
  LatLng? me;
  double heading = 0;
  RoadRoute? route;
  bool routeFailed = false, follow = true, ready = false;
  String? gpsError;
  LatLng? _routeFrom;
  DateTime? _routeAt;
  StreamSubscription<Position>? _sub;

  @override
  void initState() {
    super.initState();
    _start();
  }

  @override
  void dispose() {
    _sub?.cancel();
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
      _sub = Geolocator.getPositionStream(locationSettings: const LocationSettings(accuracy: LocationAccuracy.bestForNavigation, distanceFilter: 8)).listen(_onFix, onError: (_) {});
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
      // cap GPS fiable seulement en mouvement ; à l'arrêt : direction à prendre sur le tracé (ou vers la destination)
      heading = p.speed >= 1.5 && p.heading >= 0 ? p.heading : navBearing(pos, route?.points, widget.target);
    });
    if (follow && ready) _camera(pos);
    // nouveau calcul : premier point, déplacement > 60 m, ou toutes les 45 s
    const d = Distance();
    final moved = _routeFrom == null ? double.infinity : d.as(LengthUnit.Meter, _routeFrom!, pos);
    final stale = _routeAt == null || DateTime.now().difference(_routeAt!).inSeconds > 45;
    if (moved > 60 || (stale && moved > 15) || route == null && !routeFailed) _fetch(pos);
  }

  Future<void> _fetch(LatLng from) async {
    _routeFrom = from;
    _routeAt = DateTime.now();
    final r = await RoadRoute.fetch(context.session.api, '/courier', from, widget.target);
    if (!mounted) return;
    setState(() {
      if (r != null) route = r;
      routeFailed = r == null && route == null;
      if (r != null && me != null && _routeAt != null) heading = navBearing(me!, r.points, widget.target);
    });
    if (follow && ready && me != null) _camera(me!);
  }

  /// Vue « comme Google Maps » : carte orientée dans le sens de la marche, position du livreur dans le bas de l'écran.
  void _camera(LatLng pos, {double? zoom}) {
    final h = MediaQuery.sizeOf(context).height;
    map.rotate(-heading);
    map.move(pos, zoom ?? (map.camera.zoom < 15 ? 17 : map.camera.zoom), offset: Offset(0, h * navOffsetRatio));
  }

  void _recenter() {
    setState(() => follow = true);
    if (me != null) _camera(me!, zoom: 17);
  }

  void _overview() {
    setState(() => follow = false);
    map.rotate(0);
    final pts = [?me, widget.target, ...?route?.points];
    map.fitCamera(CameraFit.coordinates(coordinates: pts, padding: const EdgeInsets.fromLTRB(50, 190, 50, 170), maxZoom: 17));
  }

  @override
  Widget build(BuildContext context) {
    final c = cfg;
    final color = widget.pickup ? C.success : C.primary;
    return Scaffold(
      body: Stack(
        children: [
          if (c == null)
            const ColoredBox(
              color: C.primarySoft,
              child: Center(child: CircularProgressIndicator(color: C.primary)),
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
                backgroundColor: C.primarySoft,
                onMapReady: () {
                  ready = true;
                  if (me != null) _camera(me!, zoom: 17);
                },
                onPositionChanged: (_, gesture) {
                  if (gesture && follow) setState(() => follow = false);
                },
              ),
              children: [
                MapTiles(c),
                if (route != null)
                  PolylineLayer(
                    polylines: [
                      // reste à parcourir seulement : contour blanc + ligne prune, lisible sur la carte
                      if (me != null && ahead.isNotEmpty)
                        Polyline(
                          points: [me!, ahead.first],
                          color: C.primary,
                          strokeWidth: 4,
                          pattern: StrokePattern.dashed(segments: const [8, 6]),
                        ),
                      Polyline(points: ahead, color: Colors.white, strokeWidth: 11),
                      Polyline(points: ahead, color: C.primary, strokeWidth: 7),
                    ],
                  )
                else if (me != null)
                  PolylineLayer(
                    polylines: [
                      Polyline(
                        points: [me!, widget.target],
                        color: C.primary,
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
                        width: 46,
                        height: 46,
                        child: Container(
                          decoration: BoxDecoration(
                            color: C.plum,
                            shape: BoxShape.circle,
                            border: Border.all(color: Colors.white, width: 3),
                            boxShadow: const [BoxShadow(color: Colors.black38, blurRadius: 6)],
                          ),
                          child: Transform.rotate(
                            angle: heading * 3.1415926 / 180,
                            child: const Icon(Icons.navigation, color: Colors.white, size: 22),
                          ),
                        ),
                      ),
                  ],
                ),
                Align(
                  alignment: Alignment.bottomLeft,
                  child: Padding(padding: const EdgeInsets.only(bottom: 150), child: mapAttribution(c)),
                ),
              ],
            ),
          // bandeau du haut : destination, distance et durée restantes
          Positioned(
            left: 0,
            right: 0,
            top: 0,
            child: SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(12, 8, 12, 0),
                child: Container(
                  padding: const EdgeInsets.fromLTRB(6, 8, 16, 12),
                  decoration: BoxDecoration(
                    gradient: const LinearGradient(colors: [C.plum, C.heroEnd]),
                    borderRadius: BorderRadius.circular(18),
                    boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 10, offset: Offset(0, 3))],
                  ),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      IconButton(
                        tooltip: 'Retour',
                        icon: const Icon(Icons.arrow_back, color: Colors.white),
                        onPressed: () => Navigator.of(context).maybePop(),
                      ),
                      Expanded(
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const SizedBox(height: 4),
                            Text(
                              widget.pickup ? 'Vers la collecte' : 'Vers la livraison',
                              style: const TextStyle(color: Colors.white70, fontSize: 12, fontWeight: FontWeight.w600),
                            ),
                            Text(
                              widget.label,
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(color: Colors.white, fontSize: 16, fontWeight: FontWeight.w800),
                            ),
                            const SizedBox(height: 6),
                            if (route != null)
                              Text(
                                '${route!.duration} · ${route!.distance}',
                                style: const TextStyle(color: Colors.white, fontSize: 22, fontWeight: FontWeight.w900),
                              )
                            else if (gpsError != null)
                              Text(gpsError!, style: const TextStyle(color: Colors.white))
                            else if (routeFailed)
                              const Text('Tracé routier indisponible : direction affichée à vol d’oiseau.', style: TextStyle(color: Colors.white))
                            else
                              const Text('Calcul de l’itinéraire…', style: TextStyle(color: Colors.white70)),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
          // commandes de carte
          Positioned(
            right: 12,
            bottom: 150,
            child: Column(
              children: [
                _fab(Icons.map_outlined, 'Ouvrir dans Google Maps', () => openNavigation(context, navigationLinks(widget.target.latitude, widget.target.longitude))),
                const SizedBox(height: 10),
                _fab(Icons.zoom_out_map, 'Vue d’ensemble', _overview),
                const SizedBox(height: 10),
                _fab(follow ? Icons.navigation : Icons.my_location, 'Suivre ma position', _recenter, active: follow),
              ],
            ),
          ),
          // panneau du bas : contact
          Positioned(
            left: 0,
            right: 0,
            bottom: 0,
            child: SafeArea(
              top: false,
              child: Container(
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
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// Tracé restant devant le livreur (la partie déjà parcourue disparaît).
  List<LatLng> get ahead => route == null ? const [] : (me == null ? route!.points : remainingRoute(me!, route!.points));

  Widget _fab(IconData i, String tip, VoidCallback f, {bool active = false}) => Material(
    color: active ? C.primary : Colors.white,
    shape: const CircleBorder(),
    elevation: 3,
    child: IconButton(
      tooltip: tip,
      icon: Icon(i, color: active ? Colors.white : C.plum),
      onPressed: f,
    ),
  );
}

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

/// Liens de navigation vers (lat, lng) : Google Maps en guidage pas à pas, sinon itinéraire Google Maps (application ou navigateur).
List<Uri> navigationLinks(double lat, double lng) => [
  Uri.parse('google.navigation:q=$lat,$lng&mode=d'),
  Uri.https('www.google.com', '/maps/dir/', {'api': '1', 'destination': '$lat,$lng', 'travelmode': 'driving', 'dir_action': 'navigate'}),
];

/// Ouvre le premier lien de navigation accepté par le téléphone.
Future<void> openNavigation(BuildContext context, List<Uri> links) async {
  for (final u in links) {
    try {
      if (await launchUrl(u, mode: LaunchMode.externalApplication)) return;
    } catch (_) {}
  }
  if (context.mounted) toast(context, 'Impossible d’ouvrir Google Maps. Installez ou activez l’application Maps.', error: true);
}
