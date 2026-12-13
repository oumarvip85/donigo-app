import 'package:donigo_livreur/screens/missions.dart';
import 'package:donigo_livreur/screens/navigate.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:latlong2/latlong.dart';

void main() {
  test('itinéraire : collecte seule avant le colis, livraison seule après', () {
    for (final s in ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP']) {
      expect(routeOpen(s, true), isTrue, reason: s);
      expect(routeOpen(s, false), isFalse, reason: s);
    }
    for (final s in ['COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'FAILED_ATTEMPT']) {
      expect(routeOpen(s, true), isFalse, reason: s);
      expect(routeOpen(s, false), isTrue, reason: s);
    }
    expect(routeOpen('DELIVERED', true) || routeOpen('DELIVERED', false), isFalse);
  });

  test('cap de navigation : direction du tracé devant le livreur, sinon destination', () {
    const me = LatLng(5.3600, -4.0000);
    // tracé vers le nord puis l'est : au départ, on regarde le nord
    final route = [me, const LatLng(5.3605, -4.0000), const LatLng(5.3610, -4.0000), const LatLng(5.3610, -3.9990)];
    expect(navBearing(me, route, const LatLng(5.3610, -3.9990)), closeTo(0, 3));
    // sans tracé : plein est vers la destination
    expect(navBearing(me, null, const LatLng(5.3600, -3.9900)), closeTo(90, 1));
    // destination au sud-ouest
    expect(navBearing(me, null, const LatLng(5.3500, -4.0100)), inInclusiveRange(220, 230));
  });

  test('« Suivre l’itinéraire » : Google Maps en guidage pas à pas, puis itinéraire Maps', () {
    final l = navigationLinks(5.3456, -4.0123);
    expect(l.first.toString(), 'google.navigation:q=5.3456,-4.0123&mode=d');
    expect(l[1].host, 'www.google.com');
    expect(l[1].path, '/maps/dir/');
    expect(l[1].queryParameters, {'api': '1', 'destination': '5.3456,-4.0123', 'travelmode': 'driving', 'dir_action': 'navigate'});
  });

  test('tracé restant : la partie déjà parcourue disparaît', () {
    final route = [const LatLng(5.3600, -4.0), const LatLng(5.3610, -4.0), const LatLng(5.3620, -4.0), const LatLng(5.3630, -4.0)];
    expect(remainingRoute(const LatLng(5.36101, -4.00001), route), route.sublist(1));
    expect(remainingRoute(const LatLng(5.3590, -4.0), route), route);
    expect(remainingRoute(const LatLng(5.3640, -4.0), route).length, 2);
  });
}
