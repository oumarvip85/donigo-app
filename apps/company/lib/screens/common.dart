import 'dart:typed_data';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// Carte de mission réutilisée (accueil, liste, fiche livreur).
class MissionTile extends StatelessWidget {
  const MissionTile(this.m, {super.key, this.onReturn});
  final Map m;
  final VoidCallback? onReturn;

  @override
  Widget build(BuildContext context) => ProCard(
    padding: const EdgeInsets.all(14),
    onTap: () async {
      await context.push('/missions/${m['id']}');
      onReturn?.call();
    },
    children: [
      Row(
        children: [
          Expanded(
            child: Text('${m['reference']}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
          ),
          Pill('${m['status_label']}', tone: shipmentTone('${m['status']}')),
        ],
      ),
      const SizedBox(height: 10),
      RouteStops(from: '${m['origin'] ?? '—'}', to: '${m['destination'] ?? '—'}', dense: true),
      const SizedBox(height: 10),
      const Divider(height: 1),
      const SizedBox(height: 10),
      Row(
        children: [
          if (m['courier'] != null) ...[
            Avatar('${m['courier']}', size: 28),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                '${m['courier']}',
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontWeight: FontWeight.w600),
              ),
            ),
          ] else ...[
            const Icon(Icons.person_off_outlined, size: 20, color: C.warn),
            const SizedBox(width: 6),
            const Expanded(
              child: Text(
                'Non attribuée',
                style: TextStyle(color: C.warn, fontWeight: FontWeight.w700),
              ),
            ),
          ],
          if (m['price_xof'] != null) Text(Fmt.xof(m['price_xof']), style: const TextStyle(fontWeight: FontWeight.w800)),
        ],
      ),
      if (m['due_at'] != null || m['incident_open'] == true || (m['cod_xof'] ?? 0) > 0) ...[
        const SizedBox(height: 8),
        Wrap(
          spacing: 8,
          runSpacing: 6,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            if (m['due_at'] != null)
              Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Icon(Icons.schedule, size: 15, color: m['late'] == true ? C.error : C.muted),
                  const SizedBox(width: 4),
                  Text(
                    '${m['late'] == true ? 'En retard · ' : ''}${Fmt.dt(m['due_at'])}',
                    style: TextStyle(color: m['late'] == true ? C.error : C.muted, fontSize: 13, fontWeight: m['late'] == true ? FontWeight.w700 : FontWeight.w400),
                  ),
                ],
              ),
            if ((m['cod_xof'] ?? 0) > 0) Pill('COD ${Fmt.xof(m['cod_xof'])}', tone: Tone.info),
            if (m['incident_open'] == true) const Pill('Incident', tone: Tone.warn),
          ],
        ),
      ],
    ],
  );
}

/// « Nom · téléphone » sans séparateur orphelin.
String joinDot(List<dynamic> parts) => parts.where((x) => x != null && '$x'.trim().isNotEmpty).join(' · ');

const paymentStatus = {'paid': 'Payé', 'awaiting': 'En attente de paiement', 'none': 'Aucun paiement', 'prepaid': 'Prépayé', 'refunded': 'Remboursé'};

const vehicles = {'foot': 'À pied', 'bike': 'Vélo', 'moto': 'Moto', 'car': 'Voiture', 'van': 'Camionnette'};

const vehicleIcons = {'foot': Icons.directions_walk, 'bike': Icons.pedal_bike, 'moto': Icons.two_wheeler, 'car': Icons.directions_car, 'van': Icons.local_shipping};

/// Fichier protégé (preuve, pièce jointe) chargé avec le jeton : vignette, agrandissement au toucher.
/// Un fichier qui n'est pas une image s'affiche comme une tuile « document ».
class AuthImage extends StatefulWidget {
  const AuthImage(this.path, {super.key, this.caption, this.size = 104});
  final String path;
  final String? caption;
  final double size;
  @override
  State<AuthImage> createState() => _AuthImageState();
}

class _AuthImageState extends State<AuthImage> {
  static final _cache = <String, Uint8List>{};
  Uint8List? bytes;
  bool failed = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final hit = _cache[widget.path];
    if (hit != null) {
      bytes = hit;
      return;
    }
    try {
      final b = await context.session.api.bytes(widget.path);
      if (_cache.length > 40) _cache.clear();
      _cache[widget.path] = b;
      if (mounted) setState(() => bytes = b);
    } catch (_) {
      if (mounted) setState(() => failed = true);
    }
  }

  void _open() => showDialog<void>(
    context: context,
    builder: (d) => Dialog(
      backgroundColor: Colors.black,
      insetPadding: const EdgeInsets.all(12),
      child: Stack(
        children: [
          InteractiveViewer(maxScale: 5, child: Center(child: Image.memory(bytes!))),
          Positioned(
            right: 4,
            top: 4,
            child: IconButton(
              tooltip: 'Fermer',
              icon: const Icon(Icons.close, color: Colors.white),
              onPressed: () => Navigator.pop(d),
            ),
          ),
        ],
      ),
    ),
  );

  Widget _box(Widget child, {VoidCallback? onTap}) => Semantics(
    button: onTap != null,
    label: widget.caption,
    child: InkWell(
      borderRadius: BorderRadius.circular(12),
      onTap: onTap,
      child: Container(
        width: widget.size,
        height: widget.size,
        clipBehavior: Clip.antiAlias,
        decoration: BoxDecoration(
          color: C.bg,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: C.border),
        ),
        child: child,
      ),
    ),
  );

  Widget _file(IconData icon, String text) => Padding(
    padding: const EdgeInsets.all(8),
    child: Column(
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        Icon(icon, color: C.muted),
        const SizedBox(height: 4),
        Text(
          text,
          maxLines: 2,
          overflow: TextOverflow.ellipsis,
          textAlign: TextAlign.center,
          style: const TextStyle(fontSize: 11, color: C.muted),
        ),
      ],
    ),
  );

  @override
  Widget build(BuildContext context) {
    final cap = widget.caption;
    final Widget tile;
    if (failed) {
      tile = _box(
        _file(Icons.broken_image_outlined, 'Indisponible'),
        onTap: () {
          setState(() => failed = false);
          _load();
        },
      );
    } else if (bytes == null) {
      tile = _box(
        const Center(
          child: SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2, color: C.primary)),
        ),
      );
    } else {
      tile = _box(
        Image.memory(bytes!, fit: BoxFit.cover, gaplessPlayback: true, errorBuilder: (_, _, _) => _file(Icons.description_outlined, cap ?? 'Document')),
        onTap: _open,
      );
    }
    if (cap == null) return tile;
    return SizedBox(
      width: widget.size,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          tile,
          const SizedBox(height: 4),
          Text(
            cap,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(fontSize: 12, color: C.muted),
          ),
        ],
      ),
    );
  }
}

/// Barre d'actions collée en bas d'écran.
class BottomActions extends StatelessWidget {
  const BottomActions(this.children, {super.key});
  final List<Widget> children;
  @override
  Widget build(BuildContext context) => SafeArea(
    top: false,
    child: Container(
      decoration: const BoxDecoration(
        color: C.surface,
        border: Border(top: BorderSide(color: C.border)),
      ),
      padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
      child: Row(
        children: [
          for (var i = 0; i < children.length; i++) ...[if (i > 0) const SizedBox(width: 10), Expanded(child: children[i])],
        ],
      ),
    ),
  );
}
