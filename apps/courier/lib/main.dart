import 'package:flutter/foundation.dart';
import 'package:flutter/semantics.dart';
import 'package:flutter_web_plugins/url_strategy.dart';
import 'package:material_ui/material_ui.dart';

import 'core/app_config.dart';
import 'core/api.dart';
import 'core/call.dart';
import 'core/push.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'router.dart';

void main() {
  if (kIsWeb) usePathUrlStrategy();
  WidgetsFlutterBinding.ensureInitialized();
  // arbre d'accessibilité toujours actif sur le web : lecteurs d'écran et navigation clavier
  if (kIsWeb) SemanticsBinding.instance.ensureSemantics();
  // Application fermée : la notification d'offre est affichée par Android (message « notification + données »),
  // sans code Dart en arrière-plan ni notification locale en double.
  final session = Session(Api());
  runApp(DonigoLivreur(session: session));
  session.restore();
  AppConfig.instance.start(session.api); // fonctions réglées depuis le tableau de bord
}

class DonigoLivreur extends StatefulWidget {
  const DonigoLivreur({super.key, required this.session});
  final Session session;

  @override
  State<DonigoLivreur> createState() => _DonigoLivreurState();
}

class _DonigoLivreurState extends State<DonigoLivreur> with WidgetsBindingObserver {
  late final router = buildRouter(widget.session);
  final messenger = GlobalKey<ScaffoldMessengerState>();
  bool registered = false;

  @override
  void initState() {
    super.initState();
    final s = widget.session;
    Push.onOpen = _opened;
    OfferCall.onOpen = showCall;
    OfferCall.onOpenOffer = (id) => _opened({'type': 'delivery_offer', 'offer_id': id}); // notification de sonnerie native touchée
    OfferCall.init(); // crée le canal « Nouvelles demandes » (son DoniGo) dès le premier lancement
    WidgetsBinding.instance.addObserver(this);
    Push.onForeground = (title, body, d) {
      if (d['type'] == 'delivery_offer') {
        // application ouverte : Android n'affiche pas la notification, l'application sonne et présente l'offre
        final id = '${d['offer_id'] ?? ''}';
        if (OfferCall.seen.contains(id)) return;
        OfferCall.seen.add(id);
        OfferCall.focus = id;
        // message « données » : la sonnerie native a déjà démarré à la réception (une seule sonnerie par demande)
        ringAndShow(id, title ?? d['title']?.toString(), body ?? d['body']?.toString(), d['expires_at']?.toString());
        return;
      }
      messenger.currentState
        ?..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(
            content: Text([title ?? d['title']?.toString(), body ?? d['body']?.toString()].where((x) => x != null && x.isNotEmpty).join(' — ')),
            action: SnackBarAction(label: 'Voir', onPressed: () => router.go(_target(d))),
          ),
        );
    };
    s.addListener(_sync);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState st) {
    if (st == AppLifecycleState.resumed && widget.session.stage == Stage.app) Push.resync();
  }

  /// Notification touchée (application en arrière-plan ou lancée par elle, après restauration de la session).
  void _opened(Map<String, dynamic> d) {
    if (widget.session.stage != Stage.app) return; // jamais d'offre hors session
    if (d['type'] == 'delivery_offer') {
      final id = '${d['offer_id'] ?? ''}';
      OfferCall.seen.add(id);
      OfferCall.focus = id;
      widget.session.api.post('/courier/push-opened', {'offer_id': id}).catchError((_) => null);
      if (OfferCall.showing) {
        OfferCall.reload?.call(); // écran déjà ouvert : afficher cette offre
      } else {
        showCall();
      }
      return;
    }
    router.go(_target(d));
  }

  /// Écran d'appel entrant (une seule fois à la fois), seulement si le livreur est connecté.
  void showCall() {
    if (OfferCall.showing || widget.session.stage != Stage.app) return;
    OfferCall.showing = true;
    router.push('/appel');
  }

  /// Nouvelle demande, application ouverte : sonnerie + écran d'appel.
  void ringAndShow(String id, String? title, String? body, String? expiresAt) {
    if (!OfferCall.canRing) return; // une offre sonne déjà à l'écran
    OfferCall.ring(id: id, title: title, body: body, expiresAt: expiresAt, seconds: OfferCall.secondsLeft(expiresAt));
    if (OfferCall.showing) {
      OfferCall.reload?.call(); // écran resté ouvert sur une offre terminée : il affiche la nouvelle
    } else {
      showCall();
    }
  }

  /// Enregistre le téléphone pour le push une fois connecté (une seule fois par session).
  void _sync() {
    final s = widget.session;
    final ready = s.stage == Stage.app;
    if (ready && !registered) {
      registered = true;
      Push.register(s.api, '/courier/devices');
      // ouverte par la notification d'appel (écran verrouillé) : afficher la demande
      OfferCall.launchedByCall().then((yes) {
        if (yes) showCall();
      });
      // ouverte par la notification de sonnerie native : afficher cette demande
      OfferCall.pendingOffer().then((id) {
        if (id != null) _opened({'type': 'delivery_offer', 'offer_id': id});
      });
    } else if (!ready && s.stage == Stage.out) {
      registered = false;
    }
  }

  /// Écran ouvert par une notification.
  String _target(Map<String, dynamic> d) {
    final link = '${d['link'] ?? ''}';
    if (link.startsWith('l:/')) return link.substring(2);
    return switch ('${d['type']}') {
      'offer' || 'delivery_offer' => '/accueil',
      'push_test' => '/reception',
      'mission' || 'tour' => '/missions',
      _ => '/notifications',
    };
  }

  @override
  Widget build(BuildContext context) => SessionScope(
    session: widget.session,
    child: AppConfigScope(
      child: MaterialApp.router(
        title: 'Espace livreurs',
        debugShowCheckedModeBanner: false,
        theme: buildTheme(),
        builder: (c, child) => AppGate(child: child ?? const SizedBox.shrink()),
        routerConfig: router,
        scaffoldMessengerKey: messenger,
        locale: const Locale('fr'),
        supportedLocales: const [Locale('fr')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
      ),
    ),
  );
}
