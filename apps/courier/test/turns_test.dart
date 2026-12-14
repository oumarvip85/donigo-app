import 'package:donigo_livreur/core/turns.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  // tracé en L : 0→3 vers le nord (~330 m), puis 3→6 vers l'est
  final pts = [
    const LatLng(5.3000, -4.0000),
    const LatLng(5.3010, -4.0000),
    const LatLng(5.3020, -4.0000),
    const LatLng(5.3030, -4.0000),
    const LatLng(5.3030, -3.9990),
    const LatLng(5.3030, -3.9980),
    const LatLng(5.3030, -3.9970),
  ];
  final raw = [
    {'lat': 5.3, 'lng': -4.0, 'maneuver': 'DEPART', 'text': 'Prendre la direction nord', 'distance_m': 330},
    {'lat': 5.3030, 'lng': -4.0, 'maneuver': 'TURN_RIGHT', 'text': 'Tourner à droite sur Rue Sunde Feh', 'distance_m': 330},
    {'lat': 5.3030, 'lng': -3.9980, 'maneuver': 'TURN_SLIGHT_LEFT', 'text': 'Légèrement à gauche sur Avenue Odette Kouamé', 'distance_m': 110},
    {'lat': 9.0, 'lng': 9.0, 'maneuver': 'TURN_LEFT', 'text': 'hors tracé', 'distance_m': 1},
  ];

  test('étapes rattachées au tracé, étape hors tracé écartée', () {
    final s = RouteStep.attach(raw, pts);
    expect(s.map((x) => x.index), [0, 3, 5]);
  });

  test('prochain virage, distance le long du tracé et virage suivant', () {
    final s = RouteStep.attach(raw, pts);
    final t = nextTurn(const LatLng(5.3005, -4.0), pts, s)!;
    expect(t.step.maneuver, 'TURN_RIGHT');
    expect(t.distanceM, closeTo(278, 25));
    expect(t.then!.maneuver, 'TURN_SLIGHT_LEFT');
    // après le premier virage : le suivant devient la prochaine manœuvre, plus rien ensuite
    final t2 = nextTurn(const LatLng(5.3030, -3.9995), pts, s)!;
    expect(t2.step.maneuver, 'TURN_SLIGHT_LEFT');
    expect(t2.then, isNull);
    expect(nextTurn(const LatLng(5.3030, -3.9972), pts, s), isNull);
  });

  test('pictogrammes, voie et paliers de distance', () {
    expect(maneuverIcon('TURN_RIGHT'), Icons.turn_right);
    expect(maneuverIcon('ROUNDABOUT_LEFT'), Icons.roundabout_left);
    expect(maneuverIcon('TURN_SLIGHT_LEFT'), Icons.turn_slight_left);
    expect(maneuverIcon('UTURN_LEFT'), Icons.u_turn_left);
    expect(maneuverIcon(''), Icons.straight);
    expect(streetOf('Tourner à droite sur Rue Sunde Feh'), 'Rue Sunde Feh');
    expect(streetOf('Continuer tout droit'), 'Continuer tout droit');
    expect(turnDistance(113), '110 m');
    expect(turnDistance(4), '10 m');
    expect(turnDistance(640), '650 m');
    expect(turnDistance(2340), '2,3 km');
  });

  test('annonces vocales : une à ~250 m, une au virage, jamais répétées', () {
    final s = RouteStep.attach(raw, pts);
    final said = <String>{};
    expect(announcement(NextTurn(s[1], 600, null), said), isNull);
    expect(announcement(NextTurn(s[1], 240, null), said), 'Dans 250 mètres, tourner à droite sur Rue Sunde Feh');
    expect(announcement(NextTurn(s[1], 200, null), said), isNull);
    expect(announcement(NextTurn(s[1], 30, null), said), 'Tourner à droite sur Rue Sunde Feh');
    expect(announcement(NextTurn(s[1], 20, null), said), isNull);
  });
}
