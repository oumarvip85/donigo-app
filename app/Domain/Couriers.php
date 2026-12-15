<?php

namespace App\Domain;

use App\Models\Assignment;
use App\Models\CourierAffiliation;
use App\Models\CourierDecision;
use App\Models\CourierDocument;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\RequestOffer;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Platform;
use App\Support\Tenant;
use App\Support\Vehicles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * D43 — cycle de vie d'un livreur.
 * Vérification et approbation : équipe plateforme uniquement (pièces exigées = paramètres du réseau plateforme).
 * Rattachement : une entreprise invite un livreur approuvé et libre ; le livreur accepte. Une seule entreprise à la fois ;
 * sans entreprise, le livreur relève du réseau plateforme (indépendant).
 * D44 — colis des particuliers : autorisation de l'entreprise (marketplace) ET accord du livreur (marketplace_opt_in).
 */
class Couriers
{
    public const DOC_TYPES = ['identity' => 'Carte nationale d\'identité', 'license' => 'Permis de conduire adapté', 'vehicle' => 'Carte grise du véhicule', 'insurance' => 'Attestation d\'assurance valide',
        'vehicle_photo' => 'Photo du véhicule', 'selfie' => 'Selfie (photo du visage)'];

    /** Pièces minimales : véhicule motorisé (immatriculé) ou non (vélo, à pied). Selfie pris à la caméra frontale dans l'application. */
    public const MOTOR_DOCS = ['identity', 'license', 'vehicle', 'insurance', 'vehicle_photo', 'selfie'];

    public const LIGHT_DOCS = ['identity', 'selfie'];

    /** Pièces prises uniquement à l'appareil photo (image). */
    public const PHOTO_DOCS = ['vehicle_photo', 'selfie'];

    /** Véhicule motorisé : permis, carte grise, assurance, photo et plaque exigés. */
    public static function motorized(?string $vehicle): bool
    {
        return $vehicle !== null && ! in_array($vehicle, ['foot', 'bike'], true);
    }

    /** Libellé d'une pièce pour un véhicule (« Carte grise de la moto », « Photo de la moto »). */
    public static function docLabel(string $type, ?string $vehicle): string
    {
        $of = ['moto' => 'de la moto', 'car' => 'de la voiture', 'van' => 'de la camionnette', 'bike' => 'du vélo'][$vehicle ?? ''] ?? 'du véhicule';

        return match ($type) {
            'vehicle' => 'Carte grise '.$of,
            'vehicle_photo' => 'Photo '.$of,
            default => self::DOC_TYPES[$type] ?? $type,
        };
    }

    /** @return array<string,string> */
    public static function docLabels(?string $vehicle): array
    {
        return collect(array_keys(self::DOC_TYPES))->mapWithKeys(fn ($t) => [$t => self::docLabel($t, $vehicle)])->all();
    }

    public const INVITE_DAYS = 7;

    public static function requiredDocs(?string $vehicle): array
    {
        $net = Marketplace::network();
        $req = $net ? (Tenant::settings($net->id)['courier_requirements'] ?? []) : [];

        $conf = $req[$vehicle ?? ''] ?? Vehicles::docs($vehicle) ?? ['identity'];
        $all = array_unique([...$conf, ...(self::motorized($vehicle) ? self::MOTOR_DOCS : self::LIGHT_DOCS)]);

        return array_values(array_filter(array_keys(self::DOC_TYPES), fn ($t) => in_array($t, $all, true))); // ordre de présentation fixe
    }

    public static function docRow(CourierDocument $x): array
    {
        return ['id' => $x->public_id, 'type' => $x->type, 'label' => self::docLabel($x->type, $x->courier?->vehicle), 'name' => $x->original_name, 'mime' => $x->mime, 'size' => $x->size,
            'status' => $x->status, 'note' => $x->note, 'source' => $x->source, 'at' => $x->created_at, 'reviewed_at' => $x->reviewed_at];
    }

    private static function notify(CourierProfile $c, string $title, ?string $body = null): void
    {
        if ($u = User::find($c->user_id)) {
            Tenant::notifyUser($u, 'courier', $title, null, $body);
        }
    }

    /** Alerte l'équipe plateforme habilitée à vérifier les livreurs. */
    public static function notifyPlatform(string $title, CourierProfile $c, string $dedupe): void
    {
        $ms = Membership::where('scope', 'platform')->where('status', 'active')->with('user', 'role.permissions')->get()
            ->filter(fn ($m) => $m->user?->status === 'active' && ($m->role?->key === 'owner' || $m->role?->permissions->contains('key', 'couriers.verify')));
        foreach ($ms as $m) {
            InboxNotification::firstOrCreate(['dedupe_key' => $dedupe.':'.$m->user_id], ['user_id' => $m->user_id, 'type' => 'courier', 'title' => $title, 'link' => '/admin/livreurs/'.$c->public_id]);
        }
    }

    // ---------- vérification (plateforme) ----------

    public static function reviewDocument(CourierProfile $c, CourierDocument $x, string $decision, ?string $note, User $by): CourierDocument
    {
        if ($decision === 'correction' && mb_strlen(trim($note ?? '')) < 5) {
            throw DomainError::rule('note_required', 'Précisez la correction demandée.');
        }
        $x->update(['status' => $decision, 'note' => $note, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
        CourierDecision::create(['courier_id' => $c->id, 'decision' => 'document_'.$decision, 'reason' => (self::DOC_TYPES[$x->type] ?? $x->type).($note ? ' — '.$note : ''), 'actor_id' => $by->id]);
        if ($decision === 'correction') {
            $c->update(['documents_status' => 'correction']);
            self::notify($c, 'Correction demandée : '.(self::DOC_TYPES[$x->type] ?? $x->type), $note);
        }
        Platform::audit($by, 'courier.document_'.$decision, 'courier', $c->public_id, after: ['document' => $x->public_id], reason: $note, companyId: $c->company_id);

        return $x;
    }

    public static function decide(CourierProfile $c, array $d, User $by): CourierProfile
    {
        if (! in_array($c->status, ['pending', 'rejected'], true)) {
            throw DomainError::conflict('courier_state', 'Dossier déjà traité.');
        }
        if (! empty($d['vehicle'])) {
            $c->vehicle = $d['vehicle'];
        }
        if (! empty($d['zone'])) {
            $c->zone = $d['zone'];
        }
        if ($d['decision'] !== 'approve' && mb_strlen(trim($d['reason'] ?? '')) < 10) {
            throw DomainError::rule('reason_required', 'Motif obligatoire (10 caractères minimum).');
        }
        if ($d['decision'] === 'approve') {
            if (! $c->vehicle) {
                throw DomainError::rule('vehicle_required', 'Précisez le véhicule du livreur.');
            }
            $docs = CourierDocument::where('courier_id', $c->id)->get();
            $missing = collect(self::requiredDocs($c->vehicle))->reject(fn ($t) => $docs->where('type', $t)->where('status', 'approved')->isNotEmpty());
            if ($missing->isNotEmpty()) {
                throw DomainError::rule('documents_incomplete', 'Pièces non validées : '.$missing->map(fn ($t) => self::docLabel($t, $c->vehicle))->implode(', ').'.');
            }
            if (self::motorized($c->vehicle) && ! $c->plate_number) {
                throw DomainError::rule('plate_required', 'Numéro de plaque d\'immatriculation manquant : le livreur doit le renseigner dans son dossier.');
            }
            // colis des particuliers et commerçants activés d'office à l'approbation (le livreur peut les couper ensuite)
            $c->fill(['status' => 'approved', 'documents_status' => 'approved', 'approved_at' => now(), 'marketplace_opt_in' => true]);
            if ($c->independent) { // sans entreprise : la plateforme autorise ; le livreur garde la main (D44)
                $c->fill(['marketplace' => true, 'marketplace_by' => $by->id, 'marketplace_at' => now()]);
            }
        } elseif ($d['decision'] === 'reject') {
            $c->fill(['status' => 'rejected', 'documents_status' => 'correction', 'available' => false]);
        } else {
            $c->fill(['documents_status' => 'on_hold']);
        }
        $c->save();
        $dec = ['approve' => 'approved', 'reject' => 'rejected', 'hold' => 'on_hold'][$d['decision']];
        CourierDecision::create(['courier_id' => $c->id, 'decision' => $dec, 'reason' => $d['reason'] ?? null, 'actor_id' => $by->id]);
        self::notify($c, ['approve' => 'Dossier approuvé : vous pouvez travailler sur la plateforme', 'reject' => 'Dossier refusé : corrections nécessaires', 'hold' => 'Dossier mis en attente'][$d['decision']], $d['reason'] ?? null);
        Platform::emit('courier.'.$d['decision'], 'courier', $c->public_id, $c->company_id);
        Platform::audit($by, 'courier.'.$d['decision'], 'courier', $c->public_id, after: ['status' => $c->status], reason: $d['reason'] ?? null, companyId: $c->company_id);

        return $c;
    }

    public static function suspend(CourierProfile $c, string $action, string $reason, User $by): CourierProfile
    {
        $before = ['status' => $c->status];
        if ($action === 'suspend') {
            if ($c->status !== 'approved') {
                throw DomainError::conflict('courier_state', 'Seul un livreur approuvé peut être suspendu.');
            }
            $c->update(['status' => 'suspended', 'available' => false, 'suspended_at' => now(), 'suspension_reason' => $reason]);
            self::withdrawOffers($c);
        } else {
            if ($c->status !== 'suspended') {
                throw DomainError::conflict('courier_state', 'Ce livreur n\'est pas suspendu.');
            }
            $c->update(['status' => 'approved', 'suspended_at' => null, 'suspension_reason' => null]);
        }
        CourierDecision::create(['courier_id' => $c->id, 'decision' => $action === 'suspend' ? 'suspended' : 'reactivated', 'reason' => $reason, 'actor_id' => $by->id]);
        self::notify($c, $action === 'suspend' ? 'Compte livreur suspendu par la plateforme' : 'Compte livreur réactivé', $reason);
        Platform::audit($by, 'courier.'.$action, 'courier', $c->public_id, $before, ['status' => $c->status], $reason, $c->company_id);

        return $c;
    }

    // ---------- rattachement (entreprise ↔ livreur) ----------

    public static function withdrawOffers(CourierProfile $c): void
    {
        RequestOffer::where('courier_id', $c->id)->whereIn('status', Marketplace::OPEN_OFFER)->update(['status' => 'withdrawn']);
    }

    /** Changement d'entreprise impossible avec une mission en cours ou un solde non réglé (soldes tenus par entreprise). */
    public static function assertMovable(CourierProfile $c, string $who): void
    {
        if (Assignment::where('courier_id', $c->id)->whereNotNull('active_shipment_id')->exists()) {
            throw DomainError::conflict('active_mission', $who === 'courier' ? 'Terminez d\'abord votre mission en cours.' : 'Ce livreur a une mission en cours : terminez-la ou réattribuez-la.');
        }
        $due = -1 * Ledger::balance("courier:{$c->id}:payable") - Ledger::balance("courier:{$c->id}:reserved");
        if ($due > 0) {
            throw DomainError::conflict('balance_due', $who === 'courier' ? 'Un solde reste à vous verser par votre entreprise actuelle : réglez-le avant de changer.' : 'Un solde reste dû à ce livreur : versez-le avant de le retirer.');
        }
    }

    private static function moveTo(CourierProfile $c, DeliveryCompany $to, bool $independent, User $by, string $decision, ?string $reason): void
    {
        self::withdrawOffers($c);
        $from = $c->company_id;
        $c->update(['company_id' => $to->id, 'independent' => $independent, 'available' => false,
            'marketplace' => $independent, 'marketplace_by' => $by->id, 'marketplace_at' => now()]);
        CourierDecision::create(['courier_id' => $c->id, 'decision' => $decision, 'reason' => trim($to->trade_name.($reason ? ' — '.$reason : '')), 'actor_id' => $by->id]);
        Platform::emit('courier.company_changed', 'courier', $c->public_id, $to->id, ['from' => $from]);
    }

    public static function invite(DeliveryCompany $co, string $contact, User $by): CourierAffiliation
    {
        $contact = trim($contact);
        if (str_contains($contact, '@')) {
            $u = User::where('email', mb_strtolower($contact))->first();
        } else {
            $digits = preg_replace('/\D/', '', $contact);
            $digits = str_starts_with($digits, '225') && strlen($digits) === 13 ? substr($digits, 3) : $digits;
            if (strlen($digits) !== 10) {
                throw ValidationException::withMessages(['contact' => 'Saisissez l\'e-mail ou le numéro du livreur (+225 suivi de 10 chiffres).']);
            }
            $u = User::where('phone', '+225'.$digits)->whereHas('courierProfile')->first();
        }
        $c = $u ? CourierProfile::where('user_id', $u->id)->first() : null;
        if ($c && $c->company_id === $co->id && ! $c->independent) {
            throw DomainError::conflict('already_member', 'Ce livreur fait déjà partie de votre entreprise.');
        }
        if (! $c || $c->status !== 'approved' || $c->restricted_at || ! $c->independent || $u->status !== 'active') {
            throw ValidationException::withMessages(['contact' => 'Aucun livreur approuvé et libre avec ce contact. Il doit s\'inscrire dans l\'application Donigo Livreur, être approuvé par la plateforme et ne travailler pour aucune autre entreprise.']);
        }

        return DB::transaction(function () use ($co, $c, $by) {
            CourierAffiliation::where(['courier_id' => $c->id, 'company_id' => $co->id, 'status' => 'pending'])->update(['status' => 'cancelled', 'responded_at' => now()]);
            $a = CourierAffiliation::create(['courier_id' => $c->id, 'company_id' => $co->id, 'status' => 'pending', 'invited_by' => $by->id, 'expires_at' => now()->addDays(self::INVITE_DAYS)]);
            self::notify($c, $co->trade_name.' vous invite à rejoindre sa flotte', 'Ouvrez Compte pour accepter ou refuser.');

            return $a;
        });
    }

    public static function respond(CourierProfile $c, CourierAffiliation $a, bool $accept, User $by): CourierProfile
    {
        return DB::transaction(function () use ($c, $a, $accept, $by) {
            $a = CourierAffiliation::whereKey($a->id)->lockForUpdate()->first();
            if ($a->status !== 'pending' || $a->expires_at->isPast()) {
                throw DomainError::conflict('invitation_closed', 'Invitation expirée ou déjà traitée.');
            }
            $co = DeliveryCompany::find($a->company_id);
            if ($accept) {
                $c = CourierProfile::whereKey($c->id)->lockForUpdate()->first();
                if (! $c->independent) {
                    throw DomainError::conflict('already_affiliated', 'Quittez d\'abord votre entreprise actuelle.');
                }
                if ($c->status !== 'approved' || ! $co || $co->status !== 'approved') {
                    throw DomainError::conflict('invitation_closed', 'Invitation impossible à accepter pour le moment.');
                }
                self::assertMovable($c, 'courier');
                self::moveTo($c, $co, false, $by, 'joined', null);
                CourierAffiliation::where('courier_id', $c->id)->where('status', 'pending')->whereKeyNot($a->id)->update(['status' => 'cancelled', 'responded_at' => now()]);
            }
            $a->update(['status' => $accept ? 'accepted' : 'declined', 'responded_at' => now()]);
            if ($a->invited_by && ($inviter = User::find($a->invited_by))) {
                Tenant::notifyUser($inviter, 'courier', ($by->name).($accept ? ' a rejoint votre flotte' : ' a décliné votre invitation'), $accept ? '/pro/livreurs/'.$c->public_id : '/pro/livreurs');
            }
            Platform::audit($by, $accept ? 'courier.joined' : 'courier.invitation_declined', 'courier', $c->public_id, after: ['company' => $co?->public_id], companyId: $a->company_id, role: '—');

            return $c->fresh();
        });
    }

    /** Retour au réseau plateforme : départ du livreur ou retrait par l'entreprise. */
    public static function release(CourierProfile $c, User $by, string $who, ?string $reason): CourierProfile
    {
        if ($c->independent) {
            throw DomainError::conflict('not_affiliated', 'Ce livreur ne fait partie d\'aucune entreprise.');
        }
        $net = Marketplace::network();
        if (! $net) {
            throw DomainError::conflict('network_missing', 'Réseau plateforme non configuré : contactez l\'administration.');
        }
        self::assertMovable($c, $who);
        $old = DeliveryCompany::find($c->company_id);
        self::moveTo($c, $net, true, $by, $who === 'courier' ? 'left' : 'removed', $reason);
        if ($who === 'company') {
            self::notify($c, ($old?->trade_name ?? 'Votre entreprise').' vous a retiré de sa flotte', ($reason ? $reason.' — ' : '').'Vous restez livreur indépendant sur la plateforme.');
        }

        return $c->fresh();
    }
}
