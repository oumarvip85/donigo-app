import 'package:donigo_livreur/screens/missions.dart';
import 'package:flutter_test/flutter_test.dart';

/// « Je suis en route » / « Suivre l'itinéraire » : guidage dans Google Maps (application normale), repli navigateur.
void main() {
  test('Google Maps en guidage pas à pas puis itinéraire web', () {
    final l = navigationLinks(5.3456, -4.0123);
    expect(l.first.toString(), 'google.navigation:q=5.3456,-4.0123&mode=d');
    expect(l[1].host, 'www.google.com');
    expect(l[1].queryParameters['destination'], '5.3456,-4.0123');
    expect(l[1].queryParameters['dir_action'], 'navigate');
  });
}
