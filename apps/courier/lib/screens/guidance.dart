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

/// Bandeau des virages Google aux couleurs DoniGo (jour et nuit), textes et pictogrammes blancs.
const navHeaderStyle = gn.NavigationHeaderStylingOptions(
  primaryDayModeBackgroundColor: C.primary,
  secondaryDayModeBackgroundColor: Color(0xFF35102E),
  primaryNightModeBackgroundColor: C.primary,
  secondaryNightModeBackgroundColor: Color(0xFF35102E),
  largeManeuverIconColor: Colors.white,
  smallManeuverIconColor: Colors.white,
  nextStepTextColor: Colors.white,
  distanceValueTextColor: Colors.white,
  distanceUnitsTextColor: Colors.white,
  instructionsTextColor: Colors.white,
);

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
  Timer? poll, _overlayTimer;

  // tracé de guidage redessiné aux couleurs DoniGo (prune sur liseré blanc) par-dessus le tracé Google
  List<LatLng> _routePts = const [];
  gn.Polyline? _edge, _line;
  bool _drawing = false;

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
    _overlayTimer?.cancel();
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
        ..add(gn.GoogleMapsNavigator.setOnReroutingListener(() => mounted ? toast(context, 'Nouvel itinéraire calculé.') : null))
        ..add(gn.GoogleMapsNavigator.setOnRouteChangedListener(_loadOverlay));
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
      await _clearOverlay();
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
    await _loadOverlay();
    _overlayTimer ??= Timer.periodic(const Duration(seconds: 3), (_) => _drawOverlay());
    if (mounted) setState(() {});
  }

  /// Tracé de l'itinéraire Google en cours (après calcul ou recalcul), redessiné en prune.
  Future<void> _loadOverlay() async {
    try {
      final segs = await gn.GoogleMapsNavigator.getRouteSegments();
      _routePts = [
        for (final sg in segs)
          for (final p in sg.latLngs ?? const <gn.LatLng?>[])
            if (p != null) LatLng(p.latitude, p.longitude),
      ];
    } catch (_) {
      _routePts = const [];
    }
    await _drawOverlay();
  }

  /// Partie restante du tracé (depuis la position du livreur) : liseré blanc + ligne prune au-dessus du tracé Google.
  Future<void> _drawOverlay() async {
    final v = view;
    if (v == null || _drawing || !sessionReady || !movingStatus(status) || _routePts.length < 2) return;
    _drawing = true;
    try {
      final me = await v.getMyLocation();
      final pts = me == null ? _routePts : remainingRoute(LatLng(me.latitude, me.longitude), _routePts);
      final g = [
        for (final p in [if (me != null) LatLng(me.latitude, me.longitude), ...pts]) gn.LatLng(latitude: p.latitude, longitude: p.longitude),
      ];
      final edge = gn.PolylineOptions(points: g, strokeColor: Colors.white, strokeWidth: 22, zIndex: 50, strokeJointType: gn.StrokeJointType.round);
      final line = gn.PolylineOptions(points: g, strokeColor: C.primary, strokeWidth: 14, zIndex: 51, strokeJointType: gn.StrokeJointType.round);
      if (_edge == null || _line == null) {
        final r = await v.addPolylines([edge, line]);
        _edge = r.isNotEmpty ? r[0] : null;
        _line = r.length > 1 ? r[1] : null;
      } else {
        final r = await v.updatePolylines([_edge!.copyWith(options: edge), _line!.copyWith(options: line)]);
        if (r.length == 2) {
          _edge = r[0];
          _line = r[1];
        }
      }
    } catch (_) {
      // tracé Google seul (couleur d'origine) si la surcouche échoue
    } finally {
      _drawing = false;
    }
  }

  Future<void> _clearOverlay() async {
    _routePts = const [];
    final v = view;
    final l = [?_edge, ?_line];
    _edge = _line = null;
    if (v != null && l.isNotEmpty) await v.removePolylines(l).catchError((_) {});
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

  /// Panneau du bas : pleine largeur, collé aux bords et sous la barre système (aucune carte visible autour), compact en hauteur.
  Widget _panel() {
    final step = stepFor(status);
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
    return Scaffold(
      body: Stack(
        children: [
          Positioned.fill(
            child: gn.GoogleMapsNavigationView(
              initialNavigationUIEnabledPreference: gn.NavigationUIEnabledPreference.automatic,
              initialNavigationHeaderStylingOptions: navHeaderStyle,
              initialCameraPosition: gn.CameraPosition(
                target: gn.LatLng(latitude: t.latitude, longitude: t.longitude),
                zoom: 15,
              ),
              onViewCreated: (c) async {
                view = c;
                await c.setMapStyle(donigoMapStyle).catchError((_) {}); // style DoniGo du fond de carte (affichage seul)
                // bandeau des virages aux couleurs DoniGo ; barre Google du bas masquée (temps et distance dans le panneau)
                await c.setNavigationHeaderStylingOptions(navHeaderStyle).catchError((_) {});
                await c.setNavigationFooterEnabled(false).catchError((_) {});
                await c.setMyLocationEnabled(true);
                await _route();
              },
            ),
          ),
          Positioned(
            right: 12,
            bottom: 200,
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
          Positioned(left: 8, bottom: 200, child: _fab(Icons.arrow_back, 'Retour à la mission (la mission continue)', () => Navigator.of(context).maybePop())),
          Positioned(left: 0, right: 0, bottom: 0, child: _panel()),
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
