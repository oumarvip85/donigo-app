import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'api.dart';

/// Fonctions activées par le super administrateur (tableau de bord, rubrique Applications).
/// Lue au démarrage, au retour au premier plan et toutes les 5 minutes ; hors ligne, la dernière configuration connue
/// s'applique ; sans aucune configuration, tout reste activé. Le serveur refuse de toute façon une fonction désactivée.
class AppConfig extends ChangeNotifier with WidgetsBindingObserver {
  AppConfig._();
  static final instance = AppConfig._();
  static const app = 'expediteur';
  static const _key = 'app_config_v1';

  Map<String, bool> features = const {};
  Api? _api;
  Timer? _timer;

  /// Fonction activée ? Avec [context], le widget se reconstruit quand la configuration change.
  static bool on(String key, [BuildContext? context]) {
    if (context != null) context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    return instance.features[key] ?? true;
  }

  Future<void> start(Api api) async {
    if (_api != null) return;
    _api = api;
    try {
      final raw = (await SharedPreferences.getInstance()).getString(_key);
      if (raw != null) set(jsonDecode(raw) as Map);
    } catch (_) {}
    WidgetsBinding.instance.addObserver(this);
    _timer = Timer.periodic(const Duration(minutes: 5), (_) => refresh());
    await refresh();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) refresh();
  }

  Future<void> refresh() async {
    final api = _api;
    if (api == null) return;
    try {
      final f = (((await api.get('/app-config/$app')) as Map)['data'] as Map)['features'] as Map;
      set(f);
      (await SharedPreferences.getInstance()).setString(_key, jsonEncode(f));
    } catch (_) {
      // hors ligne ou serveur indisponible : la dernière configuration connue reste en place
    }
  }

  void set(Map f) {
    final n = {for (final e in f.entries) '${e.key}': e.value == true};
    if (mapEquals(n, features)) return;
    features = n;
    notifyListeners();
  }

  @visibleForTesting
  void reset() {
    features = const {};
    notifyListeners();
  }

  void stop() {
    _timer?.cancel();
    if (_api != null) WidgetsBinding.instance.removeObserver(this);
    _api = null;
  }
}

/// Reconstruit les écrans qui lisent la configuration quand elle change.
class AppConfigScope extends InheritedNotifier<AppConfig> {
  AppConfigScope({super.key, required super.child}) : super(notifier: AppConfig.instance);
}
