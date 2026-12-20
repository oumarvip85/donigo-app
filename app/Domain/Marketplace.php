<?php

namespace App\Domain;

use App\Models\Assignment;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\DeliveryRequest;
use App\Models\DeviceToken;
use App\Models\IntegrationConfig;
use App\Models\RequestGroup;
use App\Models\RequestOffer;
use App\Models\Shipment;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Geo;
use App\Support\Ledger;
use App\Support\OfferPush;
use App\Support\Platform;
use App\Support\Settings;
use App\Support\Tenant;
use App\Support\Vehicles;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Place de marché (D26, D49) : l'expéditeur propose un prix, la demande est diffusée d'un coup à tous les livreurs
 * éligibles dans le rayon maximum, du plus proche au plus éloigné ; les livreurs devenus disponibles ensuite la reçoivent
 * à la diffusion suivante. Acceptation, refus ou contre-offre (20 s) ; un seul gagnant (verrou + statut), offres retirées chez les autres.
 * Aucune adresse précise ni contact avant attribution.
 */
class Marketplace
{
    public const OPEN_OFFER = ['sent', 'countered'];

    /** Durée d'affichage d'une contre-offre chez l'expéditeur (D49). */
    public const COUNTER_TTL = 20;

    public static function cfg(): array
    {
        return Settings::get('marketplace');
    }

    public static function network(): ?DeliveryCompany
    {
        return DeliveryCompany::where('source', 'platform')->first();
    }

    /** Fonction disponible : activée par l'administration avec une commission renseignée (0 accepté). */
    public static function assertOpen(): array
    {
        $cfg = self::cfg();
        if (! $cfg['enabled'] || $cfg['commission_bps'] === null) {
            throw new DomainError('marketplace_closed', 'Les demandes de livraison ne sont pas encore ouvertes sur la plateforme.', 409);
        }

        return $cfg;
    }

    /**
     * Distance du trajet (D50) : distance routière du service cartographique, sinon à vol d'oiseau ; mise en cache 30 min
     * pour que le devis affiché et le contrôle à l'envoi donnent le même résultat.
     */
    public static function tripDistance(?float $fLat, ?float $fLng, ?float $tLat, ?float $tLng): ?array
    {
        if ($fLat === null || $fLng === null || $tLat === null || $tLng === null) {
            return null;
        }
        $k = 'mk:trip:'.round($fLat, 5).','.round($fLng, 5).'>'.round($tLat, 5).','.round($tLng, 5);

        return Cache::remember($k, 1800, function () use ($fLat, $fLng, $tLat, $tLng) {
            try {
                $r = Geo::route($fLat, $fLng, $tLat, $tLng);
                if (($r['distance_m'] ?? 0) > 0) {
                    return ['distance_m' => (int) $r['distance_m'], 'source' => 'road'];
                }
            } catch (\Throwable) {
                // service cartographique indisponible ou non configuré : distance à vol d'oiseau
            }

            return ['distance_m' => (int) round(Dispatch::haversine($fLat, $fLng, $tLat, $tLng)), 'source' => 'crow'];
        });
    }

    /** D51 : prix minimum selon les règles du super administrateur (distance et véhicule), jamais sous le minimum général. */
    public static function minPriceFor(?int $distanceM, ?string $vehicle = null): int
    {
        $min = (int) (self::cfg()['min_price_xof'] ?? 0);
        if ($distanceM === null) {
            return $min;
        }

        return max($min, (int) (Vehicles::minPrice($distanceM, $vehicle) ?? 0));
    }

    public static function quote(?float $fLat, ?float $fLng, ?float $tLat, ?float $tLng, ?string $vehicle = null): array
    {
        $trip = self::tripDistance($fLat, $fLng, $tLat, $tLng);

        return ['distance_m' => $trip['distance_m'] ?? null, 'distance_source' => $trip['source'] ?? null, 'min_price_xof' => self::minPriceFor($trip['distance_m'] ?? null, $vehicle), 'step_xof' => 100,
            'vehicle_type' => $vehicle];
    }

    /** Minimum applicable maintenant à une demande (règles en vigueur : un changement du super administrateur s'applique immédiatement). */
    public static function currentMin(DeliveryRequest $r): int
    {
        return $r->trip_distance_m !== null ? self::minPriceFor((int) $r->trip_distance_m, $r->vehicle_type) : (int) (self::cfg()['min_price_xof'] ?? 0);
    }

    private static function assertMinimum(int $price, int $min): void
    {
        if ($min && $price < $min) {
            throw DomainError::rule('price_too_low', 'Prix minimum pour ce trajet : '.number_format($min, 0, ',', ' ').' F CFA.');
        }
    }

    public static function create(User $sender, string $ownerType, int $ownerId, array $d, bool $advance = true): DeliveryRequest
    {
        $cfg = self::assertOpen();
        $q = self::quote(isset($d['pickup_lat']) ? (float) $d['pickup_lat'] : null, isset($d['pickup_lng']) ? (float) $d['pickup_lng'] : null,
            isset($d['dropoff_lat']) ? (float) $d['dropoff_lat'] : null, isset($d['dropoff_lng']) ? (float) $d['dropoff_lng'] : null, $d['vehicle_type'] ?? null);
        self::assertMinimum((int) $d['proposed_price_xof'], $q['min_price_xof']);
        $d += ['trip_distance_m' => $q['distance_m'], 'trip_distance_source' => $q['distance_source'], 'min_price_xof' => $q['min_price_xof'] ?: null];
        if ($d['payment_mode'] === 'prepaid' && ! IntegrationConfig::where('key', 'payments.aggregator')->where('status', 'active')->exists()) {
            throw DomainError::rule('payment_unavailable', 'Le paiement avant expédition n\'est pas encore disponible : choisissez un paiement en espèces.');
        }
        $scheduled = ($d['scheduled_at'] ?? null) ? Carbon::parse($d['scheduled_at']) : null;
        if ($scheduled && $scheduled->lt(now()->addMinutes((int) $cfg['booking_min_minutes']))) {
            throw DomainError::rule('too_soon', 'Une livraison programmée doit être prévue au moins '.$cfg['booking_min_minutes'].' minutes à l\'avance.');
        }
        $req = DB::transaction(function () use ($sender, $ownerType, $ownerId, $d, $cfg, $scheduled) {
            $r = DeliveryRequest::create($d + [
                'reference' => Platform::reference('DEM', 'delivery_requests'),
                'sender_user_id' => $sender->id, 'owner_type' => $ownerType, 'owner_id' => $ownerId,
                'status' => 'searching', 'mode' => $scheduled ? 'scheduled' : 'now', 'scheduled_at' => $scheduled,
                'next_wave_at' => now(),
                // programmée : recherche jusqu'à 30 min avant l'heure ; immédiate : durée de recherche configurée
                'expires_at' => $scheduled ? $scheduled->copy()->subMinutes(30) : now()->addMinutes((int) $cfg['search_minutes']),
            ]);
            Platform::audit($sender, 'request.created', 'delivery_request', $r->public_id, after: ['mode' => $r->mode, 'price' => $r->proposed_price_xof, 'payment' => $r->payment_mode], role: '—');
            Platform::emit('request.created', 'delivery_request', $r->public_id);

            return $r;
        });

        return $advance ? self::advance($req) : $req;
    }

    /** Fait progresser une demande : expirations, nouvelle vague si due. Idempotent. */
    public static function advance(DeliveryRequest $req): DeliveryRequest
    {
        return DB::transaction(function () use ($req) {
            $r = DeliveryRequest::lockForUpdate()->find($req->id);
            if ($r->status !== 'searching' || ($r->group_id && $r->group_position > 1)) {
                return $r; // colis d'un envoi groupé : diffusé et attribué avec le premier colis du groupe
            }
            RequestOffer::where('request_id', $r->id)->whereIn('status', self::OPEN_OFFER)->where('expires_at', '<=', now())->update(['status' => 'expired']);
            if ($r->expires_at && $r->expires_at->lte(now())) {
                $r->update(['status' => 'expired', 'version' => $r->version + 1]);
                RequestOffer::where('request_id', $r->id)->whereIn('status', self::OPEN_OFFER)->update(['status' => 'withdrawn']);
                if ($g = $r->group_id ? RequestGroup::find($r->group_id) : null) {
                    DeliveryRequest::where('group_id', $g->id)->where('status', 'searching')->update(['status' => 'expired']);
                    $g->update(['status' => 'expired', 'version' => $g->version + 1]);
                    Tenant::notifyUser($r->sender, 'request', 'Aucun livreur trouvé pour l\'envoi groupé '.$g->reference, 's:/groupes/'.$g->public_id, 'Vous pouvez relancer l\'envoi, éventuellement avec un autre prix.');
                } else {
                    Tenant::notifyUser($r->sender, 'request', 'Aucun livreur trouvé pour '.$r->reference, 's:/demandes/'.$r->public_id, 'Vous pouvez relancer la demande, éventuellement avec un autre prix.');
                }
                Platform::emit('request.expired', 'delivery_request', $r->public_id);

                return $r;
            }
            if ($r->next_wave_at && $r->next_wave_at->gt(now())) {
                return $r;
            }
            $cfg = self::cfg();
            $ring = self::ring($r, $cfg, $r->wave + 1);
            $radius = $ring['radius_m'];
            $ttl = (int) ($r->mode === 'scheduled' ? max((int) $cfg['offer_ttl_seconds'], 600) : $cfg['offer_ttl_seconds']);
            if ($ring['progressive']) {
                // élargissement : les livreurs plus proches déjà sollicités gardent l'offre ouverte (leur téléphone continue de sonner)
                $until = now()->addSeconds($ttl);
                $open = RequestOffer::where(['request_id' => $r->id, 'status' => 'sent'])->where('expires_at', '<', $until);
                \App\Models\PushAttempt::whereIn('request_offer_id', (clone $open)->pluck('id'))->whereIn('status', \App\Support\OfferPush::OPEN)->update(['expires_at' => $until]);
                $open->update(['expires_at' => $until]);
                // élargissement en cours : le téléphone des livreurs plus proches sonne de nouveau (sans réponse ni ouverture de leur part)
                if (! self::ring($r, $cfg, max(1, (int) $r->wave))['final']) {
                    RequestOffer::where(['request_id' => $r->id, 'status' => 'sent'])->with('courier')->get()
                        ->each(fn ($o) => OfferPush::reRing($o, $r->wave + 1, min($ttl, 120), (int) $cfg['ring_seconds']));
                }
            }
            // diffusion du plus proche au plus éloigné (ordre d'envoi des notifications) ; sans position récente (zone seule) : au dernier cercle
            $picked = collect(self::eligible($r, $cfg))->filter(fn ($c) => $c['distance_m'] === null ? ($ring['final'] && $c['zone_match']) : $c['distance_m'] <= $radius);
            foreach ($picked as $c) {
                $offer = RequestOffer::create(['request_id' => $r->id, 'courier_id' => $c['courier']->id, 'wave' => $r->wave + 1, 'distance_m' => $c['distance_m'], 'match_basis' => $c['basis'], 'status' => 'sent',
                    'expires_at' => now()->addSeconds($ttl)]);
                if ($c['courier']->user) {
                    [$route, $total] = self::offerSummary($r);
                    Tenant::notifyUser($c['courier']->user, 'offer', ($r->station ? 'Expédition du colis en gare : ' : ($r->mode === 'scheduled' ? 'Réservation proposée : ' : 'Nouvelle demande : ')).$route,
                        null, number_format($total, 0, ',', ' ').' F CFA');
                }
                OfferPush::enqueue($offer->setRelation('courier', $c['courier']));
            }
            $r->update(['wave' => $r->wave + 1, 'next_wave_at' => now()->addSeconds($ring['final'] ? (int) $cfg['wave_seconds'] : (int) $cfg['ring_seconds'])]);

            return $r->fresh();
        });
    }

    /**
     * Cercle de diffusion d'une vague : demande immédiate avec diffusion par cercles = ring_start_km + (vague − 1) × ring_step_km, borné au rayon maximum ;
     * sinon (réservation, réglage désactivé) tout le rayon maximum d'un coup. final : rayon maximum atteint (livreurs ciblés par zone inclus, rythme normal).
     */
    public static function ring(DeliveryRequest $r, array $cfg, int $wave): array
    {
        $max = (float) $cfg['max_radius_km'] * 1000;
        if ($r->mode !== 'now' || empty($cfg['ring_enabled'])) {
            return ['progressive' => false, 'radius_m' => $max, 'final' => true];
        }
        $radius = min($max, ((float) $cfg['ring_start_km'] + max(0, $wave - 1) * (float) $cfg['ring_step_km']) * 1000);

        return ['progressive' => true, 'radius_m' => $radius, 'final' => $radius >= $max];
    }

    /**
     * Livreurs éligibles non encore sollicités, du plus proche au plus éloigné du point de collecte (D52).
     * Immédiate : (a) en ligne avec position récente dans le rayon, ou (b) alertes d'offres activées, session mobile valide,
     * téléphone inscrit aux notifications et commune de collecte parmi ses zones de travail — même application fermée ou « hors ligne ».
     * Une position ancienne n'est jamais présentée comme actuelle : ciblage par zone, distance inconnue.
     * Programmée : accepte les réservations (règles existantes).
     */
    public static function eligible(DeliveryRequest $r, array $cfg): array
    {
        $already = RequestOffer::where('request_id', $r->id)->pluck('courier_id');
        $q = CourierProfile::query()->where('status', 'approved')->where('marketplace', true)->where('marketplace_opt_in', true)->whereNull('restricted_at')->whereNull('suspended_at')
            ->whereNotIn('id', $already)->whereHas('company', fn ($w) => $w->where('status', 'approved'))->with('user:id,name');
        if ($r->owner_type === 'customer') {
            $q->whereHas('user', fn ($w) => $w->where('id', '!=', $r->sender_user_id)); // pas d'auto-attribution
        }
        if ($r->mode !== 'now') {
            $q->where('accepts_bookings', true);
        } else {
            $q->where(fn ($w) => $w->where('available', true)->orWhere('receives_offers', true));
        }
        if ($r->vehicle_type) {
            $q->where('vehicle', $r->vehicle_type); // seuls les livreurs du véhicule demandé sont sollicités
        }
        $loads = self::activeJobs();
        $rows = $q->get();
        $userIds = $rows->pluck('user_id')->all();
        // session mobile livreur encore valide (jamais de notification à un compte déconnecté)
        $signedIn = DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $userIds)
            ->where('name', 'like', 'l:%')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))->pluck('tokenable_id')->flip();
        $withDevice = DeviceToken::whereIn('user_id', $userIds)->where('app', 'courier')->pluck('user_id')->flip();
        $pickup = self::zoneKey($r->pickup_commune);
        $radius = (float) $cfg['max_radius_km'] * 1000;
        $out = [];
        foreach ($rows as $c) {
            if ($r->mode === 'now' && (int) ($loads[$c->id] ?? 0) >= (int) $cfg['max_active_missions']) {
                continue;
            }
            $pos = Dispatch::lastPosition($c->id);
            $fresh = $pos && $pos->recorded_at->gte(now()->subMinutes((int) $cfg['gps_stale_minutes']));
            $dist = ($fresh && $r->pickup_lat !== null) ? Dispatch::haversine((float) $pos->lat, (float) $pos->lng, (float) $r->pickup_lat, (float) $r->pickup_lng) : null;
            $zoneMatch = $pickup !== '' && in_array($pickup, self::zonesOf($c), true);
            if ($r->mode !== 'now') {
                $out[] = ['courier' => $c, 'distance_m' => $dist, 'zone_match' => $zoneMatch, 'basis' => $dist !== null ? 'gps' : 'zone'];

                continue;
            }
            $reachable = isset($signedIn[$c->user_id]) && isset($withDevice[$c->user_id]);
            if ($c->available && $dist !== null && $dist <= $radius) {
                $out[] = ['courier' => $c, 'distance_m' => $dist, 'zone_match' => $zoneMatch, 'basis' => 'gps'];
            } elseif ($c->receives_offers && $reachable && $dist !== null && $dist <= $radius) {
                $out[] = ['courier' => $c, 'distance_m' => $dist, 'zone_match' => $zoneMatch, 'basis' => 'gps'];
            } elseif ($c->receives_offers && $reachable && $zoneMatch) {
                $out[] = ['courier' => $c, 'distance_m' => null, 'zone_match' => true, 'basis' => 'zone']; // proximité non vérifiée
            }
        }
        usort($out, fn ($a, $b) => ($a['distance_m'] ?? PHP_INT_MAX) <=> ($b['distance_m'] ?? PHP_INT_MAX));

        return $out;
    }

    /** Commune normalisée pour comparer zones et adresses (« Port-Bouët » = « port bouet »). */
    public static function zoneKey(?string $z): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii((string) $z))));
    }

    /** Zones de travail déclarées par le livreur (et sa zone principale historique). */
    public static function zonesOf(CourierProfile $c): array
    {
        return array_values(array_filter(array_unique(array_map(fn ($z) => self::zoneKey($z), array_merge((array) ($c->work_zones ?? []), [$c->zone])))));
    }

    /** Progression des demandes en recherche et rappels (cron chaque minute + lectures, limité à toutes les 5 s). */
    public static function tick(bool $force = false): void
    {
        if (! $force && ! Cache::add('marketplace:tick', 1, 5)) {
            return;
        }
        DeliveryRequest::where('status', 'searching')->where(fn ($w) => $w->whereNull('group_id')->orWhere('group_position', 1))
            ->where(fn ($w) => $w->where('next_wave_at', '<=', now())->orWhere('expires_at', '<=', now()))
            ->orderBy('id')->limit(100)->get()->each(fn ($r) => self::advance($r));
        RequestOffer::where('status', 'countered')->where('expires_at', '<=', now())->update(['status' => 'expired']);
        self::reminders();
    }

    // ---------- livreur ----------

    public static function respond(RequestOffer $offer, CourierProfile $c, string $action, ?int $price = null, ?array $prices = null): DeliveryRequest
    {
        if ($offer->courier_id !== $c->id) {
            throw DomainError::forbidden('not_your_offer', 'Offre non destinée à ce livreur.');
        }

        return DB::transaction(function () use ($offer, $c, $action, $price, $prices) {
            $r = DeliveryRequest::lockForUpdate()->find($offer->request_id);
            $o = RequestOffer::lockForUpdate()->find($offer->id);
            if ($action === 'accept' && $o->status === 'accepted') {
                return $r; // répétition après coupure réseau : même résultat que la première acceptation, aucune double affectation
            }
            if ($r->status !== 'searching') {
                throw DomainError::conflict('request_closed', $r->status === 'matched' ? 'Un autre livreur a déjà pris cette demande.' : 'Demande clôturée.');
            }
            if ($o->status !== 'sent' || $o->expires_at->lte(now())) {
                throw DomainError::conflict('offer_expired', 'Cette offre n\'est plus disponible.');
            }
            if ($action === 'decline') {
                $o->update(['status' => 'declined', 'responded_at' => now()]);

                return $r;
            }
            self::assertCourierCanTake($c, $r);
            if ($action === 'counter') {
                $perParcel = null;
                if ($r->group_id && $prices) {
                    // envoi groupé : prix colis par colis ; un colis peut rester au prix de l'expéditeur, aucun en dessous
                    $members = DeliveryRequest::where('group_id', $r->group_id)->where('status', 'searching')->get();
                    if (array_diff(array_keys($prices), $members->pluck('public_id')->all()) || count($prices) !== $members->count()) {
                        throw DomainError::rule('bad_prices', 'Indiquez un prix pour chaque colis de l\'envoi groupé.');
                    }
                    foreach ($members as $m) {
                        if ((int) $prices[$m->public_id] < (int) $m->proposed_price_xof) {
                            throw DomainError::rule('counter_too_low', 'Le prix d\'un colis ne peut pas être inférieur au prix de l\'expéditeur ('.number_format((int) $m->proposed_price_xof, 0, ',', ' ').' F CFA).');
                        }
                    }
                    $perParcel = array_map('intval', $prices);
                    $price = array_sum($perParcel);
                }
                if (! $price || $price <= self::groupTotal($r)) {
                    throw DomainError::rule('counter_too_low', 'La contre-offre doit être supérieure au prix proposé.');
                }
                $o->update(['status' => 'countered', 'counter_price_xof' => $price, 'counter_prices' => $perParcel, 'responded_at' => now(), 'expires_at' => now()->addSeconds(self::COUNTER_TTL)]);
                Tenant::notifyUser($r->sender, 'request', 'Contre-offre pour '.$r->reference, 's:/demandes/'.$r->public_id, number_format($price, 0, ',', ' ').' F CFA proposés par un livreur');
                Platform::emit('request.countered', 'delivery_request', $r->public_id);

                return $r;
            }

            return self::match($r, $o, $c, self::groupTotal($r));
        });
    }

    private static function assertCourierCanTake(CourierProfile $c, DeliveryRequest $r): void
    {
        $c->refresh();
        if ($c->status !== 'approved' || ! $c->marketplace || ! $c->marketplace_opt_in || $c->restricted_at || $c->suspended_at) {
            throw DomainError::forbidden('courier_not_allowed', 'Votre compte ne peut pas prendre de demande actuellement.');
        }
        if (ArticleCod::overdue($c) > 0) {
            throw DomainError::rule('article_overdue', 'Remettez d\'abord aux vendeurs les sommes d\'articles encaissées (menu « Sommes à remettre »).');
        }
        if ($r->vehicle_type && $c->vehicle !== $r->vehicle_type) {
            throw DomainError::rule('wrong_vehicle', 'Cette demande requiert un autre type de véhicule.');
        }
        if ($r->mode === 'now') {
            if (! $c->available && ! $c->receives_offers) {
                throw DomainError::rule('offline', 'Passez en ligne pour accepter une demande.');
            }
            if ((int) (self::activeJobs($c->id)[$c->id] ?? 0) >= (int) self::cfg()['max_active_missions']) {
                throw DomainError::rule('busy', 'Terminez votre mission en cours avant d\'en accepter une autre.');
            }
        }
    }

    // ---------- expéditeur ----------

    public static function acceptCounter(DeliveryRequest $req, RequestOffer $offer, User $by): DeliveryRequest
    {
        return DB::transaction(function () use ($req, $offer, $by) {
            $r = DeliveryRequest::lockForUpdate()->find($req->id);
            $o = RequestOffer::lockForUpdate()->find($offer->id);
            if ($o->request_id !== $r->id) {
                throw DomainError::forbidden('not_your_offer', 'Contre-offre inconnue.');
            }
            if ($r->status !== 'searching') {
                throw DomainError::conflict('request_closed', 'Demande déjà attribuée ou clôturée.');
            }
            if ($o->status !== 'countered' || $o->expires_at->lte(now())) {
                throw DomainError::conflict('offer_expired', 'Cette contre-offre a expiré.');
            }
            $c = CourierProfile::findOrFail($o->courier_id);
            try {
                self::assertCourierCanTake($c, $r);
            } catch (DomainError $e) {
                $o->update(['status' => 'withdrawn']);
                throw DomainError::conflict('courier_unavailable', 'Ce livreur n\'est plus disponible.');
            }
            Platform::audit($by, 'request.counter_accepted', 'delivery_request', $r->public_id, after: ['price' => $o->counter_price_xof], role: '—');

            return self::match($r, $o, $c, (int) $o->counter_price_xof);
        });
    }

    /** L'expéditeur écarte une contre-offre : elle disparaît de son écran, le livreur n'est plus sollicité pour cette demande. */
    public static function rejectCounter(DeliveryRequest $req, RequestOffer $offer, User $by): DeliveryRequest
    {
        return DB::transaction(function () use ($req, $offer, $by) {
            $r = DeliveryRequest::lockForUpdate()->find($req->id);
            $o = RequestOffer::lockForUpdate()->find($offer->id);
            if ($o->request_id !== $r->id) {
                throw DomainError::forbidden('not_your_offer', 'Contre-offre inconnue.');
            }
            if ($o->status !== 'countered') {
                throw DomainError::conflict('offer_expired', 'Cette contre-offre n\'est plus affichée.');
            }
            $o->update(['status' => 'rejected']);
            Platform::audit($by, 'request.counter_rejected', 'delivery_request', $r->public_id, after: ['price' => $o->counter_price_xof], role: '—');
            if ($c = CourierProfile::with('user')->find($o->courier_id)) {
                $c->user && Tenant::notifyUser($c->user, 'offer', 'Contre-offre refusée', null, $r->pickup_commune.' → '.$r->dropoff_commune.' : '.number_format($o->counter_price_xof, 0, ',', ' ').' F CFA');
            }

            return $r;
        });
    }

    /** Contre-offres encore affichées chez l'expéditeur : son prix est alors verrouillé (D49). */
    public static function pendingCounters(DeliveryRequest $r): int
    {
        return RequestOffer::where('request_id', $r->id)->where('status', 'countered')->where('expires_at', '>', now())->count();
    }

    /** Nouveau prix (hausse ou baisse) ou relance d'une demande expirée. */
    public static function raise(DeliveryRequest $req, int $price, User $by): DeliveryRequest
    {
        $r = DB::transaction(function () use ($req, $price, $by) {
            $r = DeliveryRequest::lockForUpdate()->find($req->id);
            if ($r->group_id) {
                throw DomainError::rule('group_request', 'Colis d\'un envoi groupé : modifiez le prix depuis l\'envoi groupé.');
            }
            if (! in_array($r->status, ['searching', 'expired'], true)) {
                throw DomainError::conflict('request_closed', 'Demande déjà attribuée ou annulée.');
            }
            $cfg = self::cfg();
            if ($r->status === 'searching' && self::pendingCounters($r) > 0) {
                throw DomainError::conflict('counters_pending', 'Des propositions de livreurs sont affichées : acceptez-les, refusez-les ou attendez leur fin avant de changer votre prix.');
            }
            if ($price === (int) $r->proposed_price_xof && $r->status === 'searching') {
                throw DomainError::rule('price_unchanged', 'Choisissez un prix différent du prix actuel.');
            }
            self::assertMinimum($price, self::currentMin($r));
            $before = $r->proposed_price_xof;
            $extra = [];
            if ($r->status === 'expired') { // relance : nouvelle recherche complète
                if ($r->mode === 'scheduled' && $r->scheduled_at->lt(now()->addMinutes((int) $cfg['booking_min_minutes']))) {
                    throw DomainError::rule('too_soon', 'Heure programmée trop proche : créez une nouvelle demande.');
                }
                RequestOffer::where('request_id', $r->id)->whereIn('status', ['declined', 'expired', 'withdrawn', 'rejected'])->delete();
                $extra = ['status' => 'searching', 'wave' => 0, 'expires_at' => $r->mode === 'scheduled' ? $r->scheduled_at->copy()->subMinutes(30) : now()->addMinutes((int) $cfg['search_minutes'])];
            } else {
                // les livreurs ayant refusé, laissé expirer ou vu leur contre-offre écartée sont sollicités de nouveau au nouveau prix
                RequestOffer::where('request_id', $r->id)->whereIn('status', ['declined', 'expired', 'rejected'])->delete();
            }
            $r->update($extra + ['proposed_price_xof' => $price, 'next_wave_at' => now(), 'version' => $r->version + 1]);
            Platform::audit($by, 'request.price_raised', 'delivery_request', $r->public_id, ['price' => $before], ['price' => $price], role: '—');

            return $r;
        });

        return self::advance($r);
    }

    public static function cancel(DeliveryRequest $req, User $by, string $reason): DeliveryRequest
    {
        $r = DB::transaction(function () use ($req, $by, $reason) {
            $r = DeliveryRequest::lockForUpdate()->find($req->id);
            if (! in_array($r->status, ['searching', 'expired', 'matched'], true)) {
                throw DomainError::conflict('request_closed', 'Demande déjà annulée.');
            }
            if ($r->group_id && $r->status !== 'matched') {
                throw DomainError::rule('group_request', 'Colis d\'un envoi groupé en recherche : annulez l\'envoi groupé.');
            }
            if ($r->status === 'matched') {
                $s = Shipment::findOrFail($r->shipment_id);
                if (! in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true)) {
                    throw DomainError::conflict('too_late', 'Le colis est déjà collecté : annulation impossible, contactez l\'assistance.');
                }
                ShipmentFlow::cancel($s, $by, $reason);
                if ($c = CourierProfile::find($r->matched_courier_id)) {
                    $c->user && Tenant::notifyUser($c->user, 'mission', 'Course '.$s->reference.' annulée par l\'expéditeur', null, $reason);
                }
            }
            RequestOffer::where('request_id', $r->id)->whereIn('status', self::OPEN_OFFER)->update(['status' => 'withdrawn']);
            $r->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'version' => $r->version + 1]);
            Platform::audit($by, 'request.cancelled', 'delivery_request', $r->public_id, reason: $reason, role: '—');

            return $r;
        });

        return $r;
    }

    // ---------- attribution ----------

    /** Crée la mission dans l'entreprise du livreur (réseau plateforme pour un indépendant). Appelé sous verrou. */
    private static function match(DeliveryRequest $r, RequestOffer $o, CourierProfile $c, int $price): DeliveryRequest
    {
        if ($r->group_id) {
            return self::matchGroup($r, $o, $c, $price);
        }
        $s = self::createShipment($r, $c, $price, (string) random_int(100000, 999999));
        $o->update(['status' => 'accepted', 'responded_at' => now()]);
        RequestOffer::where('request_id', $r->id)->where('id', '!=', $o->id)->whereIn('status', self::OPEN_OFFER)->update(['status' => 'withdrawn']);
        $r->update(['status' => 'matched', 'agreed_price_xof' => $price, 'shipment_id' => $s->id, 'matched_courier_id' => $c->id, 'version' => $r->version + 1]);
        Tenant::notifyUser($r->sender, 'request', 'Livreur trouvé pour '.$r->reference, 's:/demandes/'.$r->public_id, ($c->user?->name ?? 'Un livreur').' — '.number_format($price, 0, ',', ' ').' F CFA');
        Tenant::notify($c->company_id, 'missions.read', 'shipment', 'Course acceptée par '.($c->user?->name ?? 'un livreur').' : '.$s->reference, '/pro/missions/'.$s->public_id, 'mk:'.$s->id);
        Platform::emit('request.matched', 'delivery_request', $r->public_id, $c->company_id, ['shipment' => $s->public_id]);
        self::bookingMails($r, $c, $price, $s->reference);

        return $r->fresh();
    }

    /** Envoi groupé : tous les colis attribués au même livreur, un code de collecte commun, prix répartis (contre-offre au prorata). */
    private static function matchGroup(DeliveryRequest $lead, RequestOffer $o, CourierProfile $c, int $total): DeliveryRequest
    {
        $g = RequestGroup::lockForUpdate()->findOrFail($lead->group_id);
        $members = DeliveryRequest::where('group_id', $g->id)->where('status', 'searching')->orderBy('group_position')->lockForUpdate()->get();
        $per = (array) ($o->counter_prices ?? []);
        $prices = $per && (int) $o->counter_price_xof === $total && $members->every(fn ($m) => isset($per[$m->public_id]))
            ? $members->mapWithKeys(fn ($m) => [$m->id => (int) $per[$m->public_id]])->all() // contre-offre colis par colis du livreur
            : self::split($members->pluck('proposed_price_xof', 'id')->map(fn ($p) => (int) $p)->all(), $total);
        $code = (string) random_int(100000, 999999);
        $n = $members->count();
        $order = [];
        foreach ($members as $i => $m) {
            $s = self::createShipment($m, $c, $prices[$m->id], $code, ['id' => $g->public_id, 'reference' => $g->reference, 'count' => $n, 'position' => $i + 1], $g->id);
            $m->update(['status' => 'matched', 'agreed_price_xof' => $prices[$m->id], 'shipment_id' => $s->id, 'matched_courier_id' => $c->id, 'version' => $m->version + 1]);
            $order[] = $s->public_id;
        }
        $o->update(['status' => 'accepted', 'responded_at' => now()]);
        RequestOffer::where('request_id', $lead->id)->where('id', '!=', $o->id)->whereIn('status', self::OPEN_OFFER)->update(['status' => 'withdrawn']);
        $g->update(['status' => 'matched', 'matched_courier_id' => $c->id, 'stop_order' => $order, 'version' => $g->version + 1]);
        Tenant::notifyUser($lead->sender, 'request', 'Livreur trouvé pour l\'envoi groupé '.$g->reference, 's:/groupes/'.$g->public_id, ($c->user?->name ?? 'Un livreur').' — '.$n.' colis, '.number_format($total, 0, ',', ' ').' F CFA');
        Tenant::notify($c->company_id, 'missions.read', 'shipment', 'Envoi groupé accepté par '.($c->user?->name ?? 'un livreur').' : '.$g->reference.' ('.$n.' colis)', '/pro/missions', 'mkg:'.$g->id);
        Platform::emit('request_group.matched', 'request_group', $g->public_id, $c->company_id, ['count' => $n]);
        self::bookingMails($lead, $c, $total, $g->reference);

        return $lead->fresh();
    }

    /** Répartition d'un total sur des prix (au prorata, entiers, reste sur le plus gros) ; total égal à la somme : prix inchangés. */
    public static function split(array $prices, int $total): array
    {
        $sum = array_sum($prices);
        if ($sum === $total || $sum === 0) {
            return $prices;
        }
        $out = array_map(fn ($p) => intdiv($p * $total, $sum), $prices);
        $out[array_search(max($prices), $prices, true)] += $total - array_sum($out);

        return $out;
    }

    /** Prix total proposé : le colis seul, ou tous les colis encore en recherche de l'envoi groupé. */
    public static function groupTotal(DeliveryRequest $r): int
    {
        return $r->group_id ? (int) DeliveryRequest::where('group_id', $r->group_id)->where('status', 'searching')->sum('proposed_price_xof') : (int) $r->proposed_price_xof;
    }

    /** Résumé d'offre (notification, push) : trajet et prix ; pour un envoi groupé, nombre de colis et communes de livraison. */
    public static function offerSummary(DeliveryRequest $r): array
    {
        if (! $r->group_id) {
            $st = $r->station; // expédition vers l'intérieur : colis à déposer en gare
            $to = $st ? 'gare '.$st['company'].' (vers '.$st['city'].')' : $r->dropoff_commune;

            return [$r->pickup_commune.' → '.$to, (int) $r->proposed_price_xof];
        }
        $m = DeliveryRequest::where('group_id', $r->group_id)->where('status', 'searching')->get(['dropoff_commune', 'proposed_price_xof']);

        return [$m->count().' livraisons, '.$r->pickup_commune.' → '.$m->pluck('dropoff_commune')->unique()->implode(', '), (int) $m->sum('proposed_price_xof')];
    }

    /** Missions en cours par livreur ; un envoi groupé compte pour une seule mission. */
    public static function activeJobs(?int $courierId = null): array
    {
        return Assignment::query()->whereNotNull('assignments.active_shipment_id')->when($courierId, fn ($q) => $q->where('assignments.courier_id', $courierId))
            ->join('shipments', 'shipments.id', '=', 'assignments.active_shipment_id')
            // colis à rendre « au prochain passage » : le livreur reste libre de prendre d'autres courses
            ->whereRaw("not (shipments.status = 'RETURN_PENDING' and json_extract(shipments.snapshot, '$.return.mode') = 'later')")
            // course programmée pas encore commencée : le livreur reste libre jusqu'à son départ vers la collecte
            ->whereRaw("not (shipments.status = 'ASSIGNED' and shipments.service = 'scheduled')")
            ->selectRaw('assignments.courier_id, count(distinct case when shipments.request_group_id is null then shipments.id else -shipments.request_group_id end) n')
            ->groupBy('assignments.courier_id')->pluck('n', 'courier_id')->map(fn ($n) => (int) $n)->all();
    }

    private static function createShipment(DeliveryRequest $r, CourierProfile $c, int $price, string $pickupCode, ?array $group = null, ?int $groupId = null): Shipment
    {
        $cfg = self::cfg();
        $s = Shipment::create([
            'reference' => Platform::reference('LIV', 'shipments'), 'pickup_code' => $pickupCode, 'request_group_id' => $groupId,
            'owner_type' => $r->owner_type, 'owner_id' => $r->owner_id, 'company_id' => $c->company_id, 'courier_id' => $c->id,
            'status' => 'ASSIGNED', 'service' => $r->mode === 'scheduled' ? 'scheduled' : 'on_demand',
            'origin_label' => $r->pickup_label, 'destination_label' => $r->dropoff_label,
            'origin_commune' => $r->pickup_commune, 'destination_commune' => $r->dropoff_commune, 'zone' => $r->pickup_commune,
            'origin_lat' => $r->pickup_lat, 'origin_lng' => $r->pickup_lng, 'dest_lat' => $r->dropoff_lat, 'dest_lng' => $r->dropoff_lng,
            'sender_name' => $r->pickup_contact, 'sender_phone' => $r->pickup_phone, 'recipient_name' => $r->recipient_name, 'recipient_phone' => $r->recipient_phone,
            'weight_g' => $r->weight_g, 'price_xof' => $price, 'payment_status' => $r->payment_mode === 'prepaid' ? 'awaiting' : 'cash_due',
            'content_label' => $r->parcel_description,
            'due_at' => $r->scheduled_at,
            // article payé à la livraison : encaissé auprès du destinataire, remis au vendeur
            'cod_amount_xof' => (int) $r->article_xof, 'cod_status' => (int) $r->article_xof > 0 ? 'expected' : 'none',
            'snapshot' => ['marketplace' => true, 'request' => $r->public_id, 'payment_mode' => $r->payment_mode, 'commission_bps' => (int) $cfg['commission_bps'],
                'parcel' => ['size' => $r->parcel_size, 'fragile' => $r->fragile, 'description' => $r->parcel_description],
                'pickup_notes' => $r->pickup_notes, 'dropoff_notes' => $r->dropoff_notes, 'proof_policy' => $r->delivery_code ? ['photo', 'otp'] : ['photo'], 'scheduled_at' => $r->scheduled_at?->toIso8601String(),
                'content_category' => $r->content_category, 'declared_value_xof' => $r->declared_value_xof] + array_filter(['station' => Station::snapshot($r), 'group' => $group]),
            'delivery_otp_hash' => $r->delivery_code ? Hash::make(Crypt::decryptString($r->delivery_code)) : null,
        ]);
        ShipmentFlow::event($s, 'created', null, 'ASSIGNED', 'courier', $c->id, 'Demande '.$r->reference.' acceptée à '.$price.' F CFA'.($group ? ' (envoi groupé '.$group['reference'].')' : ''));
        Assignment::create(['shipment_id' => $s->id, 'company_id' => $c->company_id, 'courier_id' => $c->id, 'kind' => 'delivery', 'status' => 'active', 'active_shipment_id' => $s->id,
            'reason' => 'Demande ouverte '.$r->reference]);

        return $s;
    }

    private static function bookingMails(DeliveryRequest $r, CourierProfile $c, int $price, string $ref): void
    {
        if ($r->mode === 'scheduled') {
            self::mail($r->sender, 'Réservation confirmée '.$r->reference, 'Votre livraison programmée le '.$r->scheduled_at->timezone('Africa/Abidjan')->format('d/m/Y à H:i').' est confirmée avec '.($c->user?->name ?? 'un livreur').' pour '.number_format($price, 0, ',', ' ').' F CFA.');
            $c->user && self::mail($c->user, 'Réservation confirmée '.$ref, 'Collecte prévue le '.$r->scheduled_at->timezone('Africa/Abidjan')->format('d/m/Y à H:i').' à '.$r->pickup_commune.'.');
        }
    }

    /** Commission plateforme : dû du livreur lorsqu'il encaisse en espèces (D28). Une seule fois par mission. */
    public static function settle(Shipment $s, CourierProfile $c): void
    {
        $bps = (int) ($s->snapshot['commission_bps'] ?? 0);
        $commission = intdiv((int) $s->price_xof * $bps, 10000);
        if ($commission <= 0) {
            return;
        }
        Ledger::post('marketplace_commission', $s->reference, 'mk_commission:'.$s->id, [
            [Ledger::account("courier:{$c->id}:commission_due", 'receivable', 'courier', $c->id), $commission],
            [Ledger::account('platform:marketplace_commission', 'revenue'), -$commission],
        ], $s->company_id, null, 'Commission plateforme, course '.$s->reference);
    }

    /** Rappels des livraisons programmées (in-app + e-mail), une fois par palier. */
    public static function reminders(): void
    {
        $steps = collect(self::cfg()['reminder_minutes'])->map(fn ($m) => (int) $m)->sortDesc()->values();
        if ($steps->isEmpty()) {
            return;
        }
        DeliveryRequest::where('status', 'matched')->where('mode', 'scheduled')->whereBetween('scheduled_at', [now(), now()->addMinutes($steps->first())])->with('shipment')->get()
            ->each(function (DeliveryRequest $r) use ($steps) {
                if (! $r->shipment || $r->shipment->status !== 'ASSIGNED') {
                    return;
                }
                $left = now()->diffInMinutes($r->scheduled_at, false);
                $due = $steps->filter(fn ($m) => $left <= $m)->min();
                $sent = $r->reminders_sent ?? [];
                if ($due === null || in_array($due, $sent, true)) {
                    return;
                }
                $r->update(['reminders_sent' => array_merge($sent, [$due])]);
                $when = $r->scheduled_at->timezone('Africa/Abidjan')->format('H:i');
                Tenant::notifyUser($r->sender, 'request', 'Rappel : collecte de '.$r->reference.' à '.$when, 's:/demandes/'.$r->public_id);
                self::mail($r->sender, 'Rappel : livraison programmée à '.$when, 'Le livreur passera récupérer le colis '.$r->reference.' à '.$when.'.');
                if ($c = CourierProfile::with('user')->find($r->matched_courier_id)) {
                    if ($c->user) {
                        Tenant::notifyUser($c->user, 'mission', 'Rappel : collecte '.$r->shipment->reference.' à '.$when, null, $r->pickup_commune);
                        self::mail($c->user, 'Rappel : collecte à '.$when, 'Collecte '.$r->shipment->reference.' à '.$when.', '.$r->pickup_commune.'.');
                    }
                }
            });
    }

    private static function mail(User $u, string $subject, string $body): void
    {
        if (in_array(config('mail.default'), ['log', 'array'], true) && ! app()->runningUnitTests()) {
            return;
        }
        try {
            Mail::raw("Bonjour,\n\n{$body}\n\n".config('donigo.brand_name'), fn ($m) => $m->to($u->email)->subject($subject.' — '.config('donigo.brand_name')));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
