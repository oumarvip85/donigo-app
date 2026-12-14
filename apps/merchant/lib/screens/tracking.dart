import 'dart:async';
import 'dart:math' as math;

import 'package:firebase_auth/firebase_auth.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_database/firebase_database.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart' as gm;
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/geo.dart';
import '../core/map_style.dart';
import '../core/theme.dart';
import '../router.dart';

/// Statuts de livraison suivis en direct (le serveur reste seul juge : `live` dans l'instantané).
const liveShipmentStatuses = {'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'RETURNING'};

/// Fraîcheur de la dernière position reçue (seuils du cahier : 15 s, 30 s, 60 s).
enum Freshness { live, delayed, lastKnown, lost }

Freshness freshnessOf(double ageS) => ageS <= 15
    ? Freshness.live
    : ageS <= 30
    ? Freshness.delayed
    : ageS <= 60
    ? Freshness.lastKnown
    : Freshness.lost;

/// Polyligne encodée (format Google, précision 1e-5) envoyée par le serveur.
List<LatLng> decodePolyline(String s) {
  final out = <LatLng>[];
  var i = 0, lat = 0, lng = 0;
  int next() {
    var shift = 0, result = 0, b = 0;
    do {
      b = s.codeUnitAt(i++) - 63;
      result |= (b & 0x1f) << shift;
      shift += 5;
    } while (b >= 0x20 && i < s.length);
    return (result & 1) != 0 ? ~(result >> 1) : result >> 1;
  }

  while (i < s.length) {
    lat += next();
    if (i >= s.length) break;
    lng += next();
    out.add(LatLng(lat / 1e5, lng / 1e5));
  }
  return out;
}

/// Carte Google native (même moteur que la navigation du livreur) : clé Android injectée par la CI (NATIVE_MAPS=1).
/// Sans clé, ou hors Android : carte DoniGo (tuiles) avec les mêmes informations.
const nativeMaps = bool.fromEnvironment('NATIVE_MAPS') && !kIsWeb;

/// Tracé restant devant la moto : depuis le point du tracé le plus proche (la partie déjà parcourue disparaît),
/// relié à la moto si elle s'en écarte un peu (bord de voie, précision GPS).
List<LatLng> routeAhead(LatLng? moto, List<LatLng> route) {
  if (moto == null || route.length < 2) return route;
  const d = Distance();
  var best = 0;
  var bestD = double.infinity;
  for (var i = 0; i < route.length; i++) {
    final x = d.as(LengthUnit.Meter, moto, route[i]);
    if (x < bestD) (bestD, best) = (x, i);
  }
  // déjà engagé sur le segment suivant : on part de son extrémité
  if (best + 1 < route.length && d.as(LengthUnit.Meter, moto, route[best + 1]) < d.as(LengthUnit.Meter, route[best], route[best + 1])) best++;
  final rest = route.sublist(best);
  return [moto, ...rest];
}

/// Rotation par le plus court chemin (ex. 350° → 10° tourne de +20°, pas de −340°).
double shortestTurn(double from, double to) => ((to - from + 540) % 360) - 180;

String fmtKm(num m) => m < 1000 ? '${m.round()} m' : '${(m / 1000).toStringAsFixed(m < 10000 ? 1 : 0).replaceAll('.', ',')} km';
String fmtEta(num s) {
  final m = (s / 60).ceil().clamp(1, 100000);
  return m < 60 ? '~$m min' : '~${m ~/ 60} h ${(m % 60).toString().padLeft(2, '0')}';
}

String agoText(double s) => s < 60 ? 'il y a ${s.round()} s' : 'il y a ${(s / 60).floor()} min';

const _phaseText = {
  'ACCEPTED': 'Course acceptée · le livreur va partir',
  'TO_PICKUP': 'Le livreur se rend au point de collecte',
  'WAITING_PICKUP': 'Le livreur est au point de collecte',
  'TO_DROPOFF': 'Votre colis est en route',
  'WAITING_DROPOFF': 'Le livreur est arrivé à destination',
  'RETURNING': 'Retour du colis à l’expéditeur',
};

/// Suivi en direct (C1–C3) : moto du livreur, itinéraire calculé par le serveur, distance et temps restants estimés,
/// état de fraîcheur du GPS. Temps réel Firebase si disponible, sinon instantané toutes les 3 s.
class LiveTrackingScreen extends StatefulWidget {
  const LiveTrackingScreen({super.key, required this.id, required this.geo, this.onChat});
  final String id;
  final GeoConfig geo;

  /// Ouvre la discussion avec le livreur (fournie par l'écran de la demande quand elle est disponible).
  final VoidCallback? onChat;

  /// Ouvertures automatiques déjà faites (demande:étape), pour ne pas rouvrir après un retour volontaire.
  static final autoOpened = <String>{};

  @override
  State<LiveTrackingScreen> createState() => _LiveTrackingScreenState();
}

class _LiveTrackingScreenState extends State<LiveTrackingScreen> with TickerProviderStateMixin, WidgetsBindingObserver {
  Map? snap;
  Map? courier;
  Object? error;
  Timer? _poll, _clock;
  Duration _offset = Duration.zero; // heure serveur − heure du téléphone
  int? _epoch;
  DateTime? _captured; // dernier point affiché (rejet des points plus anciens ou en double)
  String? _routeKey;
  List<LatLng> route = const [];
  bool ended = false;

  // temps réel
  StreamSubscription<DatabaseEvent>? _rt;
  String? _rtPath;
  bool _rtFailed = false;

  // moto interpolée
  late final _anim = AnimationController(vsync: this, duration: const Duration(milliseconds: 1000));
  LatLng? _from, _to;
  double _bFrom = 0, _bTo = 0;

  // caméra
  final map = MapController();
  gm.GoogleMapController? _gmap;
  gm.BitmapDescriptor? _motoIcon, _pickupIcon, _dropoffIcon;
  int _lastPaint = 0;
  bool _ready = false, _follow = true;
  String? _fittedLeg;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _load();
    _schedule();
    _clock = Timer.periodic(const Duration(seconds: 1), (_) => mounted && !ended ? setState(() {}) : null);
    if (nativeMaps) {
      // carte native : marqueurs redessinés ~12 fois par seconde pendant le glissement de la moto
      _anim.addListener(() {
        final now = DateTime.now().millisecondsSinceEpoch;
        if (now - _lastPaint >= 80 || _anim.isCompleted) {
          _lastPaint = now;
          if (mounted) setState(() {});
        }
      });
      gm.BitmapDescriptor.asset(const ImageConfiguration(), 'assets/maps/moto_top_3d.png', width: 52, height: 52).then((b) => mounted ? setState(() => _motoIcon = b) : null).catchError((_) => null);
      gm.BitmapDescriptor.asset(const ImageConfiguration(), 'assets/maps/pin_pickup.png', width: 30, height: 30).then((b) => mounted ? setState(() => _pickupIcon = b) : null).catchError((_) => null);
      gm.BitmapDescriptor.asset(
        const ImageConfiguration(),
        'assets/maps/pin_dropoff.png',
        width: 40,
        height: 52,
      ).then((b) => mounted ? setState(() => _dropoffIcon = b) : null).catchError((_) => null);
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState s) {
    if (s == AppLifecycleState.resumed) _load(); // reprise : instantané frais avant tout point temps réel
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _poll?.cancel();
    _clock?.cancel();
    _rt?.cancel();
    _anim.dispose();
    super.dispose();
  }

  bool get _realtime => _rt != null && !_rtFailed;

  void _schedule() {
    _poll?.cancel();
    if (ended) return;
    // temps réel actif : contrôle de cohérence toutes les 15 s ; sinon instantané toutes les 3 s
    _poll = Timer.periodic(Duration(seconds: _realtime ? 15 : 3), (_) => _load());
  }

  Future<void> _load() async {
    try {
      final r = await context.session.api.get('/sender/requests/${widget.id}/tracking') as Map;
      if (!mounted) return;
      final d = r['data'] as Map?;
      if (d == null) {
        setState(() => error = 'Suivi indisponible pour cette demande.');
        return;
      }
      courier = (d['courier'] as Map?) ?? courier;
      _apply(d);
      error = null;
      final rt = r['realtime'] as Map?;
      if (rt != null && _rt == null && !_rtFailed) _connect(rt);
    } on ApiError catch (e) {
      if (mounted) setState(() => error = e.message);
    } catch (_) {
      if (mounted) setState(() => error = 'Connexion perdue : nouvel essai automatique.');
    }
  }

  /// Abonnement Firebase au nœud de la livraison (jeton du serveur, lecture seule, réservé à l'expéditeur).
  Future<void> _connect(Map rt) async {
    if (Firebase.apps.isEmpty) return; // Firebase non configurée dans cette version : instantanés seuls
    try {
      final app = Firebase.app();
      await FirebaseAuth.instanceFor(app: app).signInWithCustomToken('${rt['token']}');
      if (!mounted) return;
      _rtPath = '${rt['path']}';
      _rt = FirebaseDatabase.instanceFor(app: app, databaseURL: '${rt['url']}')
          .ref(_rtPath)
          .onValue
          .listen(
            (e) {
              final v = e.snapshot.value;
              if (v is Map && mounted) {
                _apply(v);
              } else if (v == null && mounted) {
                _load(); // nœud supprimé (fin de mission, réattribution) : état officiel du serveur
              }
            },
            onError: (_) {
              _rtFailed = true;
              _rt?.cancel();
              _rt = null;
              _schedule();
            },
          );
      _schedule();
    } catch (_) {
      _rtFailed = true; // repli : instantanés toutes les 3 s
      _schedule();
    }
  }

  static DateTime? _t(Object? v) => v is String ? DateTime.tryParse(v) : null;
  static double? _n(Object? v) => v is num ? v.toDouble() : (v is String ? double.tryParse(v) : null);

  void _apply(Map d) {
    final epoch = (d['epoch'] as num?)?.toInt();
    if (epoch != null && _epoch != null && epoch < _epoch!) return; // ancien livreur / ancienne attribution
    if (epoch != null && epoch != _epoch) {
      _epoch = epoch;
      _captured = null;
      _from = _to = null;
    }
    final st = _t(d['server_time']);
    if (st != null) _offset = st.difference(DateTime.now());
    final prev = snap;
    snap = d;
    if (d['live'] == false) {
      ended = true;
      _poll?.cancel();
      _rt?.cancel();
      _rt = null;
    }
    // itinéraire : nouvelle version seulement ; effacé pendant les attentes sur place
    final r = d['route'] as Map?;
    final key = r == null ? null : '${d['leg']}:${r['version']}';
    if (r != null && key != _routeKey && r['polyline'] is String) {
      route = decodePolyline(r['polyline'] as String);
      _routeKey = key;
    } else if (r == null && d['navigation'] == null) {
      route = const [];
      _routeKey = null;
    }
    if (prev != null && prev['leg'] != d['leg']) {
      route = r == null ? const [] : route; // nouvelle étape : l'ancien tracé disparaît
      _follow = true;
    }
    _position(d['driver_position'] as Map?);
    if (mounted) setState(() {});
    _frame();
  }

  void _position(Map? p) {
    if (p == null) return;
    final lat = _n(p['lat']), lng = _n(p['lng']);
    final at = _t(p['captured_at']);
    if (lat == null || lng == null || at == null) return;
    if (_captured != null && !at.isAfter(_captured!)) return; // point ancien ou déjà affiché
    final next = LatLng(lat, lng);
    final cur = _current;
    var bearing = _n(p['bearing_deg']);
    if (bearing == null && cur != null && const Distance().as(LengthUnit.Meter, cur, next) > 5) {
      bearing = const Distance().bearing(cur, next);
    }
    final gap = _captured == null ? 0 : at.difference(_captured!).inMilliseconds;
    _captured = at;
    final curB = _bearing;
    _from = cur ?? next;
    _to = next;
    _bFrom = curB;
    _bTo = bearing == null ? curB : curB + shortestTurn(curB, bearing);
    _anim.duration = Duration(milliseconds: gap.clamp(700, 2000));
    _anim.forward(from: cur == null ? 1 : 0);
  }

  LatLng? get _current {
    if (_from == null || _to == null) return _to;
    final t = Curves.easeInOut.transform(_anim.value);
    return LatLng(_from!.latitude + (_to!.latitude - _from!.latitude) * t, _from!.longitude + (_to!.longitude - _from!.longitude) * t);
  }

  double get _bearing => _bFrom + (_bTo - _bFrom) * Curves.easeInOut.transform(_anim.value);

  double? get ageS {
    final at = _captured; // point affiché (un point plus ancien reçu ensuite est ignoré)
    if (at == null) return null;
    return math.max(0, DateTime.now().add(_offset).difference(at).inMilliseconds / 1000);
  }

  LatLng? _place(String k) {
    final m = snap?[k] as Map?;
    final la = _n(m?['lat']), ln = _n(m?['lng']);
    return la == null || ln == null ? null : LatLng(la, ln);
  }

  /// Cadrage : moto + destination de l'étape à chaque nouvelle étape ; ensuite la moto reste visible si l'utilisateur n'a pas déplacé la carte.
  void _frame() {
    if (nativeMaps) {
      _frameNative();
      return;
    }
    if (!_ready || !mounted) return;
    final target = _place('target') ?? _place(snap?['leg'] == 'dropoff' ? 'dropoff' : 'pickup');
    final moto = _to;
    final pts = [?moto, ?target];
    if (pts.isEmpty) return;
    final leg = '${snap?['leg']}';
    final visible = moto != null && map.camera.visibleBounds.contains(moto);
    if (_fittedLeg != leg || (_follow && !visible)) {
      _fittedLeg = leg;
      if (pts.length == 1) {
        map.move(pts.first, 16);
      } else {
        map.fitCamera(CameraFit.coordinates(coordinates: pts, padding: const EdgeInsets.fromLTRB(60, 120, 60, 380), maxZoom: 17));
      }
    }
  }

  Future<void> _frameNative() async {
    final c = _gmap;
    if (c == null || !mounted) return;
    final target = _place('target') ?? _place(snap?['leg'] == 'dropoff' ? 'dropoff' : 'pickup');
    final moto = _to;
    final pts = [?moto, ?target];
    if (pts.isEmpty) return;
    final leg = '${snap?['leg']}';
    var visible = true;
    if (moto != null && _fittedLeg == leg) {
      try {
        visible = (await c.getVisibleRegion()).contains(gm.LatLng(moto.latitude, moto.longitude));
      } catch (_) {}
    }
    if (_fittedLeg != leg || (_follow && !visible)) {
      _fittedLeg = leg;
      try {
        if (pts.length == 1) {
          await c.animateCamera(gm.CameraUpdate.newLatLngZoom(gm.LatLng(pts.first.latitude, pts.first.longitude), 16));
        } else {
          final la = pts.map((p) => p.latitude), ln = pts.map((p) => p.longitude);
          final b = gm.LatLngBounds(southwest: gm.LatLng(la.reduce(math.min), ln.reduce(math.min)), northeast: gm.LatLng(la.reduce(math.max), ln.reduce(math.max)));
          await c.animateCamera(gm.CameraUpdate.newLatLngBounds(b, 70));
        }
      } catch (_) {}
    }
  }

  /// Carte Google native : moto orientée et animée, tracé restant vert, points de collecte et de livraison.
  /// La fiche du bas est déclarée en marge : le logo Google et le cadrage restent au-dessus.
  Widget _nativeMap(Map s) {
    final pickup = _place('pickup'), dropoff = _place('dropoff');
    final leg = s['leg'];
    final fr = ageS == null ? null : freshnessOf(ageS!);
    final p = _current;
    final ahead = routeAhead(p, route);
    gm.LatLng g(LatLng x) => gm.LatLng(x.latitude, x.longitude);
    final bottom = math.min(420.0, MediaQuery.sizeOf(context).height * .5);
    return Listener(
      onPointerDown: (_) => _follow = false, // l'utilisateur explore la carte : pas de recadrage forcé
      child: gm.GoogleMap(
        key: const Key('native-map'),
        style: donigoMapStyle,
        initialCameraPosition: gm.CameraPosition(target: g(_to ?? pickup ?? abidjan), zoom: 15),
        padding: EdgeInsets.only(top: MediaQuery.paddingOf(context).top + 64, bottom: bottom),
        buildingsEnabled: true,
        compassEnabled: false,
        mapToolbarEnabled: false,
        zoomControlsEnabled: false,
        myLocationButtonEnabled: false,
        rotateGesturesEnabled: false,
        tiltGesturesEnabled: false,
        trafficEnabled: false,
        onMapCreated: (c) {
          _gmap = c;
          _frame();
        },
        polylines: {
          if (ahead.length > 1) ...{
            gm.Polyline(
              polylineId: const gm.PolylineId('edge'),
              points: [for (final x in ahead) g(x)],
              color: routeEdge,
              width: 10,
              zIndex: 1,
              jointType: gm.JointType.round,
              startCap: gm.Cap.roundCap,
              endCap: gm.Cap.roundCap,
            ),
            gm.Polyline(
              polylineId: const gm.PolylineId('route'),
              points: [for (final x in ahead) g(x)],
              color: routeColor,
              width: 7,
              zIndex: 2,
              jointType: gm.JointType.round,
              startCap: gm.Cap.roundCap,
              endCap: gm.Cap.roundCap,
            ),
          },
        },
        markers: {
          if (pickup != null && leg != 'dropoff')
            gm.Marker(
              markerId: const gm.MarkerId('pickup'),
              position: g(pickup),
              icon: _pickupIcon ?? gm.BitmapDescriptor.defaultMarkerWithHue(gm.BitmapDescriptor.hueViolet),
              anchor: _pickupIcon == null ? const Offset(.5, 1) : const Offset(.5, .5),
              infoWindow: const gm.InfoWindow(title: 'Collecte'),
            ),
          if (dropoff != null)
            gm.Marker(
              markerId: const gm.MarkerId('dropoff'),
              position: g(dropoff),
              icon: _dropoffIcon ?? gm.BitmapDescriptor.defaultMarkerWithHue(gm.BitmapDescriptor.hueViolet),
              infoWindow: const gm.InfoWindow(title: 'Livraison'),
            ),
          if (p != null)
            gm.Marker(
              markerId: const gm.MarkerId('moto'),
              position: g(p),
              icon: _motoIcon ?? gm.BitmapDescriptor.defaultMarkerWithHue(gm.BitmapDescriptor.hueViolet),
              rotation: _motoIcon == null ? 0 : _bearing % 360,
              flat: _motoIcon != null,
              anchor: _motoIcon == null ? const Offset(.5, 1) : const Offset(.5, .5),
              alpha: fr == Freshness.lastKnown || fr == Freshness.lost ? .45 : 1,
              zIndexInt: 3,
            ),
        },
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final s = snap;
    return Scaffold(
      body: s == null
          ? Center(
              child: error != null
                  ? Padding(
                      padding: const EdgeInsets.all(24),
                      child: Text('$error', textAlign: TextAlign.center),
                    )
                  : const CircularProgressIndicator(color: C.primary),
            )
          : Stack(
              fit: StackFit.expand, // carte plein écran (sinon la pile prend la hauteur de la barre du haut)
              children: [
                Positioned.fill(child: nativeMaps ? _nativeMap(s) : _map(s)),
                Positioned(
                  top: 0,
                  left: 0,
                  right: 0,
                  child: SafeArea(
                    child: Padding(
                      padding: const EdgeInsets.all(8),
                      child: Row(
                        children: [
                          _round(Icons.arrow_back, 'Retour', () => Navigator.of(context).maybePop()),
                          const Spacer(),
                          _round(Icons.my_location, 'Recentrer sur le livreur', () {
                            _follow = true;
                            _fittedLeg = null;
                            _frame();
                          }),
                        ],
                      ),
                    ),
                  ),
                ),
                Positioned(
                  left: 0,
                  right: 0,
                  bottom: 0,
                  // mentions du fond de carte juste au-dessus de la fiche (jamais masquées)
                  child: Column(mainAxisSize: MainAxisSize.min, children: [if (!nativeMaps) mapAttribution(widget.geo), _panel(s)]),
                ),
              ],
            ),
    );
  }

  Widget _round(IconData i, String tip, VoidCallback f) => Material(
    color: Colors.white,
    shape: const CircleBorder(),
    elevation: 3,
    child: IconButton(
      tooltip: tip,
      icon: Icon(i, color: C.text),
      onPressed: f,
    ),
  );

  Widget _map(Map s) {
    final pickup = _place('pickup'), dropoff = _place('dropoff');
    final leg = s['leg'];
    final fr = ageS == null ? null : freshnessOf(ageS!);
    final acc = _n((s['driver_position'] as Map?)?['accuracy_m']);
    return FlutterMap(
      mapController: map,
      options: MapOptions(
        initialCenter: _to ?? pickup ?? abidjan,
        initialZoom: 15,
        minZoom: 6,
        maxZoom: 19,
        cameraConstraint: CameraConstraint.containCenter(bounds: ciBounds),
        interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
        backgroundColor: C.primarySoft,
        onMapReady: () {
          _ready = true;
          _frame();
        },
        onPositionChanged: (_, gesture) {
          if (gesture) _follow = false; // l'utilisateur explore la carte : pas de recadrage forcé
        },
      ),
      children: [
        MapTiles(widget.geo, plain: true),
        if (route.length > 1)
          AnimatedBuilder(
            animation: _anim,
            builder: (_, _) {
              final ahead = routeAhead(_current, route);
              return PolylineLayer(
                polylines: [
                  // tracé restant prune sur liseré blanc, relié à la moto
                  Polyline(points: ahead, color: routeEdge, strokeWidth: 9),
                  Polyline(points: ahead, color: routeColor, strokeWidth: 6),
                ],
              );
            },
          ),
        AnimatedBuilder(
          animation: _anim,
          builder: (_, _) {
            final p = _current;
            return Stack(
              children: [
                if (p != null && acc != null && acc > 50)
                  CircleLayer(
                    circles: [
                      CircleMarker(point: p, radius: acc, useRadiusInMeter: true, color: C.primary.withValues(alpha: .10), borderColor: C.primary.withValues(alpha: .35), borderStrokeWidth: 1),
                    ],
                  ),
                MarkerLayer(
                  markers: [
                    if (pickup != null && leg != 'dropoff') dot(pickup, C.primary, icon: Icons.inventory_2),
                    if (dropoff != null) dot(dropoff, C.primary, icon: Icons.flag),
                    if (p != null)
                      Marker(
                        point: p,
                        width: 56,
                        height: 56,
                        child: Semantics(
                          label: 'Position du livreur',
                          child: Opacity(
                            opacity: fr == Freshness.lastKnown || fr == Freshness.lost ? .45 : 1,
                            child: Transform.rotate(
                              angle: _bearing * math.pi / 180,
                              child: Image.asset('assets/maps/moto_top_3d.png', key: const Key('moto'), width: 52, height: 52, filterQuality: FilterQuality.medium),
                            ),
                          ),
                        ),
                      ),
                  ],
                ),
              ],
            );
          },
        ),
      ],
    );
  }

  (String, Color)? _gps() {
    final a = ageS;
    if (a == null) return ('Position du livreur en attente…', C.muted);
    final q = (snap?['driver_position'] as Map?)?['quality'];
    return switch (freshnessOf(a)) {
      Freshness.live => q == 'approximate' ? ('Position approximative · en direct', C.warn) : ('Position en direct', C.success),
      Freshness.delayed => ('Position retardée · ${agoText(a)}', C.warn),
      Freshness.lastKnown => ('Dernière position connue · ${agoText(a)}', C.warn),
      Freshness.lost => ('Suivi GPS interrompu · dernière position ${agoText(a)}', C.error),
    };
  }

  /// Titre de la fiche : temps d'arrivée estimé façon VTC (« Arrive dans ≈ 4 min »), sinon l'étape en cours.
  String _headline(Map s, num? remS) {
    final phase = '${s['phase'] ?? ''}';
    if (ended) return 'Suivi terminé';
    if (remS != null) {
      final m = (remS / 60).ceil().clamp(1, 100000);
      final t = m < 60 ? '≈ $m min' : '≈ ${m ~/ 60} h ${(m % 60).toString().padLeft(2, '0')}';
      return switch (phase) {
        'TO_PICKUP' => 'Arrive dans $t',
        'TO_DROPOFF' => 'Livraison dans $t',
        'RETURNING' => 'Retour dans $t',
        _ => _phaseText[phase] ?? 'Suivi de la livraison',
      };
    }
    return _phaseText[phase] ?? 'Suivi de la livraison';
  }

  Widget _panel(Map s) {
    final nav = s['navigation'] as Map?;
    final a = ageS;
    final fresh = a != null && a <= 30;
    final remS = _n(nav?['remaining_s']), remM = _n(nav?['remaining_m']);
    final hasEta = nav != null && fresh && remS != null && remM != null;
    final arrival = hasEta ? DateTime.now().add(Duration(seconds: remS.round())) : null;
    final eta = hasEta ? '${fmtKm(remM)} · arrivée vers ${arrival!.hour.toString().padLeft(2, '0')}:${arrival.minute.toString().padLeft(2, '0')}' : null;
    final etaNote = nav == null || hasEta
        ? null
        : nav['error'] != null
        ? 'Itinéraire indisponible pour le moment'
        : !fresh && a != null
        ? 'Estimation suspendue : position du livreur trop ancienne'
        : 'Calcul de l’itinéraire…';
    final gps = _gps();
    final c = courier;
    final phone = c?['phone'] as String?;
    final target = s['target'] as Map?;
    final dropoff = s['leg'] == 'dropoff';
    return Container(
      key: const Key('track-panel'),
      decoration: const BoxDecoration(
        color: C.surface,
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
        boxShadow: [BoxShadow(color: Colors.black26, blurRadius: 14)],
      ),
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(18, 10, 18, 14),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Center(
                child: Container(
                  width: 40,
                  height: 4,
                  margin: const EdgeInsets.only(bottom: 10),
                  decoration: BoxDecoration(color: C.border, borderRadius: BorderRadius.circular(2)),
                ),
              ),
              Text(
                _headline(s, hasEta ? remS : null),
                key: const Key('track-headline'),
                style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 22, height: 1.15),
              ),
              if (eta != null && !ended)
                Padding(
                  padding: const EdgeInsets.only(top: 2),
                  child: Text(
                    eta,
                    key: const Key('track-eta'),
                    style: const TextStyle(color: C.muted, fontSize: 14),
                  ),
                ),
              if (etaNote != null && !ended) Text(etaNote, style: const TextStyle(color: C.muted, fontSize: 12.5)),
              if (gps != null && !ended)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Row(
                    children: [
                      Icon(Icons.circle, size: 9, color: gps.$2),
                      const SizedBox(width: 6),
                      Expanded(
                        child: Text(
                          gps.$1,
                          key: const Key('track-gps'),
                          style: TextStyle(color: gps.$2, fontWeight: FontWeight.w600, fontSize: 13),
                        ),
                      ),
                    ],
                  ),
                ),
              if (error != null)
                Padding(
                  padding: const EdgeInsets.only(top: 4),
                  child: Text('$error', style: const TextStyle(color: C.error, fontSize: 12.5)),
                ),
              if (c != null) ...[
                const Divider(height: 22),
                Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text.rich(
                            TextSpan(
                              children: [
                                TextSpan(text: '${c['name'] ?? 'Votre livreur'}'),
                                if (c['rating'] != null) TextSpan(text: '  ★ ${(c['rating'] as num).toStringAsFixed(2).replaceAll('.', ',')}'),
                              ],
                            ),
                            style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 17),
                          ),
                          Text(_vehicle('${c['vehicle'] ?? ''}'), style: const TextStyle(color: C.muted, fontSize: 13.5)),
                        ],
                      ),
                    ),
                    Container(
                      width: 56,
                      height: 56,
                      decoration: const BoxDecoration(color: C.bg, shape: BoxShape.circle),
                      padding: const EdgeInsets.all(6),
                      child: Image.asset('assets/maps/moto_top_3d.png', filterQuality: FilterQuality.medium),
                    ),
                  ],
                ),
                if (!ended && (phone != null || widget.onChat != null)) ...[
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      if (phone != null)
                        Expanded(
                          child: FilledButton.icon(
                            key: const Key('track-call'),
                            style: FilledButton.styleFrom(
                              backgroundColor: callColor,
                              foregroundColor: Colors.white,
                              minimumSize: const Size.fromHeight(48),
                              shape: const StadiumBorder(),
                            ).copyWith(backgroundBuilder: _plainBg),
                            onPressed: () => launchUrl(Uri.parse('tel:$phone')),
                            icon: const Icon(Icons.call, size: 20),
                            label: const Text('Appeler', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
                          ),
                        ),
                      if (phone != null && widget.onChat != null) const SizedBox(width: 10),
                      if (widget.onChat != null)
                        Expanded(
                          child: FilledButton.icon(
                            key: const Key('track-chat'),
                            style: FilledButton.styleFrom(
                              backgroundColor: C.bg,
                              foregroundColor: C.text,
                              minimumSize: const Size.fromHeight(48),
                              shape: const StadiumBorder(),
                            ).copyWith(backgroundBuilder: _plainBg),
                            onPressed: widget.onChat,
                            icon: const Icon(Icons.chat_bubble, size: 18),
                            label: const Text('Discussion', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
                          ),
                        ),
                    ],
                  ),
                ],
              ],
              if (target != null && !ended) ...[
                const SizedBox(height: 12),
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(dropoff ? Icons.flag : Icons.inventory_2, size: 20, color: C.primary),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text(
                        '${dropoff ? 'Livraison' : 'Collecte'} : ${[target['label'], target['commune']].where((x) => '${x ?? ''}'.isNotEmpty).join(', ')}',
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(color: C.text, fontSize: 14),
                      ),
                    ),
                  ],
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

String _vehicle(String v) => switch (v.toLowerCase()) {
  'moto' || 'motorbike' || 'motorcycle' => 'Moto',
  'car' || 'voiture' => 'Voiture',
  'bike' || 'velo' || 'vélo' => 'Vélo',
  'tricycle' => 'Tricycle',
  'van' || 'camionnette' => 'Camionnette',
  '' => 'Livreur DoniGo',
  _ => v[0].toUpperCase() + v.substring(1),
};

/// Couleurs de suivi aux couleurs DoniGo : tracé prune sur liseré blanc (lisible sur les routes), appel prune.
const routeColor = C.primary, routeEdge = Colors.white, callColor = C.primary;

/// Fond uni (le thème peint un dégradé prune par défaut sur les boutons pleins).
Widget _plainBg(BuildContext _, Set<WidgetState> _, Widget? child) => child ?? const SizedBox.shrink();
