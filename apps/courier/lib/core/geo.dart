import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:http/http.dart' as http;
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import 'api.dart';
import 'theme.dart';
import 'turns.dart';

/// Identité de l'application Android, exigée par Google pour une clé restreinte au package (tuiles de carte).
const _androidPackage = 'ci.donigo.livreur';
const _androidCert = '2CF5C36597B77959D8879ADD9696A350DF9003CA';

/// Emprise de la Côte d'Ivoire : la carte ne sort pas de cette zone.
final ciBounds = LatLngBounds(const LatLng(4.2, -8.7), const LatLng(10.8, -2.4));
const abidjan = LatLng(5.3236, -4.0237);

/// Coordonnée JSON tolérante : nombre ou chaîne décimale (« 5.345600 », valeur DECIMAL MySQL).
double? asCoord(Object? v) => v is num ? v.toDouble() : (v is String ? double.tryParse(v) : null);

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
      final d = ((await api.get('/courier/geo/config', {'platform': kIsWeb ? 'web' : (defaultTargetPlatform == TargetPlatform.iOS ? 'ios' : 'android')})) as Map)['data'] as Map;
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
  const MapTiles(this.cfg, {super.key, this.plain = false});
  final GeoConfig cfg;

  /// Sans teinte de marque (navigation : lisibilité des rues comme dans un GPS).
  final bool plain;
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
        tileBuilder: widget.plain ? null : _tinted,
      );
    }
    if (!failed && c.provider == 'mapbox' && c.key != null) {
      return TileLayer(
        urlTemplate: 'https://api.mapbox.com/styles/v1/mapbox/streets-v12/tiles/512/{z}/{x}/{y}@2x?access_token={k}',
        additionalOptions: {'k': c.key!},
        tileDimension: 512,
        zoomOffset: -1,
        userAgentPackageName: _androidPackage,
        tileBuilder: widget.plain ? null : _tinted,
      );
    }
    return TileLayer(urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', userAgentPackageName: _androidPackage, maxNativeZoom: 19, tileBuilder: widget.plain ? null : _tinted);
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

Widget mapAttribution(GeoConfig c) => _attr(c);

/// Itinéraire routier réel calculé par le serveur (fournisseur cartographique) ; null si indisponible.
class RoadRoute {
  RoadRoute(this.points, this.distanceM, this.durationS, [this.steps = const []]);
  final List<LatLng> points;
  final int distanceM, durationS;

  /// Virages du fournisseur rattachés au tracé (bandeau de guidage et annonces vocales).
  final List<RouteStep> steps;

  static Future<RoadRoute?> fetch(Api api, String base, LatLng from, LatLng to) async {
    try {
      final d = ((await api.get('$base/geo/route', {'from_lat': from.latitude, 'from_lng': from.longitude, 'to_lat': to.latitude, 'to_lng': to.longitude})) as Map)['data'] as Map;
      final pts = [for (final p in (d['points'] as List)) LatLng(((p as List)[0] as num).toDouble(), (p[1] as num).toDouble())];
      return pts.length < 2 ? null : RoadRoute(pts, (d['distance_m'] as num).toInt(), (d['duration_s'] as num).toInt(), RouteStep.attach(d['steps'] as List? ?? const [], pts));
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
