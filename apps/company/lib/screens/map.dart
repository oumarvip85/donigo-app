import 'dart:async';

import 'package:flutter_map/flutter_map.dart';
import 'package:go_router/go_router.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/geo.dart';
import '../core/pro.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../core/vehicles.dart';
import '../router.dart';

/// Carte en direct : positions réelles horodatées des livreurs en service et missions actives géolocalisées (rafraîchie toutes les 15 s).
class FleetMapScreen extends StatefulWidget {
  const FleetMapScreen({super.key});
  @override
  State<FleetMapScreen> createState() => _FleetMapScreenState();
}

class _FleetMapScreenState extends State<FleetMapScreen> {
  final map = MapController();
  GeoConfig? cfg;
  Map? data;
  Object? error;
  Timer? timer;
  bool fitted = false, showMissions = true;

  @override
  void initState() {
    super.initState();
    final api = context.session.api;
    GeoConfig.load(api).then((c) => mounted ? setState(() => cfg = c) : null);
    _load();
    timer = Timer.periodic(const Duration(seconds: 15), (_) => _load());
  }

  @override
  void dispose() {
    timer?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final d = await context.session.api.get(Session.t('/map')) as Map;
      if (!mounted) return;
      setState(() {
        data = d;
        error = null;
      });
      if (!fitted) WidgetsBinding.instance.addPostFrameCallback((_) => _fit());
    } on ApiError catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  List get _couriers => (data?['couriers'] as List?) ?? const [];
  List get _missions => (data?['missions'] as List?) ?? const [];

  List<LatLng> get _points => [
    for (final c in _couriers) LatLng((c['lat'] as num).toDouble(), (c['lng'] as num).toDouble()),
    if (showMissions)
      for (final m in _missions) ...[if (m['o'] != null) _ll(m['o']), if (m['d'] != null) _ll(m['d'])],
  ];

  static LatLng _ll(dynamic p) => LatLng(((p as List)[0] as num).toDouble(), (p[1] as num).toDouble());

  void _fit() {
    if (!mounted || cfg == null) return;
    final pts = _points;
    try {
      if (pts.isEmpty) {
        map.move(abidjan, 11);
      } else if (pts.length == 1) {
        map.move(pts.first, 15);
      } else {
        map.fitCamera(CameraFit.coordinates(coordinates: pts, padding: const EdgeInsets.fromLTRB(48, 120, 48, 200), maxZoom: 16));
      }
      fitted = true;
    } catch (_) {
      // carte pas encore montée : nouvel essai au prochain rafraîchissement
    }
  }

  void _courier(Map c) {
    final s = context.session;
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (d) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Avatar('${c['name']}', online: c['stale'] != true),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('${c['name'] ?? 'Livreur'}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 17)),
                        Text(c['vehicle'] == null ? '' : VehicleCatalog.name(c['vehicle']), style: const TextStyle(color: C.muted)),
                      ],
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 12),
              infoRows([
                (Icons.my_location, 'Position', c['stale'] == true ? 'Ancienne · ${Fmt.time(c['at'])}' : 'À jour · ${Fmt.time(c['at'])}'),
                if (c['accuracy_m'] != null) (Icons.gps_fixed, 'Précision', '± ${c['accuracy_m']} m'),
                (Icons.route, 'Missions en cours', '${c['active_missions'] ?? 0}'),
              ]),
              if (s.can('couriers.read')) ...[
                const SizedBox(height: 12),
                Btn(
                  'Voir la fiche du livreur',
                  icon: Icons.badge_outlined,
                  onPressed: () {
                    Navigator.pop(d);
                    context.push('/livreurs/${c['id']}');
                  },
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Marker _courierMarker(Map c) {
    final stale = c['stale'] == true;
    final n = (c['active_missions'] as num?)?.toInt() ?? 0;
    return Marker(
      point: LatLng((c['lat'] as num).toDouble(), (c['lng'] as num).toDouble()),
      width: 46,
      height: 46,
      child: Semantics(
        button: true,
        label: 'Livreur ${c['name'] ?? ''}${stale ? ', position ancienne' : ''}',
        child: GestureDetector(
          onTap: () => _courier(c),
          child: Badge(
            isLabelVisible: n > 0,
            label: Text('$n'),
            backgroundColor: C.primary,
            offset: const Offset(-2, 2),
            child: Container(
              width: 42,
              height: 42,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: Colors.white,
                shape: BoxShape.circle,
                border: Border.all(color: stale ? C.muted : C.success, width: 3),
                boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 6)],
              ),
              child: VehicleImage(c['vehicle'] as String?, size: 28),
            ),
          ),
        ),
      ),
    );
  }

  Marker _missionMarker(Map m, LatLng p, bool pickup) => Marker(
    point: p,
    width: 28,
    height: 28,
    child: Semantics(
      button: true,
      label: '${pickup ? 'Collecte' : 'Livraison'} ${m['reference']}',
      child: GestureDetector(
        onTap: () => context.push('/missions/${m['id']}'),
        child: Container(
          decoration: BoxDecoration(
            color: pickup ? C.primary : C.success, // livraison en vert (distincte de la collecte)
            shape: BoxShape.circle,
            border: Border.all(color: Colors.white, width: 2.5),
            boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 4)],
          ),
          child: Icon(pickup ? Icons.inventory_2 : Icons.flag, size: 12, color: Colors.white),
        ),
      ),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final c = cfg;
    final online = _couriers.where((x) => x['stale'] != true).length;
    final located = _missions.where((m) => m['o'] != null || m['d'] != null).length;
    return Scaffold(
      body: Stack(
        children: [
          if (c == null)
            const Center(child: CircularProgressIndicator(color: C.primary))
          else
            FlutterMap(
              mapController: map,
              options: MapOptions(
                initialCenter: abidjan,
                initialZoom: 11,
                minZoom: 6,
                maxZoom: 19,
                cameraConstraint: CameraConstraint.containCenter(bounds: ciBounds),
                interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
                onMapReady: () {
                  if (data != null && !fitted) _fit();
                },
              ),
              children: [
                MapTiles(c),
                if (showMissions)
                  PolylineLayer(
                    polylines: [
                      for (final m in _missions)
                        if (m['o'] != null && m['d'] != null)
                          Polyline(
                            points: [_ll(m['o']), _ll(m['d'])],
                            color: C.primary.withValues(alpha: .45),
                            strokeWidth: 3,
                            pattern: StrokePattern.dashed(segments: const [8, 6]),
                          ),
                    ],
                  ),
                MarkerLayer(
                  markers: [
                    if (showMissions)
                      for (final m in _missions) ...[if (m['o'] != null) _missionMarker(m, _ll(m['o']), true), if (m['d'] != null) _missionMarker(m, _ll(m['d']), false)],
                    for (final x in _couriers) _courierMarker(x),
                  ],
                ),
                SafeArea(
                  child: Padding(
                    padding: const EdgeInsets.only(top: 72, left: 8),
                    child: mapAttribution(c, alignment: Alignment.topLeft),
                  ),
                ),
              ],
            ),
          SafeArea(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Row(
                children: [
                  _round(Icons.arrow_back, 'Retour', () => back(context, '/accueil')),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                      decoration: BoxDecoration(
                        color: C.surface,
                        borderRadius: BorderRadius.circular(14),
                        boxShadow: const [BoxShadow(color: Color(0x22000000), blurRadius: 10)],
                      ),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Text('Carte en direct', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                          Text(data == null ? 'Chargement…' : 'Mis à jour à ${Fmt.time(data!['synced_at'])}', style: const TextStyle(color: C.muted, fontSize: 12)),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(width: 10),
                  _round(Icons.center_focus_strong, 'Recadrer', _fit),
                ],
              ),
            ),
          ),
          Positioned(
            left: 12,
            right: 12,
            bottom: 12,
            child: SafeArea(
              top: false,
              child: Container(
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(
                  color: C.surface,
                  borderRadius: BorderRadius.circular(18),
                  boxShadow: const [BoxShadow(color: Color(0x22000000), blurRadius: 14)],
                ),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    if (error != null)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 10),
                        child: Alert('$error', tone: Tone.warn),
                      ),
                    Row(children: [_stat(C.success, '$online', 'en service'), _stat(C.muted, '${_couriers.length - online}', 'position ancienne'), _stat(C.primary, '$located', 'missions')]),
                    const SizedBox(height: 8),
                    Row(
                      children: [
                        const Expanded(child: Text('Afficher les missions (collecte, livraison)', style: TextStyle(fontSize: 13))),
                        Switch(value: showMissions, onChanged: (v) => setState(() => showMissions = v)),
                      ],
                    ),
                    if (data != null && _couriers.isEmpty)
                      const Text('Aucun livreur en service avec une position récente. Les livreurs apparaissent ici quand ils sont en ligne.', style: TextStyle(color: C.muted, fontSize: 12)),
                    if (data != null && _couriers.isNotEmpty) Text('Position ancienne : plus de ${data!['stale_minutes']} min sans signal.', style: const TextStyle(color: C.muted, fontSize: 12)),
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _stat(Color color, String n, String label) => Expanded(
    child: Row(
      children: [
        Container(
          width: 10,
          height: 10,
          decoration: BoxDecoration(color: color, shape: BoxShape.circle),
        ),
        const SizedBox(width: 6),
        Flexible(
          child: Text.rich(
            TextSpan(
              children: [
                TextSpan(
                  text: '$n ',
                  style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16),
                ),
                TextSpan(
                  text: label,
                  style: const TextStyle(color: C.muted, fontSize: 12),
                ),
              ],
            ),
          ),
        ),
      ],
    ),
  );

  Widget _round(IconData icon, String tip, VoidCallback onTap) => Material(
    color: C.surface,
    shape: const CircleBorder(),
    elevation: 3,
    child: IconButton(
      tooltip: tip,
      icon: Icon(icon, color: C.text),
      onPressed: onTap,
    ),
  );
}
