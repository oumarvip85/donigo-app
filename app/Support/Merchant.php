<?php

namespace App\Support;

use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\MerchantTerms;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Contexte commerçant (organisation expéditrice, application B). L'organisation provient
 * exclusivement de la capacité du jeton (merchant:<id>) revérifiée contre le membership actif.
 */
class Merchant
{
    public static function org(?Request $r = null): MerchantOrganization
    {
        return ($r ?? request())->attributes->get('merchant') ?? throw new DomainError('merchant_required', 'Contexte commerçant requis.', 403);
    }

    public static function id(?Request $r = null): int
    {
        return self::org($r)->id;
    }

    public static function can(Request $r, string $perm): bool
    {
        return in_array($perm, Rbac::permissionsOf($r->user(), 'merchant', self::id($r)), true);
    }

    public static function requirePerm(Request $r, string $perm): void
    {
        if (! self::can($r, $perm)) {
            throw DomainError::forbidden('forbidden', 'Accès refusé : permission « '.$perm.' » requise.');
        }
    }

    public static function audit(Request $r, string $action, ?string $objectType = null, $objectId = null, ?array $before = null, ?array $after = null, ?string $reason = null, string $outcome = 'success', ?int $companyId = null)
    {
        return Platform::audit($r->user(), $action, $objectType, $objectId, $before, $after, $reason, $companyId, $outcome, $r->attributes->get('merchant_role'));
    }

    /** Relation approuvée avec un transporteur (public_id) et conditions en vigueur. */
    public static function relation(int $merchantId, string $companyPublicId): array
    {
        $rel = MerchantRelation::where('merchant_id', $merchantId)->whereHas('company', fn ($q) => $q->where('public_id', $companyPublicId))->first();
        if (! $rel) {
            throw new DomainError('not_found', 'Ressource introuvable.', 404);
        }
        if ($rel->status !== 'approved') {
            throw DomainError::forbidden('no_relation', 'Aucune relation approuvée avec ce transporteur.');
        }
        $terms = MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version, 'status' => 'approved'])->first();
        if (! $terms) {
            throw DomainError::forbidden('no_terms', 'Conditions commerciales non approuvées.');
        }

        return [$rel, $terms];
    }

    public static function membersWith(int $merchantId, string $perm)
    {
        return Membership::where(['scope' => 'merchant', 'scope_id' => $merchantId, 'status' => 'active'])->with('user')->get()
            ->filter(fn ($m) => $m->user && in_array($perm, Rbac::permissionsOf($m->user, 'merchant', $merchantId), true))->map(fn ($m) => $m->user);
    }

    /** Notification in-app aux membres habilités ; lien interne à l'application B (préfixe b:). */
    public static function notify(int $merchantId, string $perm, string $type, string $title, ?string $link = null, ?string $dedupe = null, ?string $body = null): void
    {
        foreach (self::membersWith($merchantId, $perm) as $u) {
            if (($u->preferences['notify_'.$type] ?? true) === false) {
                continue;
            }
            $attrs = ['user_id' => $u->id, 'type' => $type, 'title' => $title, 'body' => $body, 'link' => 'b:'.$merchantId.':'.($link ?? '')];
            $dedupe ? InboxNotification::firstOrCreate(['dedupe_key' => 'm'.$merchantId.':'.$dedupe.':'.$u->id], $attrs) : InboxNotification::create($attrs);
        }
    }

    public static function isMerchantUser(User $u): bool
    {
        return Membership::where(['user_id' => $u->id, 'scope' => 'merchant'])->whereIn('status', ['active'])->exists() || in_array($u->preferences['onboarding'] ?? null, ['merchant', 'sender'], true);
    }
}
