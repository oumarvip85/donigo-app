import 'dart:async';

import 'package:flutter/services.dart';
import 'package:geolocator/geolocator.dart';
import 'package:google_navigation_flutter/google_navigation_flutter.dart' as gn;
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/geo.dart';
import '../core/mission_tracking.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
import 'home.dart' show isStation;
import 'navigate.dart';

/// Étape de navigation déduite du statut métier (jamais de la position GPS).
enum NavLeg { pickup, dropoff, back }

/// Prochaine étape proposée au livreur pour un statut : libellé, actions à enchaîner, et si l'action
/// exige une preuve (code, photo, OTP) gérée par l'écran de mission.
class NavStep {
  const NavStep(this.label, this.actions, {this.proof = false, this.arrival = false});
  final String label;
  final List<String> actions;
  final bool proof, arrival;
}

NavLeg? legOf(String status) => switch (status) {
  'ASSIGNED' || 'EN_ROUTE_PICKUP' || 'ARRIVED_PICKUP' => NavLeg.pickup,
  'COLLECTED' || 'EN_ROUTE_DROPOFF' || 'ARRIVED_DROPOFF' => NavLeg.dropoff,
  'RETURNING' => NavLeg.back,
  _ => null,
};

/// Vrai pendant un déplacement (guidage), faux pendant une attente sur place.
/// ASSIGNED n'en fait pas partie : après l'acceptation, le livreur doit appuyer sur « Je suis en route ».
bool movingStatus(String status) => const {'EN_ROUTE_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'RETURNING'}.contains(status);

NavStep? stepFor(String status, {bool station = false}) => switch (status) {
  // expédition en gare : la destination est la gare de la compagnie de car
  'COLLECTED' when station => const NavStep('Je suis arrivé à la gare', ['start_dropoff', 'arrive_dropoff'], arrival: true),
  'EN_ROUTE_DROPOFF' when station => const NavStep('Je suis arrivé à la gare', ['arrive_dropoff'], arrival: true),
  'ARRIVED_DROPOFF' when station => const NavStep('Confirmer le dépôt en gare', ['deliver'], proof: true),
  // course acceptée : rien n'est compté comme « en route » tant que le livreur ne l'a pas signalé
  'ASSIGNED' => const NavStep('Je suis en route', ['start_pickup']),
  'EN_ROUTE_PICKUP' => const NavStep('Je suis arrivé à la collecte', ['arrive_pickup'], arrival: true),
  'ARRIVED_PICKUP' => const NavStep('Confirmer la récupération', ['collect'], proof: true),
  'COLLECTED' => const NavStep('Je suis arrivé chez le destinataire', ['start_dropoff', 'arrive_dropoff'], arrival: true),
  'EN_ROUTE_DROPOFF' => const NavStep('Je suis arrivé chez le destinataire', ['arrive_dropoff'], arrival: true),
  'ARRIVED_DROPOFF' => const NavStep('Confirmer la livraison', ['deliver'], proof: true),
  'RETURNING' => const NavStep('Retour terminé', ['complete_return'], proof: true),
  _ => null,
};

String fmtDistance(num m) => m < 1000 ? '${m.round()} m' : '${(m / 1000).toStringAsFixed(m < 10000 ? 1 : 0).replaceAll('.', ',')} km';

/// Durée arrondie à la minute supérieure, présentée comme estimation (« ~7 min »).
String fmtDuration(num s) {
  final m = (s / 60).ceil().clamp(1, 100000);
  return m < 60 ? '~$m min' : '~${m ~/ 60} h ${(m % 60).toString().padLeft(2, '0')}';
}

/// Libellé français d'un échec de calcul d'itinéraire du SDK.
String routeStatusText(gn.NavigationRouteStatus s) => switch (s) {
  gn.NavigationRouteStatus.routeNotFound => 'Aucun itinéraire trouvé vers ce point.',
  gn.NavigationRouteStatus.networkError => 'Réseau indisponible : itinéraire non calculé.',
  gn.NavigationRouteStatus.quotaExceeded => 'Quota de navigation Google dépassé.',
  gn.NavigationRouteStatus.apiKeyNotAuthorized => 'Clé Google non autorisée pour la navigation.',
  gn.NavigationRouteStatus.locationUnavailable => 'Position GPS indisponible.',
  gn.NavigationRouteStatus.travelModeUnsupported => 'Mode de déplacement non pris en charge.',
  _ => 'Itinéraire indisponible (${s.name}).',
};

/// Navigation intégrée de la mission (cahier L1–L4) : guidage Google (virages, voix, recalcul) si la clé est fournie,
/// sinon carte DoniGo avec tracé routier. Bascule seule vers la remise après la collecte. Rien n'ouvre d'application externe.
/// Renvoie à l'écran de mission l'action à preuve demandée (collect, deliver, complete_return).
class GuidanceScreen extends StatefulWidget {
  const GuidanceScreen({super.key, required this.id});
  final String id;

  /// Missions/étapes déjà ouvertes automatiquement dans cette session (pas de réouverture forcée après un retour).
  static final autoOpened = <String>{};

  @override
  State<GuidanceScreen> createState() => _GuidanceScreenState();
}

class _GuidanceScreenState extends State<GuidanceScreen> with WidgetsBindingObserver {
  Map? m;
  String? error;
  bool? sdk; // null : vérification en cours
  String? sdkIssue;
  bool busy = false, muted = false, sessionReady = false, arrived = false;
  double? remainingM, remainingS;
  gn.GoogleNavigationViewController? view;
  NavLeg? routedLeg;
  bool? routedMoving;
  final subs = <StreamSubscription>[];
  Timer? poll;

  // itinéraire Google suivi par le livreur, transmis au serveur pour que le client voie exactement le même parcours
  DateTime? _etaSentAt;
  bool _sendingRoute = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _load();
    poll = Timer.periodic(const Duration(seconds: 10), (_) => _load());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState s) {
    if (s == AppLifecycleState.resumed) {
      if (sdk == true) MissionTracking.navGuard(true);
      _load();
    } else if (s == AppLifecycleState.paused) {
      MissionTracking.navGuard(false); // arrêt par le système en arrière-plan : pas un plantage
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    MissionTracking.navGuard(false);
    poll?.cancel();
    for (final s in subs) {
      s.cancel();
    }
    if (sessionReady) {
      // écran quitté : guidage arrêté ; la mission et le partage de position continuent (service natif)
      gn.GoogleMapsNavigator.stopGuidance().catchError((_) {});
      gn.GoogleMapsNavigator.clearDestinations().catchError((_) {});
      gn.GoogleMapsNavigator.cleanup().catchError((_) {});
    }
    super.dispose();
  }

  String get status => '${m?['status'] ?? ''}';
  NavLeg? get leg => legOf(status);
  Map get place => (m ?? const {})[leg == NavLeg.dropoff ? 'dropoff' : 'pickup'] as Map? ?? const {};
  LatLng? get target {
    final lat = asCoord(place['lat']), lng = asCoord(place['lng']);
    return lat == null || lng == null ? null : LatLng(lat, lng);
  }

  Future<void> _load() async {
    try {
      final d = ((await context.session.api.get('/courier/missions/${widget.id}')) as Map)['data'] as Map;
      if (!mounted) return;
      final before = leg;
      setState(() {
        m = d;
        error = null;
      });
      if (legOf('${d['status']}') == null || d['active'] != true) {
        Navigator.of(context).maybePop(); // mission terminée, annulée ou retirée : plus de navigation
        return;
      }
      if (sdk == null) {
        sdk = await _initSdk();
        if (sdk != true) MissionTracking.navGuard(false); // repli carte DoniGo : rien de risqué en cours
      }
      if (sdk == true && (before != leg || routedLeg != leg || routedMoving != movingStatus(status)) && view != null) await _route();
      if (mounted) setState(() {});
    } on ApiError catch (e) {
      if (mounted) setState(() => error = e.message);
    } catch (_) {
      if (mounted) setState(() => error = 'Connexion impossible : nouvel essai automatique.');
    }
  }

  /// Session du SDK : conditions Google acceptées par le livreur, autorisation de position, puis initialisation.
  Future<bool> _initSdk() async {
    if (!await MissionTracking.navAvailable()) return false;
    await MissionTracking.navGuard(true); // un arrêt brutal à partir d'ici désactive la navigation Google sur ce téléphone
    try {
      var p = await Geolocator.checkPermission();
      if (p == LocationPermission.denied) p = await Geolocator.requestPermission();
      if (p == LocationPermission.denied || p == LocationPermission.deniedForever) {
        sdkIssue = 'Autorisez la position précise pour la navigation guidée.';
        return false;
      }
      if (!await gn.GoogleMapsNavigator.areTermsAccepted()) {
        await gn.GoogleMapsNavigator.showTermsAndConditionsDialog('Navigation DoniGo', 'DoniGo');
      }
      if (!await gn.GoogleMapsNavigator.areTermsAccepted()) {
        sdkIssue = 'Conditions de navigation Google non acceptées : carte DoniGo sans guidage vocal.';
        return false;
      }
      await gn.GoogleMapsNavigator.initializeNavigationSession(
        taskRemovedBehavior: gn.TaskRemovedBehavior.continueService,
        notificationOptions: const gn.NavigationNotificationOptions(defaultMessage: 'Navigation DoniGo', resumeAppOnTap: true),
      );
      sessionReady = true;
      subs
        ..add(
          gn.GoogleMapsNavigator.setOnRemainingTimeOrDistanceChangedListener(
            (e) {
              if (mounted) {
                setState(() {
                  remainingM = e.remainingDistance;
                  remainingS = e.remainingTime;
                });
                _sendEta();
              }
            },
            remainingTimeThresholdSeconds: 5,
            remainingDistanceThresholdMeters: 10,
          ),
        )
        ..add(gn.GoogleMapsNavigator.setOnArrivalListener((_) => mounted ? setState(() => arrived = true) : null))
        ..add(gn.GoogleMapsNavigator.setOnReroutingListener(() => mounted ? toast(context, 'Nouvel itinéraire calculé.') : null))
        ..add(gn.GoogleMapsNavigator.setOnRouteChangedListener(_sendRoute));
      return true;
    } on PlatformException catch (e) {
      MissionTracking.navGuard(false);
      sdkIssue = 'Navigation Google indisponible (${e.code}) : carte DoniGo.';
      return false;
    } catch (e) {
      sdkIssue = 'Navigation Google indisponible : carte DoniGo.';
      return false;
    }
  }

  /// Itinéraire de l'étape (collecte, remise ou retour) en mode voiture : le mode moto n'est pas couvert en Côte d'Ivoire.
  Future<void> _route() async {
    final t = target;
    routedMoving = movingStatus(status);
    if (t == null || !movingStatus(status)) {
      await gn.GoogleMapsNavigator.stopGuidance().catchError((_) {});
      routedLeg = leg;
      return;
    }
    routedLeg = leg;
    arrived = false;
    remainingM = remainingS = null;
    await gn.GoogleMapsNavigator.stopGuidance().catchError((_) {});
    await gn.GoogleMapsNavigator.clearDestinations().catchError((_) {});
    final st = await gn.GoogleMapsNavigator.setDestinations(
      gn.Destinations(
        waypoints: [
          gn.NavigationWaypoint.withLatLngTarget(
            title: '${place['label'] ?? 'Destination'}',
            target: gn.LatLng(latitude: t.latitude, longitude: t.longitude),
          ),
        ],
        displayOptions: gn.NavigationDisplayOptions(showDestinationMarkers: true),
        routingOptions: gn.RoutingOptions(travelMode: gn.NavigationTravelMode.driving),
      ),
    );
    if (st != gn.NavigationRouteStatus.statusOk) {
      if (mounted) setState(() => sdkIssue = routeStatusText(st));
      routedLeg = null; // nouvel essai au prochain rafraîchissement
      routedMoving = null;
      return;
    }
    sdkIssue = null;
    await gn.GoogleMapsNavigator.setAudioGuidance(gn.NavigationAudioGuidanceSettings(guidanceType: muted ? gn.NavigationAudioGuidanceType.silent : gn.NavigationAudioGuidanceType.alertsAndGuidance));
    await gn.GoogleMapsNavigator.startGuidance();
    await _follow();
    await _sendRoute();
    if (mounted) setState(() {});
  }

  /// Caméra de conduite (vue inclinée derrière le livreur, carte qui avance avec lui) : jamais le parcours entier.
  /// Reprise après le calcul d'itinéraire, que Google peut suivre d'un cadrage d'ensemble.
  Future<void> _follow() async {
    for (final ms in const [0, 1200, 3500]) {
      if (ms > 0) await Future<void>.delayed(Duration(milliseconds: ms));
      if (!mounted) return;
      await view?.followMyLocation(gn.CameraPerspective.tilted).catchError((_) {});
    }
  }

  /// Tracé Google en cours (après calcul ou recalcul) envoyé au serveur avec le temps et la distance restants.
  Future<void> _sendRoute() async {
    if (_sendingRoute || !sessionReady || !movingStatus(status)) return;
    _sendingRoute = true;
    final api = context.session.api;
    try {
      final segs = await gn.GoogleMapsNavigator.getRouteSegments();
      final pts = [
        for (final sg in segs)
          for (final p in sg.latLngs ?? const <gn.LatLng?>[])
            if (p != null) [double.parse(p.latitude.toStringAsFixed(6)), double.parse(p.longitude.toStringAsFixed(6))],
      ];
      if (pts.length < 2) return;
      await api.post('/courier/missions/${widget.id}/tracking/route', {
        'status': status,
        'points': pts.length > 5000 ? [for (var i = 0; i < pts.length; i += (pts.length / 4999).ceil()) pts[i], pts.last] : pts,
        if (remainingS != null) 'remaining_s': remainingS!.round(),
        if (remainingM != null) 'remaining_m': remainingM!.round(),
      });
      if (remainingS != null) _etaSentAt = DateTime.now();
    } catch (_) {
      // le serveur garde son propre itinéraire si l'envoi échoue
    } finally {
      _sendingRoute = false;
    }
  }

  /// Temps et distance restants de Google (trafic compris), au plus toutes les 10 s.
  void _sendEta() {
    final at = _etaSentAt;
    if (remainingS == null || !movingStatus(status) || (at != null && DateTime.now().difference(at) < const Duration(seconds: 10))) return;
    _etaSentAt = DateTime.now();
    context.session.api
        .post('/courier/missions/${widget.id}/tracking/route', {'status': status, 'remaining_s': remainingS!.round(), if (remainingM != null) 'remaining_m': remainingM!.round()})
        .catchError((_) => null);
  }

  Future<void> _toggleMute() async {
    setState(() => muted = !muted);
    if (sessionReady) {
      await gn.GoogleMapsNavigator.setAudioGuidance(gn.NavigationAudioGuidanceSettings(guidanceType: muted ? gn.NavigationAudioGuidanceType.silent : gn.NavigationAudioGuidanceType.alertsAndGuidance));
    }
  }

  /// Action principale : arrivée (avec contrôle de proximité), ou retour à l'écran de mission pour une preuve.
  Future<void> _primary() async {
    final step = stepFor(status, station: isStation(m));
    if (step == null || busy) return;
    if (step.proof) {
      Navigator.of(context).pop(step.actions.first);
      return;
    }
    if (step.arrival && target != null) {
      final far = await _distanceTo(target!);
      if (!mounted) return;
      if (far != null && far > 150) {
        final ok = await confirm(
          context,
          title: 'Vous semblez encore loin',
          body: 'Votre position est à ${fmtDistance(far)} du point prévu (précision GPS variable). Confirmer quand même votre arrivée ?',
          ok: 'Confirmer l’arrivée',
          danger: false,
        );
        if (!ok || !mounted) return;
      }
    }
    setState(() => busy = true);
    try {
      final api = context.session.api;
      for (final a in step.actions) {
        await api.post('/courier/missions/${widget.id}/actions', {'action': a});
      }
      await _load();
    } on ApiError catch (e) {
      if (mounted) toast(context, e.message, error: true);
      await _load();
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<double?> _distanceTo(LatLng t) async {
    try {
      final p = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 8)),
      );
      return const Distance().as(LengthUnit.Meter, LatLng(p.latitude, p.longitude), t);
    } catch (_) {
      return null;
    }
  }

  String get title => switch (leg) {
    NavLeg.pickup => status == 'ASSIGNED' ? 'Course acceptée' : (movingStatus(status) ? 'Vers la collecte' : 'Récupération du colis'),
    NavLeg.dropoff when isStation(m) => movingStatus(status) ? 'Vers la gare ${m!['station']['company']}' : 'Dépôt du colis en gare',
    NavLeg.dropoff => movingStatus(status) ? 'Vers la livraison' : 'Remise du colis',
    NavLeg.back => 'Retour à l’expéditeur',
    null => 'Navigation',
  };

  /// Panneau du bas : pleine largeur, collé aux bords et sous la barre système (aucune carte visible autour), compact en hauteur.
  Widget _panel() {
    final step = stepFor(status, station: isStation(m));
    final p = place;
    final phone = p['phone'] as String?;
    final eta = remainingS != null && remainingM != null && movingStatus(status) ? '${fmtDuration(remainingS!)} · ${fmtDistance(remainingM!)}' : null;
    final address = [p['label'], p['commune']].where((x) => '${x ?? ''}'.isNotEmpty).join(', ');
    final notes = '${p['notes'] ?? ''}';
    Widget note(String t, Color c, [FontWeight w = FontWeight.w500]) => Padding(
      padding: const EdgeInsets.only(top: 4),
      child: Text(
        t,
        maxLines: 2,
        overflow: TextOverflow.ellipsis,
        style: TextStyle(color: c, fontSize: 13, fontWeight: w),
      ),
    );
    return Container(
      key: const Key('nav-panel'),
      width: double.infinity,
      decoration: const BoxDecoration(
        color: C.surface,
        borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
        boxShadow: [BoxShadow(color: Colors.black26, blurRadius: 10)],
      ),
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 10, 16, 8),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                crossAxisAlignment: CrossAxisAlignment.center,
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        if (eta != null)
                          Text(
                            eta,
                            key: const Key('nav-eta'),
                            maxLines: 1,
                            style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 22, height: 1.1, color: C.primary),
                          )
                        else
                          Text(
                            title,
                            style: const TextStyle(color: C.muted, fontWeight: FontWeight.w700, fontSize: 13),
                          ),
                        Text(
                          eta != null ? '$title · $address' : address,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
                        ),
                      ],
                    ),
                  ),
                  if (phone != null)
                    IconButton.filled(
                      tooltip: 'Appeler ${p['contact'] ?? ''}',
                      style: IconButton.styleFrom(backgroundColor: C.primary, foregroundColor: Colors.white),
                      onPressed: () => launchUrl(Uri.parse('tel:$phone')),
                      icon: const Icon(Icons.call),
                    ),
                ],
              ),
              if (notes.isNotEmpty) note('Repère : $notes', C.muted),
              if (arrived && step?.arrival == true) note('Destination atteinte : confirmez votre arrivée.', C.success, FontWeight.w700),
              if (sdkIssue != null) note(sdkIssue!, C.warn),
              if (error != null) note(error!, C.error),
              const SizedBox(height: 8),
              if (step != null)
                FilledButton(
                  key: const Key('nav-primary'),
                  style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48), backgroundColor: step.proof ? C.success : C.primary, foregroundColor: Colors.white),
                  onPressed: busy ? null : _primary,
                  child: busy ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)) : Text(step.label, style: const TextStyle(fontSize: 16)),
                ),
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final t = target;
    if (m == null || sdk == null || t == null) {
      return Scaffold(
        appBar: AppBar(title: Text(title)),
        body: Center(
          child: error != null
              ? Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(error!, textAlign: TextAlign.center),
                )
              : const CircularProgressIndicator(),
        ),
      );
    }
    if (sdk != true) {
      // carte DoniGo (tracé routier serveur, sans guidage vocal), nouvelle carte à chaque étape
      return NavigateScreen(
        key: ValueKey('${leg?.name}-$status'),
        target: t,
        label: [place['label'], place['commune']].where((x) => '${x ?? ''}'.isNotEmpty).join(', '),
        pickup: leg != NavLeg.dropoff,
        phone: place['phone'] as String?,
        contact: place['contact'] as String?,
        panel: _panel(),
      );
    }
    // Google Maps tel quel dans l'application : bandeau, carte, barre du bas, vitesse et recentrage de Google, sans personnalisation.
    // Le panneau DoniGo n'apparaît que lorsqu'une action est attendue (départ, arrivée) ; pendant le trajet, rien ne masque Google.
    final showPanel = !movingStatus(status) || arrived || error != null || sdkIssue != null;
    return Scaffold(
      body: Stack(
        children: [
          // carte au-dessus de la barre système du téléphone : temps, distance et heure d'arrivée de Google restent visibles
          Positioned.fill(
            bottom: MediaQuery.viewPaddingOf(context).bottom,
            child: gn.GoogleMapsNavigationView(
              initialNavigationUIEnabledPreference: gn.NavigationUIEnabledPreference.automatic,
              initialCameraPosition: gn.CameraPosition(
                target: gn.LatLng(latitude: t.latitude, longitude: t.longitude),
                zoom: 15,
              ),
              onViewCreated: (c) async {
                view = c;
                await c.setMyLocationEnabled(true);
                await c.setSpeedometerEnabled(true).catchError((_) {});
                await _route();
                if (!movingStatus(status)) await _follow(); // mission acceptée : carte centrée sur le livreur, pas de parcours affiché
              },
            ),
          ),
          Positioned(
            right: 12,
            bottom: showPanel ? 200 : 150 + MediaQuery.viewPaddingOf(context).bottom,
            child: Column(
              children: [
                _fab(muted ? Icons.volume_off : Icons.volume_up, muted ? 'Activer le guidage vocal' : 'Couper le guidage vocal', _toggleMute),
                const SizedBox(height: 12),
                _fab(Icons.alt_route, 'Vue d’ensemble', () => view?.showRouteOverview()),
                const SizedBox(height: 12),
                _fab(Icons.navigation, 'Revenir sur l’itinéraire', () => _follow()),
              ],
            ),
          ),
          // retour aux commandes, sous le bandeau « Puis » de Google, aux couleurs DoniGo
          Positioned(
            left: 12,
            top: MediaQuery.sizeOf(context).height * .2,
            child: _fab(Icons.arrow_back, 'Retour à mes commandes (la mission continue)', () => Navigator.of(context).maybePop(), color: C.primary),
          ),
          if (showPanel) Positioned(left: 0, right: 0, bottom: 0, child: _panel()),
        ],
      ),
    );
  }

  /// Bouton rond sombre comme ceux de Google Maps en navigation.
  Widget _fab(IconData i, String tip, VoidCallback f, {Color color = const Color(0xFF202124)}) => Material(
    color: color,
    shape: const CircleBorder(),
    elevation: 3,
    child: IconButton(
      tooltip: tip,
      iconSize: 26,
      padding: const EdgeInsets.all(14),
      icon: Icon(i, color: Colors.white),
      onPressed: f,
    ),
  );
}
