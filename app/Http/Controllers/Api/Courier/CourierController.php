<?php

namespace App\Http\Controllers\Api\Courier;

use App\Support\AppConfig;
use App\Domain\ArticleCod;
use App\Domain\Couriers;
use App\Domain\Station;
use App\Domain\Dispatch;
use App\Domain\Groups;
use App\Domain\Marketplace;
use App\Domain\ShipmentFlow;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\CourierAffiliation;
use App\Models\CourierDecision;
use App\Models\CourierDocument;
use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\DeviceToken;
use App\Models\InboxNotification;
use App\Models\LedgerAccount;
use App\Models\LedgerPosting;
use App\Models\PushAttempt;
use App\Models\RequestGroup;
use App\Models\RequestOffer;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\ShipmentMessage;
use App\Models\User;
use App\Support\DomainError;
use App\Support\MobileToken;
use App\Support\OfferPush;
use App\Support\Otp;
use App\Support\Platform;
use App\Support\Push;
use App\Support\ShipmentChat;
use App\Support\Tracking;
use App\Support\Vehicles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rules\Password as PasswordRule;

/** Application Livreur (L) : inscription indépendant, dossier, disponibilité, offres, missions, gains. */
class CourierController extends Controller
{
    public const DOC_TYPES = Couriers::DOC_TYPES;

    private const TTL_HOURS = 72;

    private function c(Request $r): CourierProfile
    {
        return $r->attributes->get('courier')->fresh();
    }

    private function token(User $u, string $device): array
    {
        $t = $u->createToken('l:'.mb_substr($device, 0, 60), ['courier'], MobileToken::expiry($device, self::TTL_HOURS));

        return ['value' => $t->plainTextToken, 'expires_at' => $t->accessToken->expires_at];
    }

    // ---------- L02 inscription, L01 connexion ----------

    public function register(Request $r)
    {
        $d = $r->validate([
            'first_name' => 'required|string|max:80', 'last_name' => 'required|string|max:80', 'email' => 'required|email|max:190',
            'phone' => ['required', 'regex:/^\+225\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}$/'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()], 'accept_terms' => 'accepted', 'device' => 'nullable|string|max:80',
        ], ['phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.', 'accept_terms.accepted' => 'Acceptez les conditions d\'utilisation.']);
        $net = Marketplace::network();
        if (! $net || $net->status !== 'approved') {
            return Platform::error('network_closed', 'Les inscriptions de livreurs indépendants ne sont pas encore ouvertes.', 409);
        }
        $key = 'creg:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return Platform::error('rate_limited', 'Trop de demandes, réessayez plus tard.', 429);
        }
        RateLimiter::hit($key, 3600);
        $email = mb_strtolower($d['email']);
        $phone = '+225'.preg_replace('/\D/', '', substr($d['phone'], 4));
        if (User::where('email', $email)->exists()) {
            return Platform::error('email_taken', 'Un compte existe déjà avec cette adresse : connectez-vous.', 422, ['fields' => ['email' => ['Adresse déjà utilisée : connectez-vous.']]]);
        }
        if (User::where('phone', $phone)->whereHas('courierProfile')->exists()) {
            return Platform::error('phone_taken', 'Ce numéro est déjà utilisé par un livreur.', 422, ['fields' => ['phone' => ['Numéro déjà utilisé.']]]);
        }
        $user = DB::transaction(function () use ($d, $email, $phone, $net) {
            $u = User::create(['name' => trim($d['first_name'].' '.$d['last_name']), 'first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'email' => $email, 'phone' => $phone,
                'password' => $d['password'], 'status' => 'active', 'preferences' => ['onboarding' => 'courier', 'terms_accepted_at' => now()->toIso8601String()]]);
            $c = CourierProfile::create(['user_id' => $u->id, 'company_id' => $net->id, 'independent' => true, 'status' => 'pending', 'documents_status' => 'missing']);
            CourierDecision::create(['courier_id' => $c->id, 'decision' => 'registered', 'actor_id' => $u->id]);
            Platform::audit($u, 'courier.registered', 'courier', $c->public_id, companyId: $net->id, role: '—');

            return $u;
        });
        try {
            $code = Otp::send($user, 'register');
        } catch (DomainError $e) {
            $code = null;
        }

        return response()->json(['token' => $this->token($user, $d['device'] ?? 'app'), 'code' => $code, 'me' => $this->me($user->courierProfile()->first())], 201);
    }

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:200', 'device' => 'nullable|string|max:80']);
        $key = 'clogin:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return Platform::error('rate_limited', 'Trop de tentatives, réessayez dans quelques minutes.', 429);
        }
        RateLimiter::hit($key, 600);
        $u = User::where('email', mb_strtolower($d['email']))->first();
        if ($u && $u->locked_until && $u->locked_until->isFuture()) {
            return Platform::error('account_locked', 'Compte temporairement verrouillé. Réessayez plus tard.', 423);
        }
        if (! $u || ! Hash::check($d['password'], $u->password)) {
            if ($u) {
                $u->failed_logins++;
                if ($u->failed_logins >= 5) {
                    $u->locked_until = now()->addMinutes(15);
                    $u->failed_logins = 0;
                }
                $u->save();
            }

            return Platform::error('invalid_credentials', 'Identifiants incorrects ou compte non livreur.', 422);
        }
        $c = CourierProfile::where('user_id', $u->id)->first();
        if ($u->status !== 'active' || ! $c) {
            return Platform::error('invalid_credentials', 'Identifiants incorrects ou compte non livreur.', 422);
        }
        $u->update(['failed_logins' => 0, 'last_login_at' => now()]);
        Platform::audit($u, 'courier.login', 'courier', $c->public_id, companyId: $c->company_id, role: '—');

        return response()->json(['token' => $this->token($u, $d['device'] ?? 'app'), 'me' => $this->me($c)]);
    }

    public function logout(Request $r)
    {
        $c = $this->c($r);
        if ($c->available) {
            $c->update(['available' => false]);
        }
        $r->user()->currentAccessToken()->delete();

        return response()->json(['ok' => true]);
    }

    public function show(Request $r)
    {
        return response()->json(['me' => $this->me($this->c($r))]);
    }

    public function verify(Request $r)
    {
        $d = $r->validate(['code' => 'required|digits:6']);
        $u = $r->user();
        if (! $u->email_verified_at) {
            Otp::check($u, 'register', $d['code']);
            $u->update(['email_verified_at' => now()]);
        }

        return response()->json(['me' => $this->me($this->c($r))]);
    }

    public function resend(Request $r)
    {
        if ($r->user()->email_verified_at) {
            throw DomainError::conflict('already_verified', 'Adresse déjà vérifiée.');
        }

        return response()->json(['code' => Otp::send($r->user(), 'register')]);
    }

    // ---------- L04 véhicule et zone, L05 documents ----------

    public function updateProfile(Request $r)
    {
        $c = $this->c($r);
        $d = $r->validate(['vehicle' => ['required', Rule::in(Vehicles::codes())], 'zone' => 'required|string|max:80', 'accepts_bookings' => 'boolean',
            'plate_number' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9 -]{4,20}$/']]);
        if (Couriers::motorized($d['vehicle']) && blank($d['plate_number'] ?? null)) {
            throw ValidationException::withMessages(['plate_number' => 'Numéro de plaque d\'immatriculation obligatoire pour ce véhicule.']);
        }
        $d['plate_number'] = Couriers::motorized($d['vehicle']) ? mb_strtoupper(trim(preg_replace('/\s+/', ' ', $d['plate_number']))) : null;
        if ($c->status === 'approved') {
            unset($d['plate_number']); // dossier validé : plaque modifiable par le support seulement
        }
        if ($c->status === 'approved' && $d['vehicle'] !== $c->vehicle) {
            throw DomainError::rule('vehicle_locked', 'Changement de véhicule : contactez le support Donigo (nouvelle vérification).');
        }
        $c->update($d);

        return response()->json(['me' => $this->me($c->fresh())]);
    }

    public function uploadDocument(Request $r)
    {
        $c = $this->c($r);
        $this->verified($r->user());
        $r->validate(['type' => ['required', Rule::in(array_keys(self::DOC_TYPES))],
            'file' => 'required|file|max:'.config('donigo.documents_max_kb').'|mimes:'.implode(',', config('donigo.documents_mimes'))]);
        if ($c->status === 'approved') {
            throw DomainError::rule('not_editable', 'Dossier déjà validé.');
        }
        $f = $r->file('file');
        if (! in_array($f->getMimeType(), ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw DomainError::rule('invalid_file', 'Type de fichier refusé.');
        }
        if (in_array($r->type, Couriers::PHOTO_DOCS, true) && ! str_starts_with($f->getMimeType(), 'image/')) {
            throw DomainError::rule('photo_required', 'Cette pièce est une photo à prendre avec l\'appareil photo.');
        }
        $path = $f->storeAs('private/couriers/'.$c->public_id, Str::uuid().'.'.$f->extension(), 'local');
        $doc = CourierDocument::create(['courier_id' => $c->id, 'type' => $r->type, 'original_name' => mb_substr($f->getClientOriginalName(), 0, 180), 'path' => $path, 'mime' => $f->getMimeType(),
            'size' => $f->getSize(), 'sha256' => hash_file('sha256', $f->getRealPath()), 'status' => 'pending', 'source' => 'courier', 'uploaded_by' => $r->user()->id]);
        $c->update(['documents_status' => 'submitted']);
        Platform::audit($r->user(), 'courier.document_added', 'courier_document', $doc->public_id, after: ['type' => $doc->type], companyId: $c->company_id, role: '—');
        Couriers::notifyPlatform('Pièce livreur à vérifier : '.$r->user()->name, $c, 'cdoc:'.$c->id.':'.$doc->id);

        return response()->json(['me' => $this->me($c->fresh())], 201);
    }

    private function verified(User $u): void
    {
        if (! $u->email_verified_at) {
            throw DomainError::rule('email_unverified', 'Vérifiez d\'abord votre adresse e-mail avec le code reçu.');
        }
    }

    // ---------- L07 disponibilité, position ----------

    public function availability(Request $r)
    {
        $c = $this->c($r);
        $d = $r->validate(['available' => 'required|boolean', 'lat' => 'required_if:available,true|nullable|numeric|between:-90,90', 'lng' => 'required_if:available,true|nullable|numeric|between:-180,180', 'accuracy_m' => 'nullable|integer|min:0|max:100000'],
            ['lat.required_if' => 'Position GPS requise pour passer en ligne.', 'lng.required_if' => 'Position GPS requise pour passer en ligne.']);
        if ($d['available']) {
            if ($c->status !== 'approved' || $c->suspended_at || $c->restricted_at) {
                throw DomainError::rule('not_approved', $c->status === 'approved' ? 'Compte suspendu : impossible de passer en ligne.' : 'Votre dossier doit être validé avant de recevoir des demandes.');
            }
            CourierPosition::create(['courier_id' => $c->id, 'lat' => $d['lat'], 'lng' => $d['lng'], 'accuracy_m' => $d['accuracy_m'] ?? null, 'recorded_at' => now()]);
        } elseif (Assignment::where('courier_id', $c->id)->whereNotNull('active_shipment_id')->exists()) {
            $c->update(['available' => false]); // reste joignable pour la mission en cours, sans nouvelle offre

            return response()->json(['me' => $this->me($c->fresh()), 'notice' => 'Hors ligne pour les nouvelles demandes ; terminez votre mission en cours.']);
        }
        $c->update(['available' => $d['available']]);
        Platform::audit($r->user(), $d['available'] ? 'courier.online' : 'courier.offline', 'courier', $c->public_id, companyId: $c->company_id, role: '—');

        return response()->json(['me' => $this->me($c->fresh())]);
    }

    /** Communes d'Abidjan et environs proposées comme zones de travail (liste modifiable par saisie libre). */
    public const WORK_ZONES = ['Abobo', 'Adjamé', 'Anyama', 'Attécoubé', 'Bingerville', 'Cocody', 'Koumassi', 'Marcory', 'Plateau', 'Port-Bouët', 'Songon', 'Treichville', 'Yopougon'];

    /**
     * D52 — réception des demandes : alertes d'offres (distinctes de « en ligne ») et zones de travail.
     * Alertes en pause : plus aucune nouvelle demande, offres en cours retirées.
     */
    public function dispatchPreferences(Request $r)
    {
        $c = $this->c($r);
        $d = $r->validate(['receives_offers' => 'sometimes|boolean', 'work_zones' => 'sometimes|array|max:12', 'work_zones.*' => 'string|min:2|max:60']);
        $upd = [];
        if (array_key_exists('receives_offers', $d)) {
            $upd['receives_offers'] = $d['receives_offers'];
        }
        if (array_key_exists('work_zones', $d)) {
            $seen = [];
            $upd['work_zones'] = array_values(array_filter(array_map('trim', $d['work_zones']), function ($z) use (&$seen) {
                $k = Marketplace::zoneKey($z);

                return $k !== '' && ! isset($seen[$k]) && ($seen[$k] = true);
            }));
        }
        $c->update($upd);
        if (($upd['receives_offers'] ?? true) === false && ! $c->available) {
            Couriers::withdrawOffers($c);
        }
        Platform::audit($r->user(), 'courier.dispatch_preferences', 'courier', $c->public_id, after: $upd, companyId: $c->company_id, role: '—');

        return response()->json(['me' => $this->me($c->fresh())]);
    }

    /** D52 — push de test vers les téléphones du livreur (limité : 3 toutes les 10 minutes). */
    public function pushTest(Request $r)
    {
        $c = $this->c($r);
        if (! Push::enabled()) {
            throw DomainError::rule('push_not_configured', 'Les notifications push ne sont pas encore configurées par la plateforme.');
        }
        $res = OfferPush::test($c->user_id);
        if (! $res) {
            throw DomainError::rule('no_device', 'Aucun téléphone inscrit aux notifications : rouvrez l\'application puis réessayez.');
        }

        return response()->json(['data' => $res, 'me' => $this->me($c->fresh())]);
    }

    /** Ouverture d'une notification d'offre (indicatif, pour le diagnostic). */
    public function pushOpened(Request $r)
    {
        $c = $this->c($r);
        $d = $r->validate(['offer_id' => 'required|string|max:64']);
        OfferPush::opened($c->user_id, $d['offer_id']);

        return response()->json(['ok' => true]);
    }

    /** D44 — accord du livreur pour les colis des particuliers (en plus de l'autorisation de son entreprise). */
    public function requestsPreference(Request $r)
    {
        $c = $this->c($r);
        $d = $r->validate(['enabled' => 'required|boolean']);
        if ($d['enabled'] && ! $c->marketplace) {
            throw DomainError::rule('marketplace_not_allowed', 'Votre entreprise ne vous a pas encore autorisé les colis des particuliers.');
        }
        $c->update(['marketplace_opt_in' => $d['enabled']]);
        if (! $d['enabled']) {
            Couriers::withdrawOffers($c);
        }
        Platform::audit($r->user(), $d['enabled'] ? 'courier.requests_enabled' : 'courier.requests_disabled', 'courier', $c->public_id, companyId: $c->company_id, role: '—');

        return response()->json(['me' => $this->me($c->fresh())]);
    }

    /** D43 — réponse à l'invitation d'une entreprise. */
    public function respondInvitation(Request $r, string $id)
    {
        $c = $this->c($r);
        $d = $r->validate(['accept' => 'required|boolean']);
        $a = CourierAffiliation::where(['courier_id' => $c->id, 'public_id' => $id])->firstOrFail();

        return response()->json(['me' => $this->me(Couriers::respond($c, $a, $d['accept'], $r->user()))]);
    }

    /** D43 — quitter son entreprise : le livreur redevient indépendant. */
    public function leaveCompany(Request $r)
    {
        $c = $this->c($r);
        $r->validate(['confirm' => 'accepted']);
        $c = Couriers::release($c, $r->user(), 'courier', null);
        Platform::audit($r->user(), 'courier.left', 'courier', $c->public_id, companyId: $c->company_id, role: '—');

        return response()->json(['me' => $this->me($c)]);
    }

    public function position(Request $r)
    {
        $c = $this->c($r);
        $d = $r->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180', 'accuracy_m' => 'nullable|integer|min:0|max:100000']);
        $onMission = Assignment::where('courier_id', $c->id)->whereNotNull('active_shipment_id')->exists();
        if (! $c->available && ! $onMission) {
            throw DomainError::rule('not_tracking', 'Position transmise seulement en ligne ou en mission.');
        }
        $last = Dispatch::lastPosition($c->id);
        if (! $last || $last->recorded_at->lt(now()->subSeconds(10))) {
            CourierPosition::create(['courier_id' => $c->id, 'lat' => $d['lat'], 'lng' => $d['lng'], 'accuracy_m' => $d['accuracy_m'] ?? null, 'recorded_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    // ---------- L08/L09 offres ----------

    public function offers(Request $r)
    {
        $c = $this->c($r);
        Marketplace::tick();
        $rows = RequestOffer::where('courier_id', $c->id)->whereIn('status', Marketplace::OPEN_OFFER)->where('expires_at', '>', now())
            ->whereHas('request', fn ($q) => $q->where('status', 'searching'))->with('request')->latest('id')->limit(20)->get();
        $pos = Dispatch::lastPosition($c->id);

        return response()->json(['data' => $rows->map(fn ($o) => $this->offer($o, $pos)), 'server_time' => now()]);
    }

    private function offer(RequestOffer $o, $pos): array
    {
        $q = $o->request;
        $trip = ($q->pickup_lat !== null && $q->dropoff_lat !== null) ? Dispatch::haversine((float) $q->pickup_lat, (float) $q->pickup_lng, (float) $q->dropoff_lat, (float) $q->dropoff_lng) : null;
        $bps = (int) (Marketplace::cfg()['commission_bps'] ?? 0);
        $group = null;
        $price = (int) $q->proposed_price_xof;
        if ($q->group_id) {
            // envoi groupé : un colis par arrêt, prix de chaque colis depuis la collecte ; communes seulement avant attribution
            $m = DeliveryRequest::where('group_id', $q->group_id)->where('status', 'searching')->orderBy('group_position')->get();
            $price = (int) $m->sum('proposed_price_xof');
            $group = ['count' => $m->count(), 'reference' => RequestGroup::whereKey($q->group_id)->value('reference'),
                'cash_pickup_xof' => (int) $m->where('payment_mode', 'cash_pickup')->sum('proposed_price_xof'), 'cash_delivery_xof' => (int) $m->where('payment_mode', 'cash_delivery')->sum('proposed_price_xof'),
                'article_xof' => (int) $m->sum('article_xof'),
                'stops' => $m->map(fn ($x) => ['id' => $x->public_id, 'commune' => $x->dropoff_commune, 'price_xof' => (int) $x->proposed_price_xof, 'payment_mode' => $x->payment_mode,
                    'article_xof' => (int) $x->article_xof ?: null, 'collect_at_dropoff_xof' => ArticleCod::totalFor((int) $x->article_xof, $x->payment_mode, (int) $x->proposed_price_xof),
                    'parcel' => ['size' => $x->parcel_size, 'description' => $x->parcel_description, 'fragile' => $x->fragile],
                    'trip_distance_m' => ($x->pickup_lat !== null && $x->dropoff_lat !== null) ? Dispatch::haversine((float) $x->pickup_lat, (float) $x->pickup_lng, (float) $x->dropoff_lat, (float) $x->dropoff_lng) : null])->values()];
        }

        return [
            'id' => $o->public_id, 'status' => $o->status, 'group' => $group, 'expires_at' => $o->expires_at, 'counter_price_xof' => $o->counter_price_xof,
            'mode' => $q->mode, 'scheduled_at' => $q->scheduled_at, 'reference' => $q->reference,
            // localisation approximative uniquement avant attribution
            'pickup_commune' => $q->pickup_commune, 'dropoff_commune' => $q->dropoff_commune,
            // position récente uniquement : une position ancienne n'est jamais présentée comme actuelle (proximité non vérifiée)
            'distance_to_pickup_m' => $pos && $q->pickup_lat !== null && $pos->recorded_at->gte(now()->subMinutes((int) Marketplace::cfg()['gps_stale_minutes']))
                ? Dispatch::haversine((float) $pos->lat, (float) $pos->lng, (float) $q->pickup_lat, (float) $q->pickup_lng) : null,
            'match_basis' => $o->match_basis,
            'trip_distance_m' => $trip,
            'parcel' => ['size' => $q->parcel_size, 'description' => $q->parcel_description, 'weight_g' => $q->weight_g, 'fragile' => $q->fragile],
            'station' => $q->station ? ['company' => $q->station['company'], 'city' => $q->station['city'], 'fare_xof' => (int) $q->station['fare_xof']] : null,
            'price_xof' => $price, 'commission_pct' => $bps / 100, 'net_xof' => $price - intdiv($price * $bps, 10000),
            'payment_mode' => $q->payment_mode,
            // article payé à la livraison : montant total remis par le destinataire au livreur (article + course si payée à la livraison)
            'article_xof' => $group ? ($group['article_xof'] ?: null) : ((int) $q->article_xof ?: null),
            'collect_at_dropoff_xof' => $group ? (int) collect($group['stops'])->sum('collect_at_dropoff_xof') : ArticleCod::totalFor((int) $q->article_xof, $q->payment_mode, $price),
        ];
    }

    public function respond(Request $r, string $id)
    {
        $c = $this->c($r);
        $d = $r->validate(['action' => 'required|in:accept,decline,counter', 'price_xof' => 'nullable|integer|min:1|max:10000000', 'prices' => 'nullable|array|max:30', 'prices.*' => 'integer|min:1|max:10000000']);
        if ($d['action'] === 'counter') {
            AppConfig::require('counter_offer');
        }
        if ($d['action'] === 'counter' && empty($d['price_xof']) && empty($d['prices'])) {
            throw DomainError::rule('counter_too_low', 'Indiquez votre prix.');
        }
        $o = RequestOffer::where(['public_id' => $id, 'courier_id' => $c->id])->firstOrFail();
        $req = Marketplace::respond($o, $c, $d['action'], $d['price_xof'] ?? null, $d['prices'] ?? null);
        Platform::audit($r->user(), 'offer.'.$d['action'], 'request_offer', $o->public_id, after: ['price' => $d['price_xof'] ?? null], companyId: $c->company_id, role: '—');
        $out = ['status' => $req->status];
        if ($d['action'] === 'accept') {
            $out['mission'] = Shipment::find($req->shipment_id)?->public_id;
        }

        return response()->json($out);
    }

    // ---------- L10–L18 missions ----------

    public function missions(Request $r)
    {
        $c = $this->c($r);
        $scope = $r->query('scope', 'active');
        $q = Shipment::where('courier_id', $c->id);
        $scope === 'history' ? $q->whereIn('status', ['DELIVERED', 'CANCELLED', 'RETURNED', 'FAILED_ATTEMPT']) : $q->whereIn('status', ShipmentFlow::ACTIVE);
        $page = $q->orderByDesc($scope === 'history' ? 'updated_at' : 'due_at')->orderByDesc('id')->paginate(20);

        return response()->json(['data' => collect($page->items())->map(fn ($s) => [
            'id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'service' => $s->service, 'scheduled_at' => $s->snapshot['scheduled_at'] ?? null,
            'pickup_commune' => $s->origin_commune, 'dropoff_commune' => $s->destination_commune, 'price_xof' => $s->price_xof, 'updated_at' => $s->updated_at,
            'group' => $s->snapshot['group'] ?? null, 'station' => ($x = Station::of($s)) ? ['company' => $x['company'], 'city' => $x['city']] : null,
        ]), 'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    private function mine(Request $r, string $id): Shipment
    {
        return Shipment::where(['public_id' => $id, 'courier_id' => $this->c($r)->id])->firstOrFail();
    }

    public function mission(Request $r, string $id)
    {
        $s = $this->mine($r, $id);
        $active = Assignment::where(['active_shipment_id' => $s->id, 'courier_id' => $this->c($r)->id])->exists();
        $nav = fn ($lat, $lng, $label) => $lat !== null ? 'https://www.google.com/maps/dir/?api=1&destination='.$lat.','.$lng : 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($label);
        $bps = (int) ($s->snapshot['commission_bps'] ?? 0);
        $next = $active ? collect(ShipmentFlow::COURIER)->filter(fn ($x) => in_array($s->status, $x[0], true))->keys()->values() : collect();

        return response()->json(['data' => [
            'id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'active' => $active, 'actions' => $next,
            'marketplace' => (bool) ($s->snapshot['marketplace'] ?? false), 'scheduled_at' => $s->snapshot['scheduled_at'] ?? null,
            // contacts et adresses complètes : seulement pour le livreur attribué
            'pickup' => ['label' => $s->origin_label, 'commune' => $s->origin_commune, 'lat' => $s->origin_lat, 'lng' => $s->origin_lng, 'contact' => $active ? $s->sender_name : null,
                'phone' => $active ? $s->sender_phone : null, 'notes' => $s->snapshot['pickup_notes'] ?? null, 'navigation_url' => $nav($s->origin_lat, $s->origin_lng, $s->origin_label.', '.$s->origin_commune)],
            'dropoff' => ['label' => $s->destination_label, 'commune' => $s->destination_commune, 'lat' => $s->dest_lat, 'lng' => $s->dest_lng, 'contact' => $active ? $s->recipient_name : null,
                'phone' => $active ? $s->recipient_phone : null, 'notes' => $s->snapshot['dropoff_notes'] ?? null, 'navigation_url' => $nav($s->dest_lat, $s->dest_lng, $s->destination_label.', '.$s->destination_commune)],
            'parcel' => $s->snapshot['parcel'] ?? ['description' => $s->content_label],
            'price_xof' => $s->price_xof, 'commission_xof' => intdiv($s->price_xof * $bps, 10000), 'payment_mode' => $s->snapshot['payment_mode'] ?? null, 'payment_status' => $s->payment_status,
            'cod_amount_xof' => $s->cod_amount_xof, 'article' => ArticleCod::view($s), 'proof_policy' => Station::of($s) ? ['station_receipt'] : ($s->snapshot['proof_policy'] ?? ['photo']), 'station' => Station::view(Station::of($s)),
            'returning' => in_array($s->status, ['RETURN_PENDING', 'RETURNING', 'RETURNED'], true), 'due_at' => $s->due_at, 'unread_messages' => ShipmentMessage::where(['shipment_id' => $s->id, 'author_side' => 'sender'])->whereNull('read_at')->count(),
            'events' => ShipmentEvent::where('shipment_id', $s->id)->orderBy('occurred_at')->get(['type', 'to_status', 'note', 'occurred_at']),
            'group' => $s->snapshot['group'] ?? null,
            'return' => in_array($s->status, ['RETURN_PENDING', 'RETURNING', 'RETURNED'], true) ? ($s->snapshot['return'] ?? null) : null,
        ]]);
    }

    /** Retour immédiat : le livreur fixe le prix du déplacement selon sa position ; l'expéditeur l'accepte ou le refuse. */
    public function returnPrice(Request $r, string $id)
    {
        $d = $r->validate(['price_xof' => 'required|integer|min:100|max:1000000']);
        ShipmentFlow::proposeReturnPrice($this->mine($r, $id), $this->c($r), (int) $d['price_xof']);

        return $this->mission($r, $id);
    }

    // ---------- envoi groupé ----------

    private function myGroup(Request $r, string $id): RequestGroup
    {
        return RequestGroup::where(['public_id' => $id, 'matched_courier_id' => $this->c($r)->id])->firstOrFail();
    }

    /** Envoi groupé : collecte commune, arrêts dans l'ordre choisi par le livreur, montants à encaisser. */
    public function group(Request $r, string $id)
    {
        $c = $this->c($r);
        $g = $this->myGroup($r, $id);
        $rows = Groups::shipments($g);
        $first = $rows->first();
        $activeIds = Assignment::where('courier_id', $c->id)->whereIn('active_shipment_id', $rows->pluck('id'))->pluck('active_shipment_id')->flip();
        $nav = fn ($lat, $lng, $label) => $lat !== null ? 'https://www.google.com/maps/dir/?api=1&destination='.$lat.','.$lng : 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($label);
        $pre = $rows->filter(fn ($s) => in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true));
        $live = $rows->filter(fn ($s) => isset($activeIds[$s->id]) && ! in_array($s->status, ['CANCELLED'], true));
        $cash = fn ($mode, $statuses) => (int) $rows->filter(fn ($s) => ($s->snapshot['payment_mode'] ?? null) === $mode && in_array($s->status, $statuses, true))->sum('price_xof');

        return response()->json(['data' => [
            'id' => $g->public_id, 'reference' => $g->reference, 'status' => $g->status, 'count' => $rows->count(),
            'collect_actions' => $pre->isEmpty() ? [] : collect(Groups::COLLECT_ACTIONS)->filter(fn ($a) => $pre->contains(fn ($s) => in_array($s->status, ShipmentFlow::COURIER[$a][0], true)))->values(),
            'pickup' => $first ? ['label' => $first->origin_label, 'commune' => $first->origin_commune, 'lat' => $first->origin_lat, 'lng' => $first->origin_lng,
                'contact' => $live->isNotEmpty() ? $first->sender_name : null, 'phone' => $live->isNotEmpty() ? $first->sender_phone : null, 'notes' => $first->snapshot['pickup_notes'] ?? null,
                'navigation_url' => $nav($first->origin_lat, $first->origin_lng, $first->origin_label.', '.$first->origin_commune)] : null,
            'to_collect_xof' => $cash('cash_pickup', ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP']),
            'to_collect_at_delivery_xof' => $cash('cash_delivery', ['COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'RESCHEDULED', 'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP']),
            'total_xof' => (int) $rows->where('status', '!=', 'CANCELLED')->sum('price_xof'),
            'articles_to_collect_xof' => (int) $rows->filter(fn ($s) => $s->cod_status === 'expected')->sum('cod_amount_xof'),
            'stops' => $rows->values()->map(fn ($s, $i) => ['stop' => $i + 1, 'id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'active' => isset($activeIds[$s->id]),
                'dropoff' => ['label' => $s->destination_label, 'commune' => $s->destination_commune, 'lat' => $s->dest_lat, 'lng' => $s->dest_lng,
                    'contact' => isset($activeIds[$s->id]) ? $s->recipient_name : null, 'phone' => isset($activeIds[$s->id]) ? $s->recipient_phone : null, 'notes' => $s->snapshot['dropoff_notes'] ?? null],
                'parcel' => $s->snapshot['parcel'] ?? ['description' => $s->content_label], 'price_xof' => $s->price_xof, 'payment_mode' => $s->snapshot['payment_mode'] ?? null,
                'payment_status' => $s->payment_status, 'article' => ArticleCod::view($s), 'otp_required' => in_array('otp', $s->snapshot['proof_policy'] ?? [], true)]),
        ]]);
    }

    public function groupOrder(Request $r, string $id)
    {
        $d = $r->validate(['order' => 'required|array|min:1|max:30', 'order.*' => 'string|max:40']);
        Groups::setOrder($this->myGroup($r, $id), $this->c($r), $d['order']);

        return $this->group($r, $id);
    }

    public function groupAction(Request $r, string $id)
    {
        $c = $this->c($r);
        $d = $r->validate(['action' => ['required', Rule::in(Groups::COLLECT_ACTIONS)], 'code' => 'nullable|string|max:40', 'photo' => 'nullable|file|max:8192|mimes:jpg,jpeg,png']);
        $payload = $d;
        if ($r->hasFile('photo')) {
            $payload['photo'] = $r->file('photo');
        }
        $g = $this->myGroup($r, $id);
        $n = Groups::collectAction($g, $c, $d['action'], $payload);
        Platform::audit($r->user(), 'group.'.$d['action'], 'request_group', $g->public_id, after: ['count' => $n], companyId: $c->company_id, role: '—');

        return $this->group($r, $id);
    }

    public function action(Request $r, string $id)
    {
        $c = $this->c($r);
        $s = $this->mine($r, $id);
        $d = $r->validate(['action' => ['required', Rule::in(array_keys(ShipmentFlow::COURIER))], 'code' => 'nullable|string|max:40', 'otp' => 'nullable|digits:6', 'reason' => 'nullable|string|max:500',
            'photo' => 'nullable|file|max:8192|mimes:jpg,jpeg,png', 'cod_collected_xof' => 'nullable|integer|min:0', 'cod_method' => 'nullable|in:cash,mobile_money',
            'station_fare_received' => 'nullable|boolean', 'station_extra_received' => 'nullable|boolean', 'station_ticket' => 'nullable|string|max:60', 'station_fare_paid_xof' => 'nullable|integer|min:0|max:1000000']);
        $payload = $d;
        if ($r->hasFile('photo')) {
            $payload['photo'] = $r->file('photo');
        }
        if (isset($payload['cod_collected_xof'])) {
            $payload['cod_collected_xof'] = (int) $payload['cod_collected_xof'];
        }
        $s = ShipmentFlow::courierAction($s, $c, $d['action'], $payload);
        Platform::audit($r->user(), 'mission.'.$d['action'], 'shipment', $s->public_id, companyId: $s->company_id, role: '—');

        return $this->mission($r, $id);
    }

    /** Article payé à la livraison : sommes encaissées à remettre aux vendeurs (contact du vendeur pour la remise). */
    public function articles(Request $r)
    {
        $c = $this->c($r);
        $rows = ArticleCod::pending($c);

        return response()->json(['data' => [
            'total_xof' => (int) $rows->sum(fn ($s) => (int) ($s->snapshot['article']['collected_xof'] ?? $s->cod_amount_xof)),
            'remit_hours' => (int) (Marketplace::cfg()['article_remit_hours'] ?? 0) ?: null, 'blocked' => ArticleCod::overdue($c) > 0,
            'items' => $rows->map(fn ($s) => ['id' => $s->public_id, 'reference' => $s->reference, 'delivered_at' => $s->delivered_at, 'route' => $s->origin_commune.' → '.$s->destination_commune,
                'seller' => ['name' => $s->sender_name, 'phone' => $s->sender_phone, 'commune' => $s->origin_commune]] + ArticleCod::view($s))->values(),
        ]]);
    }

    public function articleHanded(Request $r, string $id)
    {
        $c = $this->c($r);
        $d = $r->validate(['method' => 'required|in:cash,mobile_money']);
        $s = ArticleCod::hand($this->mine($r, $id), $c, $d['method']);
        Platform::audit($r->user(), 'article.handed', 'shipment', $s->public_id, after: ['method' => $d['method']], companyId: $s->company_id, role: '—');

        return $this->articles($r);
    }

    /** Envoi en gare : la compagnie refuse le montant remis ; après appel à l'expéditeur, le livreur saisit le nouveau montant à faire confirmer. */
    public function stationFare(Request $r, string $id)
    {
        $d = $r->validate(['amount_xof' => 'required|integer|min:100|max:1000000']);
        Station::requestFare($this->mine($r, $id), $this->c($r), (int) $d['amount_xof']);

        return $this->mission($r, $id);
    }

    // ---------- suivi en direct de la mission (navigation intégrée) ----------

    /** Mission en cours du livreur (reprise après redémarrage) : identifiant, statut et instantané de suivi. */
    /** Rapport d'erreur de l'application (plantage, repli de navigation) : texte technique, adresses e-mail et numéros masqués. */
    public function diagnostic(Request $r)
    {
        $v = $r->validate(['kind' => 'required|in:crash,nav_crash,nav_error,tracking', 'message' => 'required|string|max:8000', 'app_version' => 'nullable|string|max:20', 'device' => 'nullable|string|max:120']);
        $msg = preg_replace(['/\S+@\S+/', '/\+?\d[\d ]{7,}\d/'], ['***', '***'], $v['message']);
        DB::table('client_diagnostics')->insert(['app' => 'courier', 'user_id' => $r->user()->id, 'kind' => $v['kind'], 'app_version' => $v['app_version'] ?? null,
            'device' => $v['device'] ?? null, 'message' => $msg, 'created_at' => now()]);
        Log::warning('app.diagnostic', ['app' => 'courier', 'kind' => $v['kind'], 'version' => $v['app_version'] ?? null]);

        return response()->json(['ok' => true]);
    }

    public function activeMission(Request $r)
    {
        // envoi groupé : l'arrêt en cours d'abord, sinon le premier colis actif
        $a = Assignment::where('assignments.courier_id', $this->c($r)->id)->whereNotNull('assignments.active_shipment_id')->join('shipments', 'shipments.id', '=', 'assignments.active_shipment_id')
            ->orderByRaw("case when shipments.status in ('EN_ROUTE_DROPOFF','ARRIVED_DROPOFF','RETURNING') then 0 when shipments.status = 'ASSIGNED' and shipments.service = 'scheduled' then 2 else 1 end")->orderBy('assignments.id')->select('assignments.*')->first();
        $s = $a ? Shipment::find($a->active_shipment_id) : null;

        return response()->json(['data' => $s ? ['id' => $s->public_id, 'status' => $s->status, 'station' => ($x = Station::of($s)) ? ['company' => $x['company'], 'city' => $x['city']] : null, 'tracking' => Tracking::snapshot($s, Tracking::state($s))] : null]);
    }

    public function tracking(Request $r, string $id)
    {
        $s = $this->assignedLive($r, $id, false);

        return response()->json(['data' => Tracking::snapshot($s, Tracking::state($s))]);
    }

    /** Fix GPS du livreur attribué (validé, horodaté par le téléphone, ordonné par seq). */
    public function trackingPosition(Request $r, string $id)
    {
        $d = $r->validate(['stream' => 'required|string|min:8|max:40|regex:/^[A-Za-z0-9_-]+$/', 'seq' => 'required|integer|min:0|max:9007199254740991',
            'captured_at' => 'required|date', 'lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180',
            'accuracy_m' => 'nullable|numeric|min:0|max:100000', 'speed_mps' => 'nullable|numeric|min:-1|max:150', 'bearing_deg' => 'nullable|numeric|min:-1|max:360']);
        $s = $this->assignedLive($r, $id, true);
        $res = Tracking::ingest($s, $d);
        $t = $res['state'] ?? Tracking::state($s);
        if ($res['accepted']) {
            Tracking::afterIngest($t, $s);
        }
        $snap = Tracking::snapshot($s, $t, false);

        return response()->json(['accepted' => $res['accepted'], 'reason' => $res['reason'] ?? null, 'next_interval_s' => Tracking::nextInterval($t, $s),
            'leg' => $snap['leg'] ?? null, 'leg_version' => $snap['leg_version'] ?? null, 'navigation' => $snap['navigation']]);
    }

    /** Itinéraire de la navigation Google du livreur (tracé à chaque nouveau calcul, temps et distance restants) : affiché tel quel au client. */
    public function trackingRoute(Request $r, string $id)
    {
        $d = $r->validate(['status' => 'required|string|max:40', 'points' => 'nullable|array|min:2|max:5000', 'points.*' => 'array|size:2', 'points.*.0' => 'numeric|between:-90,90',
            'points.*.1' => 'numeric|between:-180,180', 'remaining_s' => 'nullable|integer|min:0|max:86400', 'remaining_m' => 'nullable|integer|min:0|max:1000000']);
        $s = $this->assignedLive($r, $id, true);
        if (isset($d['points'])) {
            $d['points'] = array_map(fn ($p) => [round((float) $p[0], 6), round((float) $p[1], 6)], $d['points']);
        }

        return response()->json(Tracking::deviceRoute($s, $d));
    }

    /** Mission du livreur, attribution encore active (une ancienne attribution ne peut plus publier). */
    private function assignedLive(Request $r, string $id, bool $requireLive): Shipment
    {
        $s = $this->mine($r, $id);
        if (! Assignment::where(['active_shipment_id' => $s->id, 'courier_id' => $this->c($r)->id])->exists()) {
            throw DomainError::forbidden('not_assigned', 'Mission non attribuée à ce livreur.');
        }
        if ($requireLive && ! Tracking::leg($s)) {
            throw DomainError::conflict('tracking_closed', 'Mission terminée ou en attente : suivi arrêté.');
        }

        return $s;
    }

    // ---------- L19 messagerie avec l'expéditeur ----------
    public function messages(Request $r, string $id)
    {
        $s = $this->mine($r, $id);

        return response()->json(['data' => ShipmentChat::list($s, 'courier'), 'writable' => ShipmentChat::writable($s)]);
    }

    public function sendMessage(Request $r, string $id)
    {
        $d = $r->validate(['body' => 'nullable|string|max:2000', 'photo' => 'nullable|file|max:5120|mimes:jpg,jpeg,png']);
        $s = $this->mine($r, $id);
        if (! Assignment::where(['active_shipment_id' => $s->id, 'courier_id' => $this->c($r)->id])->exists() && ! in_array($s->status, ['DELIVERED', 'RETURNED'], true)) {
            throw DomainError::forbidden('not_assigned', 'Mission non attribuée à ce livreur.');
        }
        $m = ShipmentChat::send($s, $r->user(), 'courier', $d['body'] ?? null, $r->file('photo'), $r->header('Idempotency-Key'));

        return response()->json(['data' => ['id' => $m->public_id]], 201);
    }

    public function messageAttachment(Request $r, string $id, string $msg)
    {
        return ShipmentChat::attachment($this->mine($r, $id), $msg);
    }

    // ---------- L22 gains ----------

    public function earnings(Request $r)
    {
        $c = $this->c($r);
        $base = Shipment::where('courier_id', $c->id)->where('status', 'DELIVERED');
        $sum = function ($from) use ($base) {
            $rows = (clone $base)->where('delivered_at', '>=', $from)->get(['price_xof', 'snapshot']);
            $gross = (int) $rows->sum('price_xof');
            $com = (int) $rows->sum(fn ($s) => intdiv($s->price_xof * (int) ($s->snapshot['commission_bps'] ?? 0), 10000));

            return ['missions' => $rows->count(), 'gross_xof' => $gross, 'commission_xof' => $com, 'net_xof' => $gross - $com];
        };
        $due = LedgerAccount::where('code', "courier:{$c->id}:commission_due")->first();
        $recent = (clone $base)->latest('delivered_at')->limit(30)->get()->map(fn ($s) => ['id' => $s->public_id, 'reference' => $s->reference, 'delivered_at' => $s->delivered_at,
            'route' => $s->origin_commune.' → '.$s->destination_commune, 'price_xof' => $s->price_xof, 'commission_xof' => intdiv($s->price_xof * (int) ($s->snapshot['commission_bps'] ?? 0), 10000)]);

        return response()->json(['data' => [
            'today' => $sum(now()->startOfDay()), 'week' => $sum(now()->startOfWeek()), 'month' => $sum(now()->startOfMonth()),
            'commission_due_xof' => $due ? (int) LedgerPosting::where('account_id', $due->id)->sum('amount') : 0,
            'recent' => $recent,
        ]]);
    }

    public function notifications(Request $r)
    {
        $q = InboxNotification::where('user_id', $r->user()->id);

        return response()->json(['unread' => (clone $q)->whereNull('read_at')->count(), 'data' => $q->latest('id')->limit(30)->get(['id', 'type', 'title', 'body', 'read_at', 'created_at'])]);
    }

    public function readNotifications(Request $r)
    {
        InboxNotification::where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    private function me(CourierProfile $c): array
    {
        $u = $c->user;
        $req = Couriers::requiredDocs($c->vehicle);
        $docs = CourierDocument::where('courier_id', $c->id)->latest('id')->get();
        $last = CourierDecision::where('courier_id', $c->id)->whereIn('decision', ['rejected', 'hold', 'reject', 'correction'])->latest('id')->first();
        $active = Assignment::where('courier_id', $c->id)->whereNotNull('active_shipment_id')->with('shipment:id,public_id,reference,status')->first();

        return [
            'id' => $c->public_id, 'name' => $u->name, 'first_name' => $u->first_name, 'email' => $u->email, 'phone' => $u->phone, 'email_verified' => (bool) $u->email_verified_at,
            'city' => $u->city, 'cities' => \App\Http\Controllers\Api\CityController::cities(),
            'status' => $c->status, 'independent' => $c->independent, 'company' => $c->independent ? null : $c->company?->trade_name,
            'marketplace' => $c->marketplace, 'marketplace_opt_in' => (bool) $c->marketplace_opt_in, 'receives_requests' => $c->marketplace && $c->marketplace_opt_in, 'available' => $c->available,
            'invitations' => $c->status === 'approved' ? CourierAffiliation::where(['courier_id' => $c->id, 'status' => 'pending'])->where('expires_at', '>', now())->with('company:id,trade_name')->latest('id')->get()
                ->map(fn ($a) => ['id' => $a->public_id, 'company' => $a->company?->trade_name, 'expires_at' => $a->expires_at]) : [], 'accepts_bookings' => $c->accepts_bookings, 'vehicle' => $c->vehicle, 'zone' => $c->zone,
            'suspended' => (bool) ($c->suspended_at || $c->restricted_at), 'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null, 'missions_count' => $c->missions_count,
            'vehicles' => Vehicles::labels() + ($c->vehicle ? [$c->vehicle => Vehicles::label($c->vehicle)] : []), 'vehicle_types' => Vehicles::active(), 'doc_types' => Couriers::docLabels($c->vehicle), 'required_documents' => $req,
            'plate_number' => $c->plate_number, 'requirements' => collect(Vehicles::codes())->mapWithKeys(fn ($v) => [$v => ['documents' => Couriers::requiredDocs($v),
                'labels' => Couriers::docLabels($v), 'plate' => Couriers::motorized($v)]]),
            'documents' => $docs->map(fn ($x) => ['id' => $x->public_id, 'type' => $x->type, 'name' => $x->original_name, 'status' => $x->status, 'note' => $x->note, 'at' => $x->created_at]),
            'missing_documents' => collect($req)->reject(fn ($t) => $docs->where('type', $t)->whereIn('status', ['pending', 'approved'])->isNotEmpty())->values(),
            'last_decision_reason' => $c->status !== 'approved' ? $last?->reason : null,
            'receives_offers' => (bool) $c->receives_offers, 'work_zones' => array_values((array) ($c->work_zones ?? [])), 'zone_catalog' => self::WORK_ZONES,
            'push_enabled' => Push::enabled(),
            'push_devices' => DeviceToken::where('user_id', $u->id)->where('app', 'courier')->orderByDesc('last_seen_at')->get(['id', 'last_seen_at', 'app_version', 'notifications_allowed', 'ring', 'channel_state'])
                ->map(function ($t) {
                    $p = PushAttempt::where('device_token_id', $t->id)->latest('id')->first(['status', 'kind', 'error_code', 'updated_at', 'received_at', 'rang_at', 'ring_state']);

                    return ['synced_at' => $t->last_seen_at, 'app_version' => $t->app_version, 'notifications_allowed' => $t->notifications_allowed, 'ring' => $t->ring, 'channel_state' => $t->channel_state,
                        'last_push' => $p ? ['status' => $p->status, 'kind' => $p->kind, 'error_code' => $p->error_code, 'at' => $p->updated_at,
                            'received_at' => $p->received_at, 'rang_at' => $p->rang_at, 'ring_state' => $p->ring_state] : null];
                }),
            'articles_pending' => ($ap = ArticleCod::pending($c))->count() ? ['count' => $ap->count(), 'total_xof' => (int) $ap->sum(fn ($s) => (int) ($s->snapshot['article']['collected_xof'] ?? $s->cod_amount_xof)), 'blocked' => ArticleCod::overdue($c) > 0] : null,
            'active_mission' => $active?->shipment ? ['id' => $active->shipment->public_id, 'reference' => $active->shipment->reference, 'status' => $active->shipment->status] : null,
        ];
    }
}
