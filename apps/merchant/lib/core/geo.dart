import 'dart:async';
import 'dart:convert';
import 'dart:math';

import 'package:flutter/foundation.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:geolocator/geolocator.dart';
import 'package:http/http.dart' as http;
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import 'api.dart';
import 'theme.dart';
import 'ui.dart';

/// Coordonnée JSON tolérante : nombre ou chaîne décimale (« 5.345600 », valeur DECIMAL MySQL).
double? asCoord(Object? v) => v is num ? v.toDouble() : (v is String ? double.tryParse(v) : null);

/// Identité de l'application Android, exigée par Google pour une clé restreinte au package (tuiles de carte).
const _androidPackage = 'ci.donigo.expediteur';
const _androidCert = '2CF5C36597B77959D8879ADD9696A350DF9003CA';

/// Emprise de la Côte d'Ivoire : la carte ne sort pas de cette zone.
final ciBounds = LatLngBounds(const LatLng(4.2, -8.7), const LatLng(10.8, -2.4));
const abidjan = LatLng(5.3236, -4.0237);

bool inCi(double lat, double lng) => lat >= 4.2 && lat <= 10.8 && lng >= -8.7 && lng <= -2.4;

/// Position actuelle (autorisation demandée) : (lat, lng, précision m). Lève un message en français.
Future<(double, double, int)> currentPosition() async {
  if (!await Geolocator.isLocationServiceEnabled()) throw 'Localisation désactivée : activez le GPS.';
  var p = await Geolocator.checkPermission();
  if (p == LocationPermission.denied) p = await Geolocator.requestPermission();
  if (p == LocationPermission.denied || p == LocationPermission.deniedForever) throw 'Autorisez l’accès à votre position, ou saisissez l’adresse.';
  Position? last;
  if (!kIsWeb) {
    try {
      last = await Geolocator.getLastKnownPosition();
    } catch (_) {}
  }
  try {
    final pos = await Geolocator.getCurrentPosition(
      locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 15)),
    ).catchError((Object e) => last ?? (throw e));
    return (pos.latitude, pos.longitude, pos.accuracy.round());
  } catch (_) {
    throw 'Position introuvable : réessayez ou saisissez l’adresse.';
  }
}

/// Lieu choisi : libellé lisible, commune, coordonnées, repère facultatif.
class Place {
  Place({required this.title, this.subtitle = '', this.commune, required this.lat, required this.lng, this.notes, this.gps = false, this.accuracy});
  final String title;
  final String subtitle;
  final String? commune;
  final double lat, lng;
  final String? notes;

  /// Position issue du GPS de l'appareil (affichée « Ma position »).
  final bool gps;
  final int? accuracy;

  String get label => subtitle.isEmpty || subtitle.contains(title) ? (subtitle.isEmpty ? title : subtitle) : '$title, $subtitle';
  LatLng get point => LatLng(lat, lng);

  /// Faux pour une adresse saisie sans position (coordonnées 0,0) : jamais envoyée comme position.
  bool get hasPoint => lat != 0 || lng != 0;

  Place copy({String? title, String? subtitle, String? commune, String? notes}) =>
      Place(title: title ?? this.title, subtitle: subtitle ?? this.subtitle, commune: commune ?? this.commune, lat: lat, lng: lng, notes: notes ?? this.notes, gps: gps, accuracy: accuracy);

  static Place fromApi(Map d, {bool gps = false, int? accuracy}) =>
      Place(title: '${d['title'] ?? ''}', subtitle: '${d['subtitle'] ?? ''}', commune: d['commune'] as String?, lat: asCoord(d['lat'])!, lng: asCoord(d['lng'])!, gps: gps, accuracy: accuracy);
}

/// Configuration carte du serveur (fournisseur + clé publique restreinte). Mise en cache pour la session.
class GeoConfig {
  GeoConfig(this.available, this.provider, this.key);
  final bool available;
  final String? provider;
  final String? key;

  static GeoConfig? _cache;
  static Future<GeoConfig> load(Api api) async {
    if (_cache != null) return _cache!;
    try {
      final d = ((await api.get('/sender/geo/config', {'platform': kIsWeb ? 'web' : (defaultTargetPlatform == TargetPlatform.iOS ? 'ios' : 'android')})) as Map)['data'] as Map;
      return _cache = GeoConfig(d['available'] == true, d['provider'] as String?, d['tiles_key'] as String?);
    } catch (_) {
      return GeoConfig(false, null, null); // réessayé au prochain affichage
    }
  }
}

/// Session de tuiles Google (Map Tiles API), valable plusieurs jours : créée une fois.
String? _gSession;
DateTime? _gExpiry;

Map<String, String> _androidHeaders() => !kIsWeb && defaultTargetPlatform == TargetPlatform.android ? {'X-Android-Package': _androidPackage, 'X-Android-Cert': _androidCert} : {};

Future<String?>? _gPending;

Future<String?> _googleSession(String key) => _gPending ??= _createGoogleSession(key).whenComplete(() => _gPending = null);

Future<String?> _createGoogleSession(String key) async {
  if (_gSession != null && _gExpiry != null && _gExpiry!.isAfter(DateTime.now().add(const Duration(hours: 1)))) return _gSession;
  final r = await http
      .post(
        Uri.parse('https://tile.googleapis.com/v1/createSession?key=$key'),
        headers: {'Content-Type': 'application/json', ..._androidHeaders()},
        body: jsonEncode({'mapType': 'roadmap', 'language': 'fr-FR', 'region': 'CI'}),
      )
      .timeout(const Duration(seconds: 10));
  if (r.statusCode != 200) return null;
  final d = jsonDecode(r.body) as Map;
  _gSession = d['session'] as String?;
  _gExpiry = DateTime.fromMillisecondsSinceEpoch((int.tryParse('${d['expiry']}') ?? 0) * 1000);
  return _gSession;
}

/// Fond de carte selon le fournisseur configuré ; OpenStreetMap si les tuiles du fournisseur sont indisponibles.
class MapTiles extends StatefulWidget {
  const MapTiles(this.cfg, {super.key});
  final GeoConfig cfg;
  @override
  State<MapTiles> createState() => _MapTilesState();
}

class _MapTilesState extends State<MapTiles> {
  String? session;
  bool ready = false, failed = false;

  @override
  void initState() {
    super.initState();
    final c = widget.cfg;
    if (c.provider == 'google' && c.key != null) {
      _googleSession(c.key!).then((s) => mounted ? setState(() => (session = s, ready = true, failed = s == null)) : null).catchError((_) {
        if (mounted) setState(() => (ready = true, failed = true));
      });
    } else {
      ready = true;
    }
  }

  @override
  Widget build(BuildContext context) {
    if (!ready) return const SizedBox.shrink();
    final c = widget.cfg;
    if (!failed && c.provider == 'google' && session != null) {
      return TileLayer(
        urlTemplate: 'https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}?session={s}&key={k}',
        additionalOptions: {'s': session!, 'k': c.key!},
        maxNativeZoom: 20,
        tileProvider: NetworkTileProvider(headers: _androidHeaders()),
        userAgentPackageName: _androidPackage,
        tileBuilder: _tinted,
      );
    }
    if (!failed && c.provider == 'mapbox' && c.key != null) {
      return TileLayer(
        urlTemplate: 'https://api.mapbox.com/styles/v1/mapbox/streets-v12/tiles/512/{z}/{x}/{y}@2x?access_token={k}',
        additionalOptions: {'k': c.key!},
        tileDimension: 512,
        zoomOffset: -1,
        userAgentPackageName: _androidPackage,
        tileBuilder: _tinted,
      );
    }
    return TileLayer(urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', userAgentPackageName: _androidPackage, maxNativeZoom: 19, tileBuilder: _tinted);
  }
}

/// Teinte de marque appliquée au fond de carte : les clairs tirent vers un rose très pâle, les foncés vers la prune.
final ColorFilter _brand = () {
  const a = 0.42; // part de la teinte
  const o = [0x30, 0x13, 0x2F], w = [0xFF, 0xF2, 0xFA];
  final m = <double>[];
  for (var c = 0; c < 3; c++) {
    final f = (w[c] - o[c]) / 255;
    final lum = [0.2126 * f, 0.7152 * f, 0.0722 * f];
    for (var k = 0; k < 3; k++) {
      m.add((1 - a) * (k == c ? 1 : 0) + a * lum[k]);
    }
    m.addAll([0, a * o[c]]);
  }
  m.addAll([0, 0, 0, 1, 0]);
  return ColorFilter.matrix(m);
}();

Widget _tinted(BuildContext context, Widget tile, TileImage _) => ColorFiltered(colorFilter: _brand, child: tile);

String _attribution(GeoConfig c) => switch (c.provider) {
  'google' => 'Google',
  'mapbox' => '© Mapbox © OpenStreetMap',
  _ => '© OpenStreetMap',
};

Widget _attr(GeoConfig c) => Align(
  alignment: Alignment.bottomLeft,
  child: Container(
    margin: const EdgeInsets.all(4),
    padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 1),
    color: Colors.white70,
    child: Text(_attribution(c), style: const TextStyle(fontSize: 10, color: C.muted)),
  ),
);

/// Point de carte (collecte = vert, livraison = magenta).
Marker dot(LatLng p, Color color, {IconData icon = Icons.circle}) => Marker(
  point: p,
  width: 30,
  height: 30,
  child: Container(
    decoration: BoxDecoration(
      color: color,
      shape: BoxShape.circle,
      border: Border.all(color: Colors.white, width: 3),
      boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 4)],
    ),
    child: Icon(icon, size: 12, color: Colors.white),
  ),
);

/// Carte du trajet : collecte et livraison cadrées ensemble, zoom et recentrage, étiquette de l'adresse de collecte.
class RouteMap extends StatefulWidget {
  const RouteMap({
    super.key,
    required this.cfg,
    this.from,
    this.to,
    this.height = 200,
    this.fromLabel,
    this.onLocate,
    this.radius = 16,
    this.controls = true,
    this.pulse = false,
    this.padding,
    this.path,
    this.vehicle,
  });
  final GeoConfig cfg;

  /// Véhicule du livreur (moto, bike, car, van, foot) : le point de départ devient une icône 3D animée
  /// qui glisse le long du tracé entre deux positions reçues.
  final String? vehicle;

  /// Tracé routier réel (fournisseur cartographique) ; sans lui, simple trait pointillé entre les deux points.
  final List<LatLng>? path;
  final LatLng? from, to;
  final double height;
  final String? fromLabel;
  final VoidCallback? onLocate;
  final double radius;
  final bool controls;

  /// Ondes autour du point de collecte (recherche de livreur en cours).
  final bool pulse;

  /// Marge de cadrage (ex. laisser la place à un panneau en bas).
  final EdgeInsets? padding;
  @override
  State<RouteMap> createState() => _RouteMapState();
}

class _RouteMapState extends State<RouteMap> with TickerProviderStateMixin {
  final map = MapController();

  // --- Véhicule animé : déplacement fluide le long du tracé entre deux positions GPS ---
  late final _move = AnimationController(vsync: this, duration: const Duration(seconds: 9));
  late final _bob = AnimationController(vsync: this, duration: const Duration(milliseconds: 700));
  List<LatLng> _leg = const [];
  List<double> _cum = const [0];
  bool _east = false;

  @override
  void initState() {
    super.initState();
    if (widget.from != null) _leg = [widget.from!];
    _move.addStatusListener((st) {
      if (st == AnimationStatus.completed || st == AnimationStatus.dismissed) _bob.stop();
    });
  }

  @override
  void didUpdateWidget(RouteMap old) {
    super.didUpdateWidget(old);
    final to = widget.from;
    if (widget.vehicle == null || to == null) return;
    if (_leg.isEmpty) {
      _leg = [to];
      _cum = const [0];
      return;
    }
    final start = _vehicleAt(_move.value).$1;
    if (start == to) return;
    const d = Distance();
    // saut important (première position, reprise après coupure) : placement direct
    if (d.as(LengthUnit.Meter, start, to) > 3000) {
      _setLeg([to]);
      _move.value = 1;
      return;
    }
    _setLeg(_subPath(widget.path, start, to));
    _move.forward(from: 0);
    _bob.repeat(reverse: true);
  }

  void _setLeg(List<LatLng> pts) {
    const d = Distance();
    final c = <double>[0];
    for (var i = 1; i < pts.length; i++) {
      c.add(c.last + d.as(LengthUnit.Meter, pts[i - 1], pts[i]));
    }
    _leg = pts;
    _cum = c;
  }

  /// Portion du tracé routier entre deux positions (points les plus proches) ; sinon ligne droite.
  static List<LatLng> _subPath(List<LatLng>? path, LatLng a, LatLng b) {
    if (path == null || path.length < 2) return [a, b];
    const d = Distance();
    int near(LatLng p) {
      var best = 0;
      var bd = double.infinity;
      for (var i = 0; i < path.length; i++) {
        final x = d.as(LengthUnit.Meter, p, path[i]);
        if (x < bd) {
          bd = x;
          best = i;
        }
      }
      return bd < 150 ? best : -1;
    }

    final i0 = near(a), i1 = near(b);
    if (i0 < 0 || i1 < 0 || i1 <= i0) return [a, b];
    return [a, ...path.sublist(i0 + 1, i1 + 1), b];
  }

  /// Position affichée à l'avancement t (0..1) et orientation (vers l'est ?).
  (LatLng, bool) _vehicleAt(double t) {
    if (_leg.isEmpty) return (widget.from ?? abidjan, _east);
    if (_leg.length == 1 || _cum.last == 0) return (_leg.last, _east);
    final target = _cum.last * t.clamp(0, 1);
    var i = 1;
    while (i < _cum.length - 1 && _cum[i] < target) {
      i++;
    }
    final a = _leg[i - 1], b = _leg[i];
    final seg = _cum[i] - _cum[i - 1];
    final f = seg == 0 ? 1.0 : ((target - _cum[i - 1]) / seg).clamp(0.0, 1.0);
    if ((b.longitude - a.longitude).abs() > 1e-6) _east = b.longitude > a.longitude;
    return (LatLng(a.latitude + (b.latitude - a.latitude) * f, a.longitude + (b.longitude - a.longitude) * f), _east);
  }

  @override
  void dispose() {
    _move.dispose();
    _bob.dispose();
    super.dispose();
  }

  CameraFit get _fit {
    final pts = [?widget.from, ?widget.to];
    return pts.length == 2
        ? CameraFit.coordinates(coordinates: pts, padding: widget.padding ?? const EdgeInsets.fromLTRB(48, 48, 64, 48), maxZoom: 16)
        : CameraFit.coordinates(coordinates: pts.isEmpty ? [abidjan] : pts, maxZoom: pts.isEmpty ? 11 : 15.5);
  }

  String get _mapKey {
    final from = widget.from, to = widget.to;
    return widget.vehicle != null ? 'v|${to?.latitude},${to?.longitude}' : '${from?.latitude},${from?.longitude}|${to?.latitude},${to?.longitude}';
  }

  // Options mémorisées tant que la carte n'est pas recréée : une nouvelle instance à chaque rendu
  // déclencherait une ré-application des contraintes de caméra (assertion flutter_map).
  MapOptions? _opts;
  String? _optsKey;
  MapOptions _options() {
    final k = '$_mapKey|${widget.controls}';
    if (_opts != null && _optsKey == k) return _opts!;
    _optsKey = k;
    final pts = [?widget.from, ?widget.to];
    return _opts = MapOptions(
      // centre initial dans les limites (le défaut de flutter_map est hors Côte d'Ivoire) ; le cadrage suit
      initialCenter: pts.isEmpty ? abidjan : pts.first,
      initialCameraFit: _fit,
      minZoom: 6,
      maxZoom: 19,
      cameraConstraint: CameraConstraint.containCenter(bounds: ciBounds),
      interactionOptions: InteractionOptions(flags: widget.controls ? InteractiveFlag.all & ~InteractiveFlag.rotate : InteractiveFlag.none),
      backgroundColor: C.primarySoft,
    );
  }

  void _zoom(double d) => map.move(map.camera.center, (map.camera.zoom + d).clamp(6, 19));

  Widget _ctl(IconData i, String tip, VoidCallback f) => Padding(
    padding: const EdgeInsets.only(bottom: 6),
    child: Material(
      color: Colors.white,
      shape: const CircleBorder(),
      elevation: 2,
      child: IconButton(
        tooltip: tip,
        iconSize: 20,
        visualDensity: VisualDensity.compact,
        icon: Icon(i, color: C.text),
        onPressed: f,
      ),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final from = widget.from, to = widget.to;
    return ClipRRect(
      borderRadius: BorderRadius.circular(widget.radius),
      child: SizedBox(
        height: widget.height,
        child: Stack(
          children: [
            FlutterMap(
              key: ValueKey(_mapKey),
              mapController: map,
              options: _options(),
              children: [
                MapTiles(widget.cfg),
                if (widget.path != null && widget.path!.length > 1)
                  PolylineLayer(
                    polylines: [
                      Polyline(points: widget.path!, color: C.plum, strokeWidth: 8),
                      Polyline(points: widget.path!, color: C.primary, strokeWidth: 5),
                    ],
                  )
                else if (from != null && to != null)
                  PolylineLayer(
                    polylines: [
                      Polyline(
                        points: [from, to],
                        color: C.primary,
                        strokeWidth: 3.5,
                        pattern: StrokePattern.dashed(segments: const [10, 7]),
                      ),
                    ],
                  ),
                MarkerLayer(
                  markers: [
                    if (from != null && widget.vehicle == null && (widget.fromLabel ?? '').isNotEmpty)
                      Marker(
                        point: from,
                        width: 230,
                        height: 30,
                        alignment: Alignment.centerRight,
                        child: Align(alignment: Alignment.centerLeft, child: _chip(widget.fromLabel!)),
                      ),
                    if (from != null && widget.pulse) Marker(point: from, width: 120, height: 120, child: const _Pulse()),
                    if (from != null && widget.vehicle == null) dot(from, C.success, icon: Icons.arrow_upward),
                    if (to != null) dot(to, C.primary, icon: Icons.arrow_downward),
                  ],
                ),
                if (from != null && widget.vehicle != null)
                  AnimatedBuilder(
                    animation: Listenable.merge([_move, _bob]),
                    builder: (_, _) {
                      final (p, east) = _vehicleAt(_move.value);
                      return MarkerLayer(
                        markers: [
                          if ((widget.fromLabel ?? '').isNotEmpty)
                            Marker(
                              point: p,
                              width: 230,
                              height: 30,
                              alignment: const Alignment(0, -3.2),
                              child: Center(child: _chip(widget.fromLabel!)),
                            ),
                          Marker(
                            point: p,
                            width: 64,
                            height: 64,
                            alignment: const Alignment(0, -0.55),
                            child: VehicleIcon(widget.vehicle!, east: east, bob: _bob.value),
                          ),
                        ],
                      );
                    },
                  ),
                _attr(widget.cfg),
              ],
            ),
            if (widget.controls)
              Positioned(
                right: 8,
                bottom: 4,
                child: Column(
                  children: [
                    _ctl(Icons.add, 'Zoomer', () => _zoom(1)),
                    _ctl(Icons.remove, 'Dézoomer', () => _zoom(-1)),
                    _ctl(Icons.my_location, 'Recentrer', () {
                      if (widget.onLocate != null) return widget.onLocate!();
                      map.fitCamera(_fit);
                    }),
                  ],
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// Icône 3D du véhicule du livreur (avec ombre au sol) ; retournée selon le sens de la marche.
class VehicleIcon extends StatelessWidget {
  const VehicleIcon(this.vehicle, {super.key, this.east = false, this.bob = 0});
  final String vehicle;
  final bool east;

  /// 0..1 : léger rebond pendant le déplacement (moteur, chaussée).
  final double bob;

  static const _assets = {'moto', 'bike', 'car', 'van', 'foot'};
  static const _labels = {'moto': 'Livreur à moto', 'bike': 'Livreur à vélo', 'car': 'Livreur en voiture', 'van': 'Livreur en camionnette', 'foot': 'Livreur à pied'};

  @override
  Widget build(BuildContext context) {
    final v = _assets.contains(vehicle) ? vehicle : 'moto';
    // toutes les images regardent vers la gauche : retournées quand le livreur va vers l'est
    final flip = east;
    return Semantics(
      label: _labels[v],
      child: Stack(
        alignment: Alignment.bottomCenter,
        children: [
          Positioned(
            bottom: 2,
            child: Container(
              width: 40,
              height: 9,
              decoration: BoxDecoration(
                borderRadius: BorderRadius.circular(20),
                gradient: RadialGradient(colors: [Colors.black.withValues(alpha: .35), Colors.black.withValues(alpha: 0)]),
              ),
            ),
          ),
          Transform.translate(
            offset: Offset(0, -2.5 * bob),
            child: Transform.flip(
              flipX: flip,
              child: Image.asset('assets/couriers/$v.png', width: 58, height: 58, filterQuality: FilterQuality.medium),
            ),
          ),
        ],
      ),
    );
  }
}

class _Pulse extends StatefulWidget {
  const _Pulse();
  @override
  State<_Pulse> createState() => _PulseState();
}

class _PulseState extends State<_Pulse> with SingleTickerProviderStateMixin {
  late final a = AnimationController(vsync: this, duration: const Duration(milliseconds: 1800))..repeat();

  @override
  void dispose() {
    a.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => IgnorePointer(
    child: AnimatedBuilder(
      animation: a,
      builder: (_, _) => Stack(
        alignment: Alignment.center,
        children: [
          for (final k in [0.0, 0.5])
            Builder(
              builder: (_) {
                final t = (a.value + k) % 1;
                return Container(
                  width: 30 + 90 * t,
                  height: 30 + 90 * t,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: C.primary.withValues(alpha: .22 * (1 - t)),
                    border: Border.all(color: C.primary.withValues(alpha: .5 * (1 - t)), width: 2),
                  ),
                );
              },
            ),
        ],
      ),
    ),
  );
}

/// Distance à vol d'oiseau en mètres.
double crowMeters(LatLng a, LatLng b) => const Distance().as(LengthUnit.Meter, a, b);

Widget _chip(String t) => Container(
  margin: const EdgeInsets.only(left: 18),
  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
  decoration: BoxDecoration(
    color: Colors.white,
    borderRadius: BorderRadius.circular(8),
    boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 4)],
  ),
  child: Row(
    mainAxisSize: MainAxisSize.min,
    children: [
      const Icon(Icons.north, size: 12, color: C.success),
      const SizedBox(width: 4),
      ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 170),
        child: Text(
          t,
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: const TextStyle(fontSize: 11.5, fontWeight: FontWeight.w800, color: C.text),
        ),
      ),
    ],
  ),
);

/// Ligne d'adresse (collecte / livraison), comme dans une application de course.
class AddressRow extends StatelessWidget {
  const AddressRow({super.key, required this.color, required this.caption, required this.text, this.sub, this.onTap, this.loading = false, this.error, this.trailing});
  final Color color;
  final String caption;
  final String text;
  final String? sub;
  final VoidCallback? onTap;
  final bool loading;
  final String? error;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => InkWell(
    onTap: onTap,
    borderRadius: BorderRadius.circular(12),
    child: Padding(
      padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 4),
      child: Row(
        children: [
          Container(
            width: 14,
            height: 14,
            decoration: BoxDecoration(
              color: color,
              shape: BoxShape.circle,
              border: Border.all(color: Colors.white, width: 2),
              boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 2)],
            ),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(caption, style: const TextStyle(color: C.muted, fontSize: 12)),
                if (loading)
                  const Padding(padding: EdgeInsets.only(top: 4), child: LinearProgressIndicator(minHeight: 2))
                else
                  Text(
                    text,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
                  ),
                if (sub != null && sub!.isNotEmpty && !loading)
                  Text(
                    sub!,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(color: C.muted, fontSize: 13),
                  ),
                if (error != null) Text(error!, style: const TextStyle(color: C.error, fontSize: 12)),
              ],
            ),
          ),
          trailing ?? const Icon(Icons.chevron_right, color: C.muted),
        ],
      ),
    ),
  );
}

/// Adresse de la position GPS actuelle (géocodage inverse côté serveur). Lève un message en français.
Future<Place> locateMe(Api api) async {
  final p = await currentPosition();
  if (!inCi(p.$1, p.$2)) throw 'Votre position est hors de Côte d’Ivoire : choisissez l’adresse sur la carte.';
  try {
    final d = ((await api.get('/sender/geo/reverse', {'lat': '${p.$1}', 'lng': '${p.$2}'})) as Map)['data'] as Map;
    return Place.fromApi(d, gps: true, accuracy: p.$3);
  } on ApiError {
    return Place(title: 'Ma position', lat: p.$1, lng: p.$2, gps: true, accuracy: p.$3);
  }
}

/// Ouvre le choix d'adresse sur carte et renvoie le lieu confirmé.
Future<Place?> pickPlace(BuildContext context, Api api, {required String title, Place? initial, LatLng? near, bool search = false, String confirm = 'Confirmer ce lieu', bool notes = true}) =>
    Navigator.of(context).push<Place>(
      MaterialPageRoute(
        fullscreenDialog: true,
        builder: (_) => PlacePicker(api: api, title: title, initial: initial, near: near, search: search, confirm: confirm, notes: notes),
      ),
    );

/// Choix d'un lieu en Côte d'Ivoire : carte déplaçable avec repère central, suggestions en direct, ma position, adresses enregistrées.
class PlacePicker extends StatefulWidget {
  const PlacePicker({super.key, required this.api, required this.title, this.initial, this.near, this.search = false, this.confirm = 'Confirmer ce lieu', this.notes = true});
  final Api api;
  final String title;
  final Place? initial;
  final LatLng? near;
  final bool search;
  final String confirm;
  final bool notes;
  @override
  State<PlacePicker> createState() => _PlacePickerState();
}

class _PlacePickerState extends State<PlacePicker> {
  final map = MapController();
  final q = TextEditingController();
  final focus = FocusNode();
  late final notes = TextEditingController(text: widget.initial?.notes ?? '');
  final manualLabel = TextEditingController();
  final commune = TextEditingController();
  final session = List.generate(24, (_) => Random.secure().nextInt(36).toRadixString(36)).join();
  GeoConfig? cfg;
  Place? place;
  List suggestions = [];
  List saved = [];
  bool searching = false, resolving = false, moving = false, locating = false;
  late bool searchMode = widget.search;
  String? searchErr;
  Timer? _debounce, _idle;
  int _seq = 0;

  @override
  void initState() {
    super.initState();
    place = widget.initial;
    commune.text = widget.initial?.commune ?? '';
    GeoConfig.load(widget.api).then((c) {
      if (!mounted) return;
      setState(() => cfg = c);
      if (c.available && place == null && !widget.search) myPosition();
      if (widget.search) focus.requestFocus();
    });
    widget.api.get('/sender/addresses').then((r) => mounted ? setState(() => saved = (r as Map)['data'] as List) : null).catchError((_) => null);
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _idle?.cancel();
    focus.dispose();
    super.dispose();
  }

  LatLng get _near => place?.point ?? widget.near ?? abidjan;

  void _moveTo(Place p) {
    _idle?.cancel();
    _seq++;
    moving = false;
    resolving = false;
    q.clear();
    suggestions = [];
    searchMode = false;
    focus.unfocus();
    if (p.hasPoint) map.move(p.point, max(map.camera.zoom, 16.5));
    setState(() {
      place = p;
      commune.text = p.commune ?? '';
    });
  }

  Future<void> myPosition() async {
    setState(() => locating = true);
    try {
      final p = await locateMe(widget.api);
      if (!mounted) return;
      focus.unfocus();
      _moveTo(p);
    } catch (e) {
      if (mounted) toast(context, '$e', error: true);
    } finally {
      if (mounted) setState(() => locating = false);
    }
  }

  void onQuery(String v) {
    _debounce?.cancel();
    if (v.trim().length < 2) return setState(() => (suggestions = [], searchErr = null, searching = false));
    setState(() => searching = true);
    _debounce = Timer(const Duration(milliseconds: 300), () async {
      final seq = ++_seq;
      try {
        final r = await widget.api.get('/sender/geo/suggest', {'q': v.trim(), 'lat': '${_near.latitude}', 'lng': '${_near.longitude}', 'session': session});
        if (seq == _seq && mounted) setState(() => (suggestions = (r as Map)['data'] as List, searchErr = null));
      } on ApiError catch (e) {
        if (seq == _seq && mounted) setState(() => (suggestions = [], searchErr = e.message));
      } finally {
        if (seq == _seq && mounted) setState(() => searching = false);
      }
    });
  }

  Future<void> choose(Map s) async {
    focus.unfocus();
    if (s['lat'] != null) {
      _moveTo(Place.fromApi(s));
      return;
    }
    setState(() => resolving = true);
    try {
      final d = ((await widget.api.get('/sender/geo/place', {'id': '${s['id']}', 'session': session})) as Map)['data'] as Map;
      if (mounted) _moveTo(Place.fromApi(d));
    } on ApiError catch (e) {
      if (mounted) toast(context, e.message, error: true);
    } finally {
      if (mounted) setState(() => resolving = false);
    }
  }

  void chooseSaved(Map a) {
    focus.unfocus();
    if (a['lat'] == null) {
      // Adresse enregistrée sans position : reprise telle quelle, sans carte.
      Navigator.pop(
        context,
        Place(title: '${a['label']}', subtitle: [a['address'], if (a['landmark'] != null) a['landmark']].join(', '), commune: '${a['commune']}', lat: 0, lng: 0, notes: a['notes'] as String?),
      );
      return;
    }
    _moveTo(Place(title: '${a['label']}', subtitle: '${a['address']}', commune: '${a['commune']}', lat: asCoord(a['lat'])!, lng: asCoord(a['lng'])!, notes: a['notes'] as String?));
    if (a['notes'] != null) notes.text = '${a['notes']}';
  }

  /// Carte déplacée par l'utilisateur : adresse du centre après un court arrêt.
  void onCamera(MapCamera cam, bool gesture) {
    if (!gesture) return;
    if (focus.hasFocus) focus.unfocus();
    if (searchMode) return;
    _idle?.cancel();
    if (!moving) setState(() => moving = true);
    _idle = Timer(const Duration(milliseconds: 550), () async {
      final c = cam.center, seq = ++_seq;
      setState(() => resolving = true);
      try {
        final d = ((await widget.api.get('/sender/geo/reverse', {'lat': '${c.latitude}', 'lng': '${c.longitude}'})) as Map)['data'] as Map;
        if (seq == _seq && mounted) setState(() => (place = Place.fromApi(d), commune.text = '${d['commune'] ?? ''}'));
      } on ApiError catch (e) {
        if (seq == _seq && mounted) setState(() => (place = Place(title: 'Position sélectionnée', lat: c.latitude, lng: c.longitude), commune.text = '', searchErr = e.message));
      } finally {
        if (seq == _seq && mounted) setState(() => (resolving = false, moving = false));
      }
    });
  }

  void done() {
    final p = place;
    if (p == null) return;
    final com = commune.text.trim();
    if (com.isEmpty) return toast(context, 'Indiquez la commune.', error: true);
    Navigator.pop(context, p.copy(commune: com, notes: notes.text.trim()));
  }

  void doneManual() {
    if (manualLabel.text.trim().isEmpty || commune.text.trim().isEmpty) return toast(context, 'Indiquez l’adresse et la commune.', error: true);
    Navigator.pop(
      context,
      Place(title: manualLabel.text.trim(), commune: commune.text.trim(), lat: place?.lat ?? 0, lng: place?.lng ?? 0, notes: notes.text.trim(), gps: place?.gps ?? false, accuracy: place?.accuracy),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = cfg;
    if (c == null)
      return Scaffold(
        appBar: AppBar(title: Text(widget.title)),
        body: const Center(child: CircularProgressIndicator()),
      );
    if (!c.available) return _manual();
    final listing = searchMode;
    return Scaffold(
      resizeToAvoidBottomInset: true,
      body: Stack(
        children: [
          FlutterMap(
            mapController: map,
            options: MapOptions(
              initialCenter: place != null && place!.lat != 0 ? place!.point : (widget.near ?? abidjan),
              initialZoom: place != null || widget.near != null ? 16.5 : 12,
              minZoom: 6,
              maxZoom: 19,
              cameraConstraint: CameraConstraint.containCenter(bounds: ciBounds),
              backgroundColor: C.disabled,
              onPositionChanged: onCamera,
              interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
            ),
            children: [MapTiles(c), _attr(c)],
          ),
          // Repère central : le lieu est le centre de la carte.
          IgnorePointer(
            child: Center(
              child: AnimatedSlide(
                duration: const Duration(milliseconds: 150),
                offset: Offset(0, moving ? -0.62 : -0.5),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Container(
                      padding: const EdgeInsets.all(6),
                      decoration: BoxDecoration(
                        color: C.plum,
                        shape: BoxShape.circle,
                        border: Border.all(color: Colors.white, width: 3),
                        boxShadow: const [BoxShadow(color: Colors.black38, blurRadius: 6)],
                      ),
                      child: const Icon(Icons.inventory_2_outlined, color: Colors.white, size: 18),
                    ),
                    Container(width: 3, height: 16, color: C.plum),
                  ],
                ),
              ),
            ),
          ),
          SafeArea(
            child: Column(
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(12, 8, 12, 0),
                  child: Material(
                    elevation: 3,
                    borderRadius: BorderRadius.circular(14),
                    child: Row(
                      children: [
                        IconButton(
                          tooltip: 'Retour',
                          icon: const Icon(Icons.arrow_back),
                          onPressed: () {
                            if (!listing) return Navigator.pop(context);
                            focus.unfocus();
                            setState(() {
                              q.clear();
                              suggestions = [];
                              searchMode = false;
                            });
                          },
                        ),
                        Expanded(
                          child: TextField(
                            controller: q,
                            focusNode: focus,
                            textInputAction: TextInputAction.search,
                            onChanged: (v) {
                              if (!searchMode) setState(() => searchMode = true);
                              onQuery(v);
                            },
                            onTap: () => setState(() => searchMode = true),
                            decoration: InputDecoration(
                              hintText: '${widget.title} : rechercher une adresse',
                              border: InputBorder.none,
                              enabledBorder: InputBorder.none,
                              focusedBorder: InputBorder.none,
                              filled: false,
                            ),
                          ),
                        ),
                        if (searching)
                          const Padding(
                            padding: EdgeInsets.all(12),
                            child: SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)),
                          ),
                        if (q.text.isNotEmpty && !searching)
                          IconButton(
                            tooltip: 'Effacer',
                            icon: const Icon(Icons.close),
                            onPressed: () => setState(() {
                              q.clear();
                              suggestions = [];
                            }),
                          ),
                      ],
                    ),
                  ),
                ),
                if (listing) Expanded(child: _list()),
              ],
            ),
          ),
          if (!listing) Positioned(left: 0, right: 0, bottom: 0, child: _sheet()),
        ],
      ),
    );
  }

  Widget _list() => Container(
    margin: const EdgeInsets.fromLTRB(12, 8, 12, 0),
    decoration: BoxDecoration(
      color: C.surface,
      borderRadius: BorderRadius.circular(14),
      boxShadow: const [BoxShadow(color: Colors.black12, blurRadius: 6)],
    ),
    child: ListView(
      padding: EdgeInsets.zero,
      shrinkWrap: true,
      children: [
        ListTile(
          leading: locating ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.my_location, color: C.primary),
          title: const Text('Utiliser ma position actuelle'),
          onTap: locating ? null : myPosition,
        ),
        if (searchErr != null)
          Padding(
            padding: const EdgeInsets.all(12),
            child: Text(searchErr!, style: const TextStyle(color: C.error)),
          ),
        for (final s in suggestions)
          ListTile(
            leading: const Icon(Icons.place_outlined),
            title: Text('${s['title']}', maxLines: 1, overflow: TextOverflow.ellipsis),
            subtitle: (s['subtitle'] ?? '') == '' ? null : Text('${s['subtitle']}', maxLines: 1, overflow: TextOverflow.ellipsis),
            trailing: s['distance_m'] == null ? null : Text(_km(s['distance_m'] as num), style: const TextStyle(color: C.muted, fontSize: 12)),
            onTap: () => choose(s as Map),
          ),
        if (q.text.trim().length >= 2 && !searching && suggestions.isEmpty && searchErr == null)
          const Padding(
            padding: EdgeInsets.all(12),
            child: Text('Aucune adresse trouvée en Côte d’Ivoire. Déplacez la carte pour placer le repère.', style: TextStyle(color: C.muted)),
          ),
        if (q.text.trim().length < 2 && saved.isNotEmpty) ...[
          const Padding(
            padding: EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: Text(
              'Adresses enregistrées',
              style: TextStyle(color: C.muted, fontWeight: FontWeight.w600),
            ),
          ),
          for (final a in saved)
            ListTile(
              leading: Icon(a['is_default'] == true ? Icons.home_outlined : Icons.bookmark_outline),
              title: Text('${a['label']}'),
              subtitle: Text('${a['address']}, ${a['commune']}', maxLines: 1, overflow: TextOverflow.ellipsis),
              onTap: () => chooseSaved(a as Map),
            ),
        ],
      ],
    ),
  );

  Widget _sheet() {
    final p = place;
    return Material(
      elevation: 12,
      color: C.surface,
      borderRadius: const BorderRadius.vertical(top: Radius.circular(20)),
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 10, 16, 12),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text(
                      widget.title,
                      style: const TextStyle(color: C.muted, fontWeight: FontWeight.w600),
                    ),
                  ),
                  TextButton.icon(onPressed: locating ? null : myPosition, icon: const Icon(Icons.my_location, size: 18), label: const Text('Ma position')),
                ],
              ),
              if (resolving || (locating && p == null))
                const Padding(padding: EdgeInsets.symmetric(vertical: 14), child: LinearProgressIndicator(minHeight: 2))
              else if (p == null)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 8),
                  child: Text('Déplacez la carte ou recherchez une adresse.', style: TextStyle(color: C.muted)),
                )
              else ...[
                Text(
                  p.gps ? (p.title.isEmpty ? 'Ma position' : p.title) : p.title,
                  style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800),
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
                if (p.subtitle.isNotEmpty)
                  Text(
                    p.subtitle,
                    style: const TextStyle(color: C.muted),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                  ),
                if (p.gps && p.accuracy != null) Text('Position GPS · précision ${p.accuracy} m', style: const TextStyle(color: C.success, fontSize: 12)),
              ],
              const SizedBox(height: 8),
              if (p != null && (p.commune == null || p.commune!.isEmpty)) Field('Commune', controller: commune, required: true, hint: 'Ex. Cocody'),
              if (widget.notes) Field('Repère pour le livreur (facultatif)', controller: notes, hint: 'Porte, immeuble, face à…'),
              Btn(widget.confirm, onPressed: p == null || resolving ? null : done),
            ],
          ),
        ),
      ),
    );
  }

  /// Cartographie non configurée : saisie simple, position GPS facultative.
  Widget _manual() => Scaffold(
    appBar: AppBar(title: Text(widget.title)),
    body: PageBody(
      bottom: Btn(widget.confirm, onPressed: doneManual),
      children: [
        const Alert('Carte indisponible pour le moment : saisissez l’adresse.', tone: Tone.info),
        Field('Adresse', controller: manualLabel, required: true, hint: 'Quartier, rue, repère'),
        Field('Commune', controller: commune, required: true, hint: 'Ex. Cocody'),
        if (widget.notes) Field('Repère pour le livreur (facultatif)', controller: notes),
        Btn(
          place?.gps == true ? 'Position GPS enregistrée (${place!.accuracy ?? '?'} m)' : 'Ajouter ma position GPS',
          kind: K.o,
          icon: Icons.my_location,
          loading: locating,
          onPressed: () async {
            setState(() => locating = true);
            try {
              final g = await currentPosition();
              setState(() => place = Place(title: manualLabel.text, lat: g.$1, lng: g.$2, gps: true, accuracy: g.$3));
            } catch (e) {
              if (mounted) toast(context, '$e', error: true);
            } finally {
              if (mounted) setState(() => locating = false);
            }
          },
        ),
      ],
    ),
  );
}

String _km(num m) => m < 1000 ? '${m.round()} m' : '${(m / 1000).toStringAsFixed(1).replaceAll('.', ',')} km';

/// Itinéraire routier réel calculé par le serveur (fournisseur cartographique) ; null si indisponible.
class RoadRoute {
  RoadRoute(this.points, this.distanceM, this.durationS);
  final List<LatLng> points;
  final int distanceM, durationS;

  static Future<RoadRoute?> fetch(Api api, LatLng from, LatLng to) async {
    try {
      final d = ((await api.get('/sender/geo/route', {'from_lat': from.latitude, 'from_lng': from.longitude, 'to_lat': to.latitude, 'to_lng': to.longitude})) as Map)['data'] as Map;
      final pts = [for (final p in (d['points'] as List)) LatLng(((p as List)[0] as num).toDouble(), (p[1] as num).toDouble())];
      return pts.length < 2 ? null : RoadRoute(pts, (d['distance_m'] as num).toInt(), (d['duration_s'] as num).toInt());
    } catch (_) {
      return null;
    }
  }

  String get distance => distanceM < 1000 ? '$distanceM m' : '${(distanceM / 1000).toStringAsFixed(distanceM < 10000 ? 1 : 0).replaceAll('.', ',')} km';
  String get duration {
    final m = (durationS / 60).ceil();
    return m < 60 ? '$m min' : '${m ~/ 60} h ${(m % 60).toString().padLeft(2, '0')}';
  }
}
