import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

/// Manœuvre de l'itinéraire (virage, rond-point…) telle que fournie par le serveur, rattachée au tracé.
class RouteStep {
  const RouteStep(this.at, this.maneuver, this.text, this.index);
  final LatLng at;
  final String maneuver, text;

  /// Index du point du tracé le plus proche du point de manœuvre.
  final int index;

  /// Étapes du serveur rattachées au tracé, dans l'ordre (recherche vers l'avant : un tracé peut repasser au même endroit).
  static List<RouteStep> attach(List raw, List<LatLng> pts) {
    const d = Distance();
    final out = <RouteStep>[];
    var from = 0;
    for (final s in raw) {
      if (s is! Map || s['lat'] is! num || s['lng'] is! num) continue;
      final at = LatLng((s['lat'] as num).toDouble(), (s['lng'] as num).toDouble());
      var best = from;
      var bestD = double.infinity;
      for (var i = from; i < pts.length; i++) {
        final x = d.as(LengthUnit.Meter, at, pts[i]);
        if (x < bestD) (bestD, best) = (x, i);
      }
      if (bestD > 80) continue; // manœuvre hors du tracé reçu : ignorée plutôt que mal placée
      out.add(RouteStep(at, '${s['maneuver'] ?? ''}', '${s['text'] ?? ''}', best));
      from = best;
    }
    return out;
  }
}

/// Prochaine manœuvre vue depuis la position du livreur.
class NextTurn {
  const NextTurn(this.step, this.distanceM, this.then);
  final RouteStep step;
  final double distanceM;
  final RouteStep? then;
}

/// Point du tracé le plus proche de la position.
int nearestIndex(LatLng me, List<LatLng> pts) {
  const d = Distance();
  var best = 0;
  var bestD = double.infinity;
  for (var i = 0; i < pts.length; i++) {
    final x = d.as(LengthUnit.Meter, me, pts[i]);
    if (x < bestD) (bestD, best) = (x, i);
  }
  return best;
}

/// Longueur du tracé entre la position et l'index [to] (position → point le plus proche → … → to).
double alongRoute(LatLng me, List<LatLng> pts, int from, int to) {
  const d = Distance();
  if (pts.isEmpty) return 0;
  from = from.clamp(0, pts.length - 1);
  // déjà engagé sur le segment suivant : on compte depuis la position jusqu'à son extrémité
  if (from + 1 < pts.length && from < to && d.as(LengthUnit.Meter, me, pts[from + 1]) < d.as(LengthUnit.Meter, pts[from], pts[from + 1])) from++;
  var m = d.as(LengthUnit.Meter, me, pts[from]);
  for (var i = from; i < to && i + 1 < pts.length; i++) {
    m += d.as(LengthUnit.Meter, pts[i], pts[i + 1]);
  }
  return m;
}

/// Prochaine manœuvre devant le livreur (l'étape de départ est ignorée) ; null s'il n'y en a plus avant l'arrivée.
NextTurn? nextTurn(LatLng me, List<LatLng> pts, List<RouteStep> steps) {
  if (pts.length < 2 || steps.isEmpty) return null;
  final here = nearestIndex(me, pts);
  for (var k = 0; k < steps.length; k++) {
    final s = steps[k];
    if (s.maneuver == 'DEPART' || (k == 0 && s.index == 0)) continue;
    if (s.index > here) return NextTurn(s, alongRoute(me, pts, here, s.index), k + 1 < steps.length ? steps[k + 1] : null);
  }
  return null;
}

/// Pictogramme de manœuvre (codes Google Routes, Directions et Mapbox normalisés par le serveur).
IconData maneuverIcon(String m) {
  final x = m.toUpperCase();
  final left = x.contains('LEFT');
  if (x.contains('ROUNDABOUT') || x.contains('ROTARY')) return left ? Icons.roundabout_left : Icons.roundabout_right;
  if (x.contains('UTURN') || x.contains('U_TURN')) return left ? Icons.u_turn_left : Icons.u_turn_right;
  if (x.contains('SHARP')) return left ? Icons.turn_sharp_left : Icons.turn_sharp_right;
  if (x.contains('SLIGHT')) return left ? Icons.turn_slight_left : Icons.turn_slight_right;
  if (x.contains('FORK')) return left ? Icons.fork_left : Icons.fork_right;
  if (x.contains('RAMP') || x.contains('OFF_RAMP') || x.contains('ON_RAMP')) return left ? Icons.ramp_left : Icons.ramp_right;
  if (x.contains('MERGE')) return Icons.merge;
  if (x.contains('ARRIVE')) return Icons.flag;
  if (x.contains('LEFT')) return Icons.turn_left;
  if (x.contains('RIGHT')) return Icons.turn_right;
  return Icons.straight;
}

/// Consigne courte sans pictogramme textuel : « Tourner à droite sur Rue X » → nom de voie si présent, sinon la consigne.
String streetOf(String text) {
  final m = RegExp(r'\b(?:sur|vers|dans|en direction de)\s+(.+)$', caseSensitive: false).firstMatch(text);
  return (m?.group(1) ?? text).trim();
}

/// Distance au virage façon GPS : par paliers de 10 m sous 300 m, puis en km.
String turnDistance(double m) {
  if (m < 300) return '${((m / 10).round() * 10).clamp(10, 300)} m';
  if (m < 1000) return '${(m / 50).round() * 50} m';
  return '${(m / 1000).toStringAsFixed(1).replaceAll('.', ',')} km';
}

/// Phrase vocale pour un virage à [m] mètres (null si aucune annonce n'est due à cette distance).
/// Annonces : une à ~250 m, une à ~40 m ; [said] mémorise ce qui a déjà été dit pour l'étape.
String? announcement(NextTurn t, Set<String> said) {
  final key = '${t.step.index}';
  final text = t.step.text.isEmpty ? 'Continuez' : t.step.text;
  if (t.distanceM <= 45 && said.add('$key:near')) {
    said.add('$key:far');
    return text;
  }
  if (t.distanceM <= 260 && t.distanceM > 45 && said.add('$key:far')) {
    return 'Dans ${((t.distanceM / 50).round() * 50).clamp(50, 300)} mètres, ${text[0].toLowerCase()}${text.substring(1)}';
  }
  return null;
}
