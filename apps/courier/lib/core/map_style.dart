/// Style DoniGo du fond de carte Google (affichage seul : position, itinéraire et carte inchangés).
/// Rues neutres, eau et grands axes légèrement teintés prune, commerces masqués pour faire ressortir la moto et le tracé.
const donigoMapStyle = '''
[
  {"featureType":"poi.business","stylers":[{"visibility":"off"}]},
  {"featureType":"poi","elementType":"labels.icon","stylers":[{"saturation":-70},{"lightness":15}]},
  {"featureType":"poi","elementType":"labels.text.fill","stylers":[{"color":"#7A6875"}]},
  {"featureType":"poi.park","elementType":"geometry","stylers":[{"color":"#E4EEE2"}]},
  {"featureType":"landscape","elementType":"geometry","stylers":[{"color":"#F6F3F5"}]},
  {"featureType":"water","elementType":"geometry","stylers":[{"color":"#D9C6D4"}]},
  {"featureType":"road","elementType":"geometry.fill","stylers":[{"color":"#FFFFFF"}]},
  {"featureType":"road","elementType":"geometry.stroke","stylers":[{"color":"#E2DAE0"}]},
  {"featureType":"road.highway","elementType":"geometry.fill","stylers":[{"color":"#EBD8E5"}]},
  {"featureType":"road.highway","elementType":"geometry.stroke","stylers":[{"color":"#CBA9C1"}]},
  {"featureType":"transit","stylers":[{"visibility":"off"}]},
  {"elementType":"labels.text.fill","stylers":[{"color":"#5C4757"}]},
  {"elementType":"labels.text.stroke","stylers":[{"color":"#FFFFFF"}]},
  {"featureType":"administrative.locality","elementType":"labels.text.fill","stylers":[{"color":"#4A1640"}]},
  {"featureType":"administrative.neighborhood","elementType":"labels.text.fill","stylers":[{"color":"#6A3A60"}]}
]
''';
