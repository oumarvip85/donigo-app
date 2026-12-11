import 'package:geolocator/geolocator.dart';

class Fix {
  Fix({this.lat, this.lng, this.accuracy, this.error});
  final double? lat;
  final double? lng;
  final int? accuracy;
  final String? error;
}

/// Position de l'appareil (GPS du téléphone ou géolocalisation du navigateur), messages d'erreur en clair.
class Gps {
  static Future<Fix> current() async {
    try {
      if (!await Geolocator.isLocationServiceEnabled()) {
        return Fix(error: 'Localisation désactivée : activez le GPS de votre téléphone.');
      }
      var perm = await Geolocator.checkPermission();
      if (perm == LocationPermission.denied) {
        perm = await Geolocator.requestPermission();
      }
      if (perm == LocationPermission.denied || perm == LocationPermission.deniedForever) {
        return Fix(error: 'Autorisez l’accès à votre position pour recevoir les demandes proches.');
      }
      final p = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(
          accuracy: LocationAccuracy.high,
          timeLimit: Duration(seconds: 20),
        ),
      );
      return Fix(lat: p.latitude, lng: p.longitude, accuracy: p.accuracy.round());
    } catch (_) {
      return Fix(error: 'Position introuvable : vérifiez le GPS et réessayez.');
    }
  }
}
