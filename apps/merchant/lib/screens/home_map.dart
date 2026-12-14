import 'dart:async';

import 'package:flutter_map/flutter_map.dart';
import 'package:geolocator/geolocator.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart' as gm;
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/geo.dart';
import '../core/map_style.dart';
import '../core/theme.dart';
import 'tracking.dart' show nativeMaps;

/// Carte de l'accueil : zone où se trouve l'utilisateur, point bleu suivi en temps réel (affichage seul, rien n'est envoyé).
class HomeMap extends StatefulWidget {
  const HomeMap({super.key, required this.api, this.greeting});
  final Api api;
  final String? greeting;

  /// Sources de position (remplaçables en test, où le GPS n'existe pas).
  static Future<(double, double, int)> Function() locator = currentPosition;
  static Stream<Position> Function() positions = () => Geolocator.getPositionStream(locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, distanceFilter: 5));
  @override
  State<HomeMap> createState() => _HomeMapState();
}

class _HomeMapState extends State<HomeMap> {
  LatLng? me;
  String? issue;
  bool follow = true, locating = true;
  StreamSubscription<Position>? sub;
  gm.GoogleMapController? gmap;
  final fmap = MapController();
  bool fmapReady = false;
  GeoConfig? cfg;

  @override
  void initState() {
    super.initState();
    if (!nativeMaps) GeoConfig.load(widget.api).then((c) => mounted ? setState(() => cfg = c) : null);
    _locate();
  }

  @override
  void dispose() {
    sub?.cancel();
    super.dispose();
  }

  /// Autorisation, premier point puis flux continu (5 m) ; la carte suit l'utilisateur tant qu'il ne la déplace pas.
  Future<void> _locate() async {
    setState(() => (locating = true, issue = null));
    try {
      final (lat, lng, _) = await HomeMap.locator();
      if (!mounted) return;
      _move(LatLng(lat, lng), first: true);
      await sub?.cancel();
      sub = HomeMap.positions().listen((p) => _move(LatLng(p.latitude, p.longitude)), onError: (_) {});
    } catch (e) {
      if (mounted) setState(() => issue = e is String ? e : 'Position indisponible pour le moment.');
    } finally {
      if (mounted) setState(() => locating = false);
    }
  }

  void _move(LatLng p, {bool first = false}) {
    if (!mounted) return;
    setState(() => me = p);
    if (first) follow = true;
    if (follow) _camera(p, zoom: first ? 16 : null);
  }

  void _camera(LatLng p, {double? zoom}) {
    final g = gmap;
    if (g != null) {
      g.animateCamera(zoom == null ? gm.CameraUpdate.newLatLng(gm.LatLng(p.latitude, p.longitude)) : gm.CameraUpdate.newLatLngZoom(gm.LatLng(p.latitude, p.longitude), zoom)).catchError((_) {});
    } else if (fmapReady) {
      fmap.move(p, zoom ?? fmap.camera.zoom);
    }
  }

  void _recenter() {
    final p = me;
    if (p == null) {
      _locate();
      return;
    }
    setState(() => follow = true);
    _camera(p, zoom: 16);
  }

  Widget _map() {
    final start = me ?? abidjan;
    if (nativeMaps) {
      return gm.GoogleMap(
        key: const Key('home-map'),
        initialCameraPosition: gm.CameraPosition(target: gm.LatLng(start.latitude, start.longitude), zoom: me == null ? 12 : 16),
        style: donigoMapStyle,
        myLocationEnabled: me != null,
        myLocationButtonEnabled: false,
        zoomControlsEnabled: false,
        mapToolbarEnabled: false,
        compassEnabled: false,
        buildingsEnabled: true,
        onMapCreated: (c) {
          gmap = c;
          if (me != null) _camera(me!, zoom: 16);
        },
      );
    }
    final c = cfg;
    if (c == null || !c.available) return Container(key: const Key('home-map'), color: C.bg);
    return FlutterMap(
      key: const Key('home-map'),
      mapController: fmap,
      options: MapOptions(
        initialCenter: start,
        initialZoom: me == null ? 12 : 16,
        cameraConstraint: CameraConstraint.containCenter(bounds: ciBounds),
        onMapReady: () => fmapReady = true,
        interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
      ),
      children: [
        MapTiles(c, plain: true),
        if (me != null)
          MarkerLayer(
            markers: [
              Marker(
                point: me!,
                width: 44,
                height: 44,
                child: Container(
                  decoration: BoxDecoration(color: const Color(0x334285F4), shape: BoxShape.circle),
                  alignment: Alignment.center,
                  child: Container(
                    width: 18,
                    height: 18,
                    decoration: BoxDecoration(
                      color: const Color(0xFF4285F4),
                      shape: BoxShape.circle,
                      border: Border.all(color: Colors.white, width: 3),
                      boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 4)],
                    ),
                  ),
                ),
              ),
            ],
          ),
      ],
    );
  }

  Widget _pill(Widget child) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
    decoration: BoxDecoration(
      color: C.surface,
      borderRadius: BorderRadius.circular(22),
      boxShadow: const [BoxShadow(color: Color(0x26000000), blurRadius: 10, offset: Offset(0, 2))],
    ),
    child: child,
  );

  @override
  Widget build(BuildContext context) {
    return Stack(
      children: [
        // glisser la carte coupe le suivi automatique ; le bouton le rétablit
        Positioned.fill(
          child: Listener(onPointerMove: (_) => follow ? setState(() => follow = false) : null, child: _map()),
        ),
        if (widget.greeting != null)
          Positioned(
            left: 12,
            top: 12,
            child: _pill(Text(widget.greeting!, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700))),
          ),
        if (issue != null)
          Positioned(
            left: 12,
            right: 64,
            bottom: 12,
            child: _pill(
              Row(
                children: [
                  const Icon(Icons.location_off_outlined, size: 20, color: C.muted),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      issue!,
                      key: const Key('home-map-issue'),
                      maxLines: 2,
                      style: const TextStyle(fontSize: 13, color: C.muted),
                    ),
                  ),
                ],
              ),
            ),
          ),
        Positioned(
          right: 12,
          bottom: 12,
          child: Material(
            color: C.surface,
            shape: const CircleBorder(),
            elevation: 3,
            child: IconButton(
              key: const Key('home-recenter'),
              tooltip: 'Ma position',
              onPressed: locating ? null : _recenter,
              icon: locating
                  ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2))
                  : Icon(follow && me != null ? Icons.my_location : Icons.location_searching, color: C.primary),
            ),
          ),
        ),
      ],
    );
  }
}
