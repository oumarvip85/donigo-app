import 'dart:async';
import 'dart:convert';
import 'dart:math';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;

/// Erreur serveur normalisée ({ error: { code, message, fields } }).
class ApiError implements Exception {
  ApiError(this.status, this.code, this.message, [this.fields = const {}]);
  final int status;
  final String code;
  final String message;
  final Map<String, String> fields;

  String? field(String k) => fields[k];
  @override
  String toString() => message;
}

/// Codes de l'API signifiant que la session n'est plus valable côté serveur.
const sessionEndCodes = {'unauthenticated', 'session_expired', 'session_revoked'};

bool sessionEnded(Object? body) {
  if (body is! Map) return false;
  final e = body['error'];
  return e is Map && sessionEndCodes.contains(e['code']);
}

class UploadFile {
  UploadFile(this.field, this.name, this.bytes);
  final String field;
  final String name;
  final Uint8List bytes;
}

/// Client typé de l'API livreur : jeton porteur de session (renouvelé côté serveur), clé d'idempotence sur chaque écriture, déconnexion sur 401.
class Api {
  Api({String? base, http.Client? client})
    : base = base ?? (kIsWeb ? Uri.base.origin : const String.fromEnvironment('API_BASE', defaultValue: 'https://donigo.prix2gros.fr')),
      _http = client ?? http.Client();

  final String base;
  final http.Client _http;
  String? token;
  DateTime? expiresAt;
  void Function()? onUnauthorized;
  void Function(String token, DateTime? exp)? onToken;

  /// Numéro de version de l'application (version code Android, fourni à la compilation) : envoyé au serveur
  /// pour le contrôle de version minimale. 0 = inconnu (compilation de développement).
  static int appBuild = int.tryParse(const String.fromEnvironment('APP_VERSION')) ?? 0;

  /// Maintenance ou mise à jour obligatoire signalée par le serveur (la configuration est relue pour afficher l'écran).
  static void Function(String code)? onGate;

  /// Connexion ou fin de session : la configuration des applications est recalculée pour le compte.
  static void Function()? onSession;

  static final _rnd = Random.secure();
  static String idemKey() => List.generate(16, (_) => _rnd.nextInt(256).toRadixString(16).padLeft(2, '0')).join();

  Uri _u(String path, [Map<String, dynamic>? q]) {
    final qp = <String, String>{};
    q?.forEach((k, v) {
      if (v != null && '$v'.isNotEmpty) qp[k] = '$v';
    });
    return Uri.parse('$base/api/v1$path').replace(queryParameters: qp.isEmpty ? null : qp);
  }

  Map<String, String> _headers({bool json = true, String? idem}) => {
    'Accept': 'application/json',
    'X-App-Build': ?(appBuild > 0 ? '$appBuild' : null),
    if (json) 'Content-Type': 'application/json',
    'Authorization': ?(token == null ? null : 'Bearer $token'),
    'Idempotency-Key': ?idem,
  };

  void setToken(Map? t) {
    if (t == null) return;
    final was = token;
    token = t['value'] as String?;
    if (was == null && token != null) onSession?.call();
    expiresAt = t['expires_at'] != null ? DateTime.tryParse('${t['expires_at']}') : null;
    if (token != null) onToken?.call(token!, expiresAt);
  }

  dynamic _decode(http.Response r) {
    final ct = r.headers['content-type'] ?? '';
    final body = ct.contains('json') && r.body.isNotEmpty ? jsonDecode(utf8.decode(r.bodyBytes)) : null;
    if (r.statusCode >= 200 && r.statusCode < 300) return body;
    final e = body is Map ? body['error'] as Map? : null;
    final fields = <String, String>{};
    final f = e?['fields'];
    if (f is Map) {
      f.forEach((k, v) => fields['$k'] = v is List && v.isNotEmpty ? '${v.first}' : '$v');
    }
    // Fin de session UNIQUEMENT si le serveur DoniGo le confirme (jeton inconnu, révoqué ou expiré) ;
    // un 401 sans réponse JSON de l'API (proxy, portail Wi-Fi) ne déconnecte pas.
    if (r.statusCode == 401 && token != null && sessionEnded(body)) {
      token = null;
      onUnauthorized?.call();
      onSession?.call();
    }
    final code = '${e?['code'] ?? ''}';
    if (code == 'maintenance' || code == 'update_required') onGate?.call(code);
    throw ApiError(r.statusCode, '${e?['code'] ?? 'http_${r.statusCode}'}', '${e?['message'] ?? (r.statusCode >= 500 ? 'Erreur serveur. Réessayez.' : 'Requête refusée.')}', fields);
  }

  Future<http.Response> _send(Future<http.Response> Function() f) async {
    try {
      return await f().timeout(const Duration(seconds: 30));
    } on TimeoutException {
      throw ApiError(0, 'timeout', 'Le serveur ne répond pas. Vérifiez votre connexion et réessayez.');
    } on ApiError {
      rethrow;
    } catch (_) {
      throw ApiError(0, 'offline', 'Connexion impossible. Vérifiez votre réseau et réessayez.');
    }
  }

  /// Fichier binaire (photo de preuve, pièce jointe) : octets bruts ; erreurs au format API.
  Future<Uint8List> bytes(String path) async {
    final r = await _send(() => _http.get(_u(path), headers: _headers(json: false)));
    if (r.statusCode >= 200 && r.statusCode < 300) return r.bodyBytes;
    _decode(r);
    throw ApiError(r.statusCode, 'http_${r.statusCode}', 'Fichier indisponible.');
  }

  Future<dynamic> get(String path, [Map<String, dynamic>? q]) async {
    return _decode(await _send(() => _http.get(_u(path, q), headers: _headers())));
  }

  Future<dynamic> post(String path, [Object? body, String? idem]) async {
    return _decode(
      await _send(
        () => _http.post(
          _u(path),
          headers: _headers(idem: idem ?? idemKey()),
          body: jsonEncode(body ?? {}),
        ),
      ),
    );
  }

  Future<dynamic> put(String path, [Object? body]) async {
    return _decode(
      await _send(
        () => _http.put(
          _u(path),
          headers: _headers(idem: idemKey()),
          body: jsonEncode(body ?? {}),
        ),
      ),
    );
  }

  Future<dynamic> delete(String path) async {
    return _decode(await _send(() => _http.delete(_u(path), headers: _headers(idem: idemKey()))));
  }

  Future<dynamic> multipart(String path, Map<String, String> fields, List<UploadFile> files) async {
    final req = http.MultipartRequest('POST', _u(path))
      ..headers.addAll(_headers(json: false, idem: idemKey()))
      ..fields.addAll(fields);
    for (final f in files) {
      req.files.add(http.MultipartFile.fromBytes(f.field, f.bytes, filename: f.name));
    }
    final r = await _send(() async => http.Response.fromStream(await _http.send(req)));
    return _decode(r);
  }
}
