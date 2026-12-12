import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Stockage de la session sur le téléphone, conçu pour ne jamais perdre la connexion.
/// Coffre chiffré du système (Keystore) SANS effacement automatique en cas d'erreur de lecture
/// (option par défaut du paquet, cause de déconnexions spontanées), doublé d'une copie dans le stockage
/// privé de l'application (inaccessible aux autres applications, exclu des sauvegardes).
class Vault {
  static const _secure = FlutterSecureStorage(aOptions: AndroidOptions(resetOnError: false));
  static const _p = 'vault.';

  Future<String?> read(String key) async {
    for (var i = 0; i < 3; i++) {
      try {
        final v = await _secure.read(key: key);
        if (v != null) return v;
        break;
      } catch (_) {
        // Keystore momentanément indisponible (appareil verrouillé, démarrage) : nouvel essai
        await Future<void>.delayed(const Duration(milliseconds: 300));
      }
    }
    try {
      final v = (await SharedPreferences.getInstance()).getString('$_p$key');
      if (v != null) {
        try {
          await _secure.write(key: key, value: v);
        } catch (_) {}
      }
      return v;
    } catch (_) {
      return null;
    }
  }

  Future<void> write(String key, String value) async {
    try {
      await _secure.write(key: key, value: value);
    } catch (e) {
      debugPrint('Vault: $e');
    }
    try {
      await (await SharedPreferences.getInstance()).setString('$_p$key', value);
    } catch (_) {}
  }

  Future<void> delete(String key) async {
    try {
      await _secure.delete(key: key);
    } catch (_) {}
    try {
      await (await SharedPreferences.getInstance()).remove('$_p$key');
    } catch (_) {}
  }
}
