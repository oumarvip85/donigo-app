import 'package:donigo_livreur/core/geo.dart';
import 'package:flutter_test/flutter_test.dart';

/// « Suivre l'itinéraire » : les coordonnées DECIMAL arrivent parfois en chaîne (« 5.345600 ») ; elles doivent être lues.
void main() {
  test('coordonnée numérique, chaîne décimale, vide', () {
    expect(asCoord(5.3456), 5.3456);
    expect(asCoord(5), 5.0);
    expect(asCoord('5.345600'), 5.3456);
    expect(asCoord('-4.012300'), -4.0123);
    expect(asCoord(null), isNull);
    expect(asCoord(''), isNull);
    expect(asCoord('abc'), isNull);
  });
}
