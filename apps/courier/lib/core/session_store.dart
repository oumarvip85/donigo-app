import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Session enregistrée sur le téléphone (jeton opaque Sanctum complet « id|secret » + échéance éventuelle).
class StoredSession {
  StoredSession(this.token, {this.expiresAt});
  final String token;
  final DateTime? expiresAt;
}

/// Lecture du coffre impossible (Keystore indisponible, données illisibles) : la session n'est PAS effacée.
class SessionStorageException implements Exception {
  SessionStorageException(this.reason);
  final String reason;
  @override
  String toString() => 'SessionStorageException($reason)';
}

/// Persistance durable et vérifiée de la session (une enveloppe JSON versionnée dans le coffre Android Keystore).
///
/// Cause racine corrigée (déc. 2026) : l'ancien format « id|secret|échéance » était relu avec split('|')[0],
/// soit l'identifiant seul : jeton invalide au premier démarrage à froid, 401, session effacée.
/// - jamais d'effacement automatique sur erreur de lecture (resetOnError: false) ;
/// - écriture relue et comparée avant de déclarer la connexion réussie ;
/// - reprise unique des anciens emplacements (« b_token », « l_token », « d_token » et copie « vault.* »),
///   puis suppression de l'ancienne copie après vérification ;
/// - aucun jeton dans les préférences non chiffrées.
class SessionStore {
  SessionStore(this.app, {FlutterSecureStorage? storage}) : _s = storage ?? const FlutterSecureStorage(aOptions: androidOptions);

  /// Options identiques en lecture et en écriture, stables d'une version à l'autre (mêmes algorithmes que les versions précédentes).
  static const androidOptions = AndroidOptions(resetOnError: false, migrateOnAlgorithmChange: true);

  static const key = 'auth.session.v1';
  static const profileKey = 'auth.profile.v1';

  /// Préfixe historique de l'application : b (Expéditeur), l (Livreur), d (Entreprise).
  final String app;
  final FlutterSecureStorage _s;

  String get _legacyToken => '${app}_token';
  String get _legacyProfile => '${app}_me';

  Future<String?> _readSecure(String k) async {
    Object? last;
    for (var i = 0; i < 3; i++) {
      try {
        return await _s.read(key: k);
      } catch (e) {
        last = e;
        await Future<void>.delayed(Duration(milliseconds: 300 * (i + 1)));
      }
    }
    throw SessionStorageException(last.runtimeType.toString());
  }

  /// Session enregistrée, ou null si aucune (lecture fiable). Lève [SessionStorageException] si le coffre est illisible.
  Future<StoredSession?> read() async {
    final raw = await _readSecure(key);
    if (raw != null) {
      final s = decode(raw);
      if (s == null) throw SessionStorageException('format');
      return s;
    }
    return _migrateLegacy();
  }

  /// Enveloppe v1 → session (null si invalide).
  static StoredSession? decode(String raw) {
    try {
      final m = jsonDecode(raw);
      if (m is! Map || m['token'] is! String || !(m['token'] as String).contains('|')) return null;
      return StoredSession(m['token'] as String, expiresAt: m['expires_at'] is String ? DateTime.tryParse(m['expires_at'] as String) : null);
    } catch (_) {
      return null;
    }
  }

  /// Ancien format « id|secret|échéance » (échéance éventuellement vide) : le jeton est tout ce qui précède le DERNIER « | ».
  static StoredSession? decodeLegacy(String v) {
    final i = v.lastIndexOf('|');
    if (i <= 0) return null;
    final token = v.substring(0, i);
    if (!token.contains('|') || token.endsWith('|') || token.startsWith('|')) return null;
    return StoredSession(token, expiresAt: DateTime.tryParse(v.substring(i + 1)));
  }

  static String encode(StoredSession s) => jsonEncode({'schema': 1, 'token': s.token, 'expires_at': s.expiresAt?.toUtc().toIso8601String(), 'saved_at': DateTime.now().toUtc().toIso8601String()});

  Future<SharedPreferences?> _prefs() async {
    try {
      return await SharedPreferences.getInstance();
    } catch (_) {
      return null;
    }
  }

  Future<StoredSession?> _migrateLegacy() async {
    final p = await _prefs();
    String? v;
    try {
      v = await _s.read(key: _legacyToken);
    } catch (_) {}
    v ??= p?.getString('vault.$_legacyToken');
    final s = v == null ? null : decodeLegacy(v);
    if (s == null) return null;
    await save(s.token, s.expiresAt); // vérifiée ; en cas d'échec, l'ancienne copie est conservée
    String? prof;
    try {
      prof = await _s.read(key: _legacyProfile);
    } catch (_) {}
    prof ??= p?.getString('vault.$_legacyProfile');
    if (prof != null) {
      try {
        await _s.write(key: profileKey, value: prof);
      } catch (_) {}
    }
    await _deleteLegacy();
    debugPrint('auth: migration_completed');
    return s;
  }

  Future<void> _deleteLegacy() async {
    for (final k in [_legacyToken, _legacyProfile]) {
      try {
        await _s.delete(key: k);
      } catch (_) {}
    }
    final p = await _prefs();
    await p?.remove('vault.$_legacyToken');
    await p?.remove('vault.$_legacyProfile');
  }

  /// Écrit puis relit la session : lève [SessionStorageException] si elle n'est pas durablement enregistrée.
  Future<void> save(String token, DateTime? expiresAt) async {
    final raw = encode(StoredSession(token, expiresAt: expiresAt));
    try {
      await _s.write(key: key, value: raw);
    } catch (e) {
      throw SessionStorageException('write:${e.runtimeType}');
    }
    final back = await _readSecure(key);
    if (back != raw) throw SessionStorageException('verify');
  }

  /// Dernier profil connu (affichage hors ligne uniquement, jamais source d'autorité).
  Future<Map<String, dynamic>?> readProfile() async {
    try {
      final v = await _s.read(key: profileKey);
      return v == null ? null : Map<String, dynamic>.from(jsonDecode(v) as Map);
    } catch (_) {
      return null;
    }
  }

  Future<void> saveProfile(Map profile) async {
    try {
      await _s.write(key: profileKey, value: jsonEncode(profile));
    } catch (_) {}
  }

  /// Déconnexion volontaire ou révocation confirmée par le serveur : seules les données d'authentification sont effacées.
  Future<void> clear() async {
    for (final k in [key, profileKey]) {
      try {
        await _s.delete(key: k);
      } catch (_) {}
    }
    await _deleteLegacy();
  }
}
