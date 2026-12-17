import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'abi_io.dart' if (dart.library.js_interop) 'abi_web.dart' as abi;
import 'api.dart';
import 'theme.dart';

/// Fonctions activées par le super administrateur (tableau de bord, rubrique Applications).
/// Lue au démarrage, au retour au premier plan et toutes les 5 minutes ; hors ligne, la dernière configuration connue
/// s'applique ; sans aucune configuration, tout reste activé. Le serveur refuse de toute façon une fonction désactivée.
class AppConfig extends ChangeNotifier with WidgetsBindingObserver {
  AppConfig._();
  static final instance = AppConfig._();
  static const app = 'expediteur';
  static const _key = 'app_config_v1';

  Map<String, bool> features = const {};

  /// Phase 2 : boutons (visible, libellé, couleur), textes, bandeau d'information, contacts de l'assistance.
  Map<String, Map> buttons = const {};
  Map<String, String> texts = const {};
  Map? banner;
  Map contacts = const {};

  /// Phase 4 : versions (minimale, conseillée, lien de téléchargement) et maintenance en cours (null : ouverte).
  Map update = const {};
  Map? maintenance;
  Api? _api;
  Timer? _timer;

  /// Fonction activée ? Avec [context], le widget se reconstruit quand la configuration change.
  static bool on(String key, [BuildContext? context]) {
    if (context != null) context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    return instance.features[key] ?? true;
  }

  /// Bouton affiché ? (les boutons indispensables le sont toujours côté serveur)
  static bool shown(String key, [BuildContext? context]) {
    if (context != null) context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    return instance.buttons[key]?['visible'] != false;
  }

  /// Libellé réglé depuis le tableau de bord, sinon celui d'origine.
  static String label(String key, String fallback, [BuildContext? context]) {
    if (context != null) context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    final v = instance.buttons[key]?['label'];
    return v is String && v.trim().isNotEmpty ? v : fallback;
  }

  /// Couleur du bouton (null : couleur d'origine) et couleur lisible du texte posé dessus.
  static Color? color(String key) => _hex(instance.buttons[key]?['color']);
  static Color? onColor(String key) => _hex(instance.buttons[key]?['on_color']);

  /// Texte réglé depuis le tableau de bord, sinon celui d'origine.
  static String text(String key, String fallback, [BuildContext? context]) {
    if (context != null) context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    final v = instance.texts[key];
    return v != null && v.trim().isNotEmpty ? v : fallback;
  }

  static Color? _hex(Object? v) {
    if (v is! String || !RegExp(r'^#[0-9A-Fa-f]{6}$').hasMatch(v)) return null;
    return Color(int.parse('FF${v.substring(1)}', radix: 16));
  }

  Future<void> start(Api api) async {
    if (_api != null) return;
    _api = api;
    Api.onGate = (_) => refresh();
    Api.onSession = refresh;
    try {
      final raw = (await SharedPreferences.getInstance()).getString(_key);
      if (raw != null) apply(jsonDecode(raw) as Map);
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
      final data = ((await api.get('/app-config/$app')) as Map)['data'] as Map;
      apply(data);
      (await SharedPreferences.getInstance()).setString(_key, jsonEncode(data));
    } catch (_) {
      // hors ligne ou serveur indisponible : la dernière configuration connue reste en place
    }
  }

  /// Configuration complète reçue du serveur (ou mémorisée). L'ancien format (fonctions seules) reste accepté.
  void apply(Map data) {
    if (!data.containsKey('features')) return set(data);
    final b = {for (final e in ((data['buttons'] as Map?) ?? const {}).entries) '${e.key}': (e.value as Map?) ?? const {}};
    final t = {
      for (final e in ((data['texts'] as Map?) ?? const {}).entries)
        if (e.value is String) '${e.key}': e.value as String,
    };
    // phase 3 : thème (couleur principale, fond des écrans) ; toute l'interface est redessinée s'il change
    final th = (data['theme'] as Map?) ?? const {};
    final themed = C.applyTheme(primary: _hex(th['primary']), bg: _hex(th['bg']));
    final changed = themed || jsonEncode([b, t, data['banner'], data['contacts'], data['update'], data['maintenance']]) != jsonEncode([buttons, texts, banner, contacts, update, maintenance]);
    update = (data['update'] as Map?) ?? const {};
    maintenance = data['maintenance'] as Map?;
    buttons = b;
    texts = t;
    banner = data['banner'] as Map?;
    contacts = (data['contacts'] as Map?) ?? const {};
    set((data['features'] as Map?) ?? const {}, force: changed);
    if (themed) rebuildAll();
  }

  /// Redessine tous les écrans ouverts (les couleurs du thème sont lues à la construction des widgets).
  static void rebuildAll() {
    final root = WidgetsBinding.instance.rootElement;
    if (root == null) return;
    void visit(Element e) {
      e.markNeedsBuild();
      e.visitChildren(visit);
    }

    root.visitChildren(visit);
  }

  void set(Map f, {bool force = false}) {
    final n = {for (final e in f.entries) '${e.key}': e.value == true};
    if (mapEquals(n, features) && !force) return;
    features = n;
    notifyListeners();
  }

  @visibleForTesting
  void reset() {
    features = const {};
    buttons = const {};
    texts = const {};
    banner = null;
    contacts = const {};
    update = const {};
    maintenance = null;
    if (C.applyTheme()) rebuildAll();
    notifyListeners();
  }

  int _build(String k) => (update[k] as num?)?.toInt() ?? 0;

  /// Version installée inférieure à la version minimale : mise à jour obligatoire.
  bool get mustUpdate => _build('min_build') > 0 && Api.appBuild < _build('min_build');

  /// Nouvelle version conseillée (non obligatoire).
  bool get canUpdate => !mustUpdate && _build('recommended_build') > 0 && Api.appBuild < _build('recommended_build');

  /// APK adapté au processeur : fichier « -32bits » pour les anciens téléphones (l'APK 64 bits ne s'y installe pas).
  static String apkUrl(String url, {required bool arm32}) => arm32 && url.endsWith('.apk') && !url.endsWith('-32bits.apk') ? '${url.substring(0, url.length - 4)}-32bits.apk' : url;

  static Future<void> download() async {
    final u = Uri.tryParse(apkUrl('${instance.update['url'] ?? ''}', arm32: abi.isArm32));
    if (u != null && u.hasScheme) await launchUrl(u, mode: LaunchMode.externalApplication);
  }

  void stop() {
    Api.onGate = null;
    Api.onSession = null;
    _timer?.cancel();
    if (_api != null) WidgetsBinding.instance.removeObserver(this);
    _api = null;
  }
}

/// Reconstruit les écrans qui lisent la configuration quand elle change.
class AppConfigScope extends InheritedNotifier<AppConfig> {
  AppConfigScope({super.key, required super.child}) : super(notifier: AppConfig.instance);
}

/// Bandeau d'information réglé depuis le tableau de bord (accueil). Fermé par l'utilisateur : masqué jusqu'à un nouveau texte.
class AppBanner extends StatefulWidget {
  const AppBanner({super.key, this.padding = const EdgeInsets.fromLTRB(16, 8, 16, 4)});
  final EdgeInsets padding;
  @override
  State<AppBanner> createState() => _AppBannerState();
}

class _AppBannerState extends State<AppBanner> {
  static const _k = 'app_banner_closed';
  String? closed;

  @override
  void initState() {
    super.initState();
    SharedPreferences.getInstance()
        .then((p) {
          if (mounted) setState(() => closed = p.getString(_k));
        })
        .catchError((_) {});
  }

  @override
  Widget build(BuildContext context) {
    context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    final c = AppConfig.instance;
    final upd = c.canUpdate ? 'update-${c.update['recommended_build']}' : null;
    final b = upd != null && upd != closed ? {'text': 'Nouvelle version disponible. Touchez ici pour la télécharger.', 'tone': 'info', 'id': upd} : c.banner;
    if (b == null || '${b['text'] ?? ''}'.isEmpty || b['id'] == closed) return const SizedBox.shrink();
    final (bg, fg, icon) = switch (b['tone']) {
      'warning' => (const Color(0xFFFFF2CC), const Color(0xFF805500), Icons.warning_amber_rounded),
      'success' => (const Color(0xFFE0F5EC), const Color(0xFF087D5D), Icons.check_circle_outline),
      _ => (const Color(0xFFEAF1FF), const Color(0xFF2458A6), Icons.info_outline),
    };
    return Padding(
      padding: widget.padding,
      child: Semantics(
        liveRegion: true,
        container: true,
        child: Container(
          key: const Key('app-banner'),
          padding: const EdgeInsets.fromLTRB(12, 10, 4, 10),
          decoration: BoxDecoration(
            color: bg,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: fg.withValues(alpha: .25)),
          ),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Padding(
                padding: const EdgeInsets.only(top: 1),
                child: Icon(icon, color: fg, size: 20),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: GestureDetector(
                  onTap: b['id'] == upd ? AppConfig.download : null,
                  child: Text(
                    '${b['text']}',
                    style: TextStyle(color: fg, fontWeight: FontWeight.w600, fontSize: 14, height: 1.3, decoration: b['id'] == upd ? TextDecoration.underline : null),
                  ),
                ),
              ),
              Semantics(
                button: true,
                label: 'Fermer le bandeau',
                excludeSemantics: true,
                child: GestureDetector(
                  key: const Key('app-banner-close'),
                  behavior: HitTestBehavior.opaque,
                  onTap: () async {
                    final id = '${b['id']}';
                    setState(() => closed = id);
                    try {
                      (await SharedPreferences.getInstance()).setString(_k, id);
                    } catch (_) {}
                  },
                  child: Padding(
                    padding: const EdgeInsets.all(8),
                    child: Icon(Icons.close, color: fg, size: 18),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Contacts de l'assistance réglés depuis le tableau de bord : Appeler, WhatsApp, E-mail (rien si aucun contact).
class SupportContacts extends StatelessWidget {
  const SupportContacts({super.key, required this.builder});

  /// Construit l'affichage à partir des actions disponibles : (libellé, icône, lien).
  final Widget Function(BuildContext context, List<(String, IconData, Uri)> actions) builder;

  static List<(String, IconData, Uri)> actions() {
    final c = AppConfig.instance.contacts;
    final phone = '${c['phone'] ?? ''}', wa = '${c['whatsapp'] ?? ''}', mail = '${c['email'] ?? ''}';
    return [
      if (phone.isNotEmpty) ('Appeler', Icons.call_outlined, Uri.parse('tel:$phone')),
      if (wa.isNotEmpty) ('WhatsApp', Icons.chat_outlined, Uri.parse('https://wa.me/${wa.replaceAll(RegExp(r'\D'), '')}')),
      if (mail.isNotEmpty) ('E-mail', Icons.mail_outline, Uri.parse('mailto:$mail')),
    ];
  }

  static Future<void> open(Uri u) => launchUrl(u, mode: LaunchMode.externalApplication);

  @override
  Widget build(BuildContext context) {
    context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    final a = actions();
    return a.isEmpty ? const SizedBox.shrink() : builder(context, a);
  }
}

/// Écran bloquant : maintenance en cours ou mise à jour obligatoire (au-dessus de toute l'application).
/// À placer dans MaterialApp.builder. Les écrans sous-jacents reprennent dès que la situation est levée.
class AppGate extends StatefulWidget {
  const AppGate({super.key, required this.child});
  final Widget child;
  @override
  State<AppGate> createState() => _AppGateState();
}

class _AppGateState extends State<AppGate> {
  bool busy = false;

  Future<void> retry() async {
    setState(() => busy = true);
    await AppConfig.instance.refresh();
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) {
    context.dependOnInheritedWidgetOfExactType<AppConfigScope>();
    final c = AppConfig.instance;
    final m = c.maintenance;
    if (m == null && !c.mustUpdate) return widget.child;
    final update = m == null;
    final until = DateTime.tryParse('${m?['until'] ?? ''}')?.toLocal();
    String two(int v) => v.toString().padLeft(2, '0');
    final text = update
        ? '${c.update['message'] ?? 'Une nouvelle version de l’application est nécessaire pour continuer. Téléchargez-la puis installez-la.'}'
        : '${m['message']}${until != null ? '\n\nRetour prévu le ${two(until.day)}/${two(until.month)} à ${two(until.hour)} h ${two(until.minute)}.' : ''}';
    return Scaffold(
      key: Key(update ? 'gate-update' : 'gate-maintenance'),
      backgroundColor: C.bg,
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(28),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(update ? Icons.system_update : Icons.construction, size: 64, color: C.primary),
                const SizedBox(height: 18),
                Text(
                  update ? 'Mise à jour nécessaire' : 'Maintenance en cours',
                  textAlign: TextAlign.center,
                  style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800, color: C.text),
                ),
                const SizedBox(height: 10),
                Text(
                  text,
                  textAlign: TextAlign.center,
                  style: const TextStyle(fontSize: 15.5, color: C.text, height: 1.4),
                ),
                const SizedBox(height: 24),
                if (update)
                  SizedBox(
                    width: double.infinity,
                    height: 52,
                    child: FilledButton.icon(
                      key: const Key('gate-download'),
                      onPressed: AppConfig.download,
                      icon: const Icon(Icons.download),
                      label: const Text('Télécharger la mise à jour', style: TextStyle(fontWeight: FontWeight.w800)),
                      style: FilledButton.styleFrom(backgroundColor: C.primary, foregroundColor: Colors.white, shape: const StadiumBorder()),
                    ),
                  ),
                const SizedBox(height: 10),
                SizedBox(
                  width: double.infinity,
                  height: 48,
                  child: OutlinedButton(
                    key: const Key('gate-retry'),
                    onPressed: busy ? null : retry,
                    style: OutlinedButton.styleFrom(
                      foregroundColor: C.primary,
                      side: BorderSide(color: C.primary),
                      shape: const StadiumBorder(),
                    ),
                    child: Text(busy ? 'Vérification…' : 'Réessayer'),
                  ),
                ),
                SupportContacts(
                  builder: (c, actions) => Padding(
                    padding: const EdgeInsets.only(top: 18),
                    child: Wrap(
                      alignment: WrapAlignment.center,
                      spacing: 8,
                      runSpacing: 8,
                      children: [for (final a in actions) TextButton.icon(onPressed: () => SupportContacts.open(a.$3), icon: Icon(a.$2, size: 18), label: Text(a.$1))],
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
