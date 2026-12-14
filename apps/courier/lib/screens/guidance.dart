import 'dart:async';

import 'package:flutter/services.dart';
import 'package:geolocator/geolocator.dart';
import 'package:google_navigation_flutter/google_navigation_flutter.dart' as gn;
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/geo.dart';
import '../core/map_style.dart';
import '../core/mission_tracking.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';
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

NavStep? stepFor(String status) => switch (status) {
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
              }
            },
            remainingTimeThresholdSeconds: 5,
            remainingDistanceThresholdMeters: 10,
          ),
        )
        ..add(gn.GoogleMapsNavigator.setOnArrivalListener((_) => mounted ? setState(() => arrived = true) : null))
        ..add(gn.GoogleMapsNavigator.setOnReroutingListener(() => mounted ? toast(context, 'Nouvel itinéraire calculé.') : null));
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
    await view?.followMyLocation(gn.CameraPerspective.tilted);
    if (mounted) setState(() {});
  }

  Future<void> _toggleMute() async {
    setState(() => muted = !muted);
    if (sessionReady) {
      await gn.GoogleMapsNavigator.setAudioGuidance(gn.NavigationAudioGuidanceSettings(guidanceType: muted ? gn.NavigationAudioGuidanceType.silent : gn.NavigationAudioGuidanceType.alertsAndGuidance));
    }
  }

  /// Action principale : arrivée (avec contrôle de proximité), ou retour à l'écran de mission pour une preuve.
  Future<void> _primary() async {
    final step = stepFor(status);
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
    NavLeg.dropoff => movingStatus(status) ? 'Vers la livraison' : 'Remise du colis',
    NavLeg.back => 'Retour à l’expéditeur',
    null => 'Navigation',
  };

  Widget _panel() {
    final step = stepFor(status);
    final p = place;
    final phone = p['phone'] as String?;
    final eta = remainingS != null && remainingM != null && movingStatus(status) ? '${fmtDuration(remainingS!)} · ${fmtDistance(remainingM!)}' : null;
    return Container(
      key: const Key('nav-panel'),
      margin: const EdgeInsets.all(12),
      padding: const EdgeInsets.fromLTRB(16, 14, 16, 14),
      decoration: BoxDecoration(
        color: C.surface,
        borderRadius: BorderRadius.circular(18),
        boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 10)],
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      title,
                      style: const TextStyle(color: C.muted, fontWeight: FontWeight.w600, fontSize: 13),
                    ),
                    Text(
                      [p['label'], p['commune']].where((x) => '${x ?? ''}'.isNotEmpty).join(', '),
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16),
                    ),
                    if (eta != null)
                      Text(
                        eta,
                        key: const Key('nav-eta'),
                        style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 24, color: C.primary),
                      ),
                    if ('${p['notes'] ?? ''}'.isNotEmpty) Text('Repère : ${p['notes']}', style: const TextStyle(color: C.muted, fontSize: 13)),
                  ],
                ),
              ),
              if (phone != null) IconButton.filledTonal(tooltip: 'Appeler ${p['contact'] ?? ''}', onPressed: () => launchUrl(Uri.parse('tel:$phone')), icon: const Icon(Icons.call)),
            ],
          ),
          if (arrived && step?.arrival == true)
            const Padding(
              padding: EdgeInsets.only(top: 6),
              child: Text(
                'Destination atteinte : confirmez votre arrivée.',
                style: TextStyle(color: C.success, fontWeight: FontWeight.w700),
              ),
            ),
          if (sdkIssue != null)
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Text(sdkIssue!, style: const TextStyle(color: C.warn, fontSize: 13)),
            ),
          if (error != null)
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Text(error!, style: const TextStyle(color: C.error, fontSize: 13)),
            ),
          const SizedBox(height: 10),
          if (step != null)
            FilledButton(
              key: const Key('nav-primary'),
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52), backgroundColor: step.proof ? C.success : C.primary, foregroundColor: Colors.white),
              onPressed: busy ? null : _primary,
              child: busy ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)) : Text(step.label, style: const TextStyle(fontSize: 16)),
            ),
        ],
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
    return Scaffold(
      body: Stack(
        children: [
          Positioned.fill(
            child: gn.GoogleMapsNavigationView(
              initialNavigationUIEnabledPreference: gn.NavigationUIEnabledPreference.automatic,
              initialCameraPosition: gn.CameraPosition(
                target: gn.LatLng(latitude: t.latitude, longitude: t.longitude),
                zoom: 15,
              ),
              onViewCreated: (c) async {
                view = c;
                await c.setMapStyle(donigoMapStyle).catchError((_) {}); // style DoniGo du fond de carte (affichage seul)
                await c.setMyLocationEnabled(true);
                await _route();
              },
            ),
          ),
          Positioned(
            right: 12,
            bottom: 260,
            child: Column(
              children: [
                _fab(muted ? Icons.volume_off : Icons.volume_up, muted ? 'Activer le guidage vocal' : 'Couper le guidage vocal', _toggleMute),
                const SizedBox(height: 10),
                _fab(Icons.zoom_out_map, 'Vue d’ensemble', () => view?.showRouteOverview()),
                const SizedBox(height: 10),
                _fab(Icons.navigation, 'Recentrer', () => view?.followMyLocation(gn.CameraPerspective.tilted)),
              ],
            ),
          ),
          Positioned(left: 8, bottom: 260, child: _fab(Icons.arrow_back, 'Retour à la mission (la mission continue)', () => Navigator.of(context).maybePop())),
          Positioned(left: 0, right: 0, bottom: 0, child: SafeArea(top: false, child: _panel())),
        ],
      ),
    );
  }

  Widget _fab(IconData i, String tip, VoidCallback f) => Material(
    color: Colors.white,
    shape: const CircleBorder(),
    elevation: 3,
    child: IconButton(
      tooltip: tip,
      icon: Icon(i, color: C.primary),
      onPressed: f,
    ),
  );
}
