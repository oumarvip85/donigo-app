<?php

namespace App\Support;

use App\Models\Membership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Matrice RBAC serveur. Les permissions sont "module.verbe".
 * Les rôles système plateforme sont créés par le seeder ; les rôles personnalisés
 * ne peuvent contenir que des permissions détenues par leur créateur.
 */
class Rbac
{
    /** Catalogue des permissions plateforme : clé => [module, libellé]. */
    public const PLATFORM = [
        'dashboard.read' => ['Vue d\'ensemble', 'Consulter la vue d\'ensemble'],
        'partners.read' => ['Partenaires', 'Consulter les partenaires'],
        'partners.create' => ['Partenaires', 'Créer et modifier les dossiers partenaires'],
        'partners.approve' => ['Partenaires', 'Approuver ou refuser un partenaire'],
        'partners.suspend' => ['Partenaires', 'Suspendre ou réactiver un partenaire'],
        'partners.invite' => ['Partenaires', 'Inviter le responsable d\'un partenaire'],
        'partners.documents' => ['Partenaires', 'Consulter les pièces privées'],
        'couriers.read' => ['Réseau', 'Consulter les livreurs du réseau'],
        'couriers.restrict' => ['Réseau', 'Restreindre un livreur'],
        'couriers.verify' => ['Réseau', 'Vérifier les pièces et approuver les livreurs'],
        'couriers.suspend' => ['Réseau', 'Suspendre ou réactiver un livreur'],
        'shippers.read' => ['Réseau', 'Consulter les expéditeurs'],
        'shippers.suspend' => ['Réseau', 'Suspendre un expéditeur'],
        'shipments.read' => ['Réseau', 'Consulter les livraisons'],
        'plans.read' => ['Finance', 'Consulter les offres'],
        'plans.update' => ['Finance', 'Créer, modifier, archiver les offres'],
        'invoices.read' => ['Finance', 'Consulter les factures plateforme'],
        'payouts.read' => ['Finance', 'Consulter les reversements'],
        'payouts.prepare' => ['Finance', 'Préparer un lot de reversement'],
        'payouts.approve' => ['Finance', 'Valider ou annuler un lot'],
        'payouts.confirm' => ['Finance', 'Confirmer le traitement avec preuve'],
        'reconciliation.read' => ['Finance', 'Consulter le rapprochement'],
        'reconciliation.reconcile' => ['Finance', 'Rapprocher et signaler des écarts'],
        'disputes.read' => ['Assistance', 'Consulter les litiges'],
        'disputes.assign' => ['Assistance', 'Assigner et demander des éléments'],
        'disputes.decide' => ['Assistance', 'Décider d\'un litige'],
        'tickets.read' => ['Assistance', 'Consulter les tickets'],
        'tickets.reply' => ['Assistance', 'Répondre, créer, noter, résoudre'],
        'tickets.assign' => ['Assistance', 'Attribuer les tickets'],
        'broadcasts.read' => ['Assistance', 'Consulter les diffusions'],
        'broadcasts.send' => ['Assistance', 'Programmer et envoyer une diffusion'],
        'templates.read' => ['Configuration', 'Consulter les gabarits de colis'],
        'templates.update' => ['Configuration', 'Gérer les gabarits de colis'],
        'promotions.read' => ['Configuration', 'Consulter les promotions'],
        'promotions.update' => ['Configuration', 'Gérer les promotions'],
        'team.read' => ['Configuration', 'Consulter l\'équipe'],
        'team.manage' => ['Configuration', 'Inviter, modifier, révoquer, créer des rôles'],
        'audit.read' => ['Configuration', 'Consulter le journal'],
        'system.read' => ['Configuration', 'Consulter l\'état du système'],
        'system.run' => ['Configuration', 'Relancer les vérifications'],
        'settings.read' => ['Configuration', 'Consulter les paramètres'],
        'settings.update' => ['Configuration', 'Modifier les paramètres et intégrations'],
        'exports.create' => ['Exports', 'Exporter des données filtrées'],
    ];

    /** Rôles système plateforme : clé => [nom, rang, permissions ('*' = toutes)]. */
    public const PLATFORM_ROLES = [
        'owner' => ['Propriétaire', 100, ['*']],
        'platform_admin' => ['Administrateur délégué', 80, [
            'dashboard.read', 'partners.read', 'partners.create', 'partners.approve', 'partners.suspend', 'partners.invite', 'partners.documents',
            'couriers.read', 'couriers.restrict', 'couriers.verify', 'couriers.suspend', 'shippers.read', 'shippers.suspend', 'shipments.read', 'plans.read', 'plans.update',
            'templates.read', 'templates.update', 'promotions.read', 'promotions.update', 'broadcasts.read', 'broadcasts.send',
            'team.read', 'audit.read', 'system.read', 'system.run', 'settings.read', 'exports.create', 'tickets.read', 'disputes.read',
        ]],
        'finance' => ['Finance plateforme', 60, [
            'dashboard.read', 'partners.read', 'shipments.read', 'plans.read', 'invoices.read', 'payouts.read', 'payouts.prepare',
            'payouts.approve', 'payouts.confirm', 'reconciliation.read', 'reconciliation.reconcile', 'exports.create',
        ]],
        'support' => ['Support plateforme', 40, [
            'dashboard.read', 'disputes.read', 'disputes.assign', 'disputes.decide', 'tickets.read', 'tickets.reply', 'tickets.assign', 'shipments.read',
        ]],
        'auditor' => ['Auditeur', 30, [
            'dashboard.read', 'partners.read', 'couriers.read', 'shippers.read', 'shipments.read', 'plans.read', 'invoices.read', 'payouts.read',
            'reconciliation.read', 'disputes.read', 'tickets.read', 'broadcasts.read', 'templates.read', 'promotions.read', 'team.read',
            'audit.read', 'system.read', 'settings.read', 'exports.create',
        ]],
    ];

    /** Catalogue des permissions tenant (entreprise de livraison) : clé => [module, libellé]. */
    public const TENANT = [
        'dashboard.read' => ['Opérations', 'Consulter la vue d\'ensemble et la carte'],
        'missions.read' => ['Opérations', 'Consulter les missions'],
        'missions.assign' => ['Opérations', 'Attribuer, réattribuer, retours'],
        'missions.cancel' => ['Opérations', 'Annuler une mission avant collecte'],
        'incidents.read' => ['Opérations', 'Consulter les incidents'],
        'incidents.manage' => ['Opérations', 'Traiter les incidents'],
        'tours.read' => ['Opérations', 'Consulter les tournées'],
        'tours.manage' => ['Opérations', 'Créer et attribuer les tournées'],
        'couriers.read' => ['Flotte', 'Consulter les livreurs'],
        'couriers.invite' => ['Flotte', 'Inviter des livreurs approuvés'],
        'couriers.verify' => ['Flotte', 'Autoriser les colis des particuliers'],
        'couriers.suspend' => ['Flotte', 'Retirer un livreur de la flotte'],
        'pricing.read' => ['Flotte', 'Consulter zones, tarifs et services'],
        'pricing.update' => ['Flotte', 'Modifier zones, tarifs et services'],
        'merchants.read' => ['Clients', 'Consulter les comptes professionnels'],
        'merchants.manage' => ['Clients', 'Créer et modifier les dossiers commerçants'],
        'merchants.approve' => ['Clients', 'Approuver, refuser, suspendre un commerçant'],
        'shippers.read' => ['Clients', 'Consulter les expéditeurs particuliers'],
        'shippers.restrict' => ['Clients', 'Restreindre un expéditeur'],
        'claims.read' => ['Clients', 'Consulter les réclamations'],
        'claims.decide' => ['Clients', 'Instruire et décider les réclamations'],
        'refunds.read' => ['Gestion', 'Consulter les remboursements'],
        'refunds.prepare' => ['Gestion', 'Préparer un remboursement'],
        'refunds.approve' => ['Gestion', 'Approuver ou refuser un remboursement'],
        'refunds.confirm' => ['Gestion', 'Confirmer un remboursement avec preuve'],
        'reviews.read' => ['Clients', 'Consulter les avis'],
        'reviews.moderate' => ['Clients', 'Masquer un avis'],
        'tickets.read' => ['Clients', 'Consulter l\'assistance'],
        'tickets.reply' => ['Clients', 'Répondre, attribuer, résoudre'],
        'payouts.read' => ['Gestion', 'Consulter les reversements'],
        'payouts.prepare' => ['Gestion', 'Préparer un lot de reversement'],
        'payouts.approve' => ['Gestion', 'Approuver ou refuser un lot'],
        'payouts.confirm' => ['Gestion', 'Enregistrer la référence de paiement'],
        'cod.read' => ['Gestion', 'Consulter les encaissements COD'],
        'cod.record' => ['Gestion', 'Enregistrer une remise d\'espèces'],
        'cod.reconcile' => ['Gestion', 'Rapprocher et signaler un écart'],
        'promotions.read' => ['Gestion', 'Consulter les promotions'],
        'promotions.update' => ['Gestion', 'Gérer les promotions'],
        'reports.read' => ['Gestion', 'Consulter les rapports'],
        'templates.read' => ['Gestion', 'Consulter les modèles de messages'],
        'templates.update' => ['Gestion', 'Gérer les modèles de messages'],
        'team.read' => ['Gestion', 'Consulter l\'équipe'],
        'team.manage' => ['Gestion', 'Inviter, modifier, révoquer, créer des rôles'],
        'audit.read' => ['Gestion', 'Consulter le journal'],
        'settings.read' => ['Gestion', 'Consulter les paramètres'],
        'settings.update' => ['Gestion', 'Modifier les paramètres'],
        'exports.create' => ['Gestion', 'Exporter des données filtrées'],
    ];

    /** Rôles système de chaque tenant : clé => [nom, rang, permissions ('*' = toutes)]. */
    public const TENANT_ROLES = [
        'tenant_admin' => ['Administrateur entreprise', 100, ['*']],
        'dispatcher' => ['Dispatcher', 60, [
            'dashboard.read', 'missions.read', 'missions.assign', 'missions.cancel', 'incidents.read', 'incidents.manage', 'tours.read', 'tours.manage',
            'couriers.read', 'couriers.suspend', 'pricing.read', 'merchants.read', 'shippers.read', 'claims.read', 'tickets.read', 'reviews.read', 'reports.read', 'exports.create',
        ]],
        'courier_verifier' => ['Gestionnaire flotte', 50, ['dashboard.read', 'couriers.read', 'couriers.invite', 'couriers.verify']],
        'accountant' => ['Comptable', 50, [
            'dashboard.read', 'missions.read', 'merchants.read', 'claims.read', 'refunds.read', 'refunds.prepare', 'refunds.approve', 'refunds.confirm',
            'payouts.read', 'payouts.prepare', 'payouts.approve', 'payouts.confirm', 'cod.read', 'cod.record', 'cod.reconcile', 'reports.read', 'exports.create',
        ]],
        'support' => ['Support', 40, [
            'dashboard.read', 'missions.read', 'incidents.read', 'claims.read', 'claims.decide', 'tickets.read', 'tickets.reply', 'shippers.read', 'reviews.read', 'refunds.read',
        ]],
    ];

    /** Catalogue des permissions commerçant (organisation expéditrice) : clé => [module, libellé]. */
    public const MERCHANT = [
        'dashboard.read' => ['Accueil', 'Consulter le tableau de bord'],
        'shipments.read' => ['Envois', 'Consulter les lots et colis'],
        'shipments.create' => ['Envois', 'Créer des lots et des colis'],
        'labels.print' => ['Envois', 'Générer les étiquettes'],
        'cod.read' => ['Encaissements', 'Consulter les encaissements'],
        'payouts.read' => ['Encaissements', 'Consulter les fonds et reversements'],
        'payouts.request' => ['Encaissements', 'Demander un reversement'],
        'payout_account.manage' => ['Encaissements', 'Modifier le compte de versement'],
        'invoices.read' => ['Facturation', 'Consulter factures et dépenses'],
        'billing.manage' => ['Facturation', 'Modifier les informations de facturation'],
        'team.read' => ['Équipe', 'Consulter l\'équipe'],
        'team.manage' => ['Équipe', 'Inviter, modifier, révoquer'],
        'support.use' => ['Assistance', 'Écrire au support'],
        'organization.manage' => ['Compte', 'Modifier le dossier de l\'organisation'],
    ];

    /** Rôles système de chaque organisation expéditrice. */
    public const MERCHANT_ROLES = [
        'merchant_owner' => ['Propriétaire commerçant', 100, ['*']],
        'merchant_shipper' => ['Employé expédition', 50, ['dashboard.read', 'shipments.read', 'shipments.create', 'labels.print', 'support.use', 'team.read']],
        'merchant_accountant' => ['Comptable', 40, ['dashboard.read', 'shipments.read', 'cod.read', 'payouts.read', 'invoices.read', 'billing.manage', 'team.read', 'support.use']],
    ];

    public static function syncMerchant(int $merchantId): void
    {
        $all = Permission::where('scope', 'merchant')->get()->mapWithKeys(fn ($p) => [substr($p->key, 2) => $p->id]);
        foreach (self::MERCHANT_ROLES as $key => [$name, $rank, $perms]) {
            $role = Role::updateOrCreate(['scope' => 'merchant', 'scope_id' => $merchantId, 'key' => $key], ['name' => $name, 'rank' => $rank, 'is_system' => true]);
            $role->permissions()->sync($perms === ['*'] ? $all->values() : $all->only($perms)->values());
        }
    }

    /** Crée ou resynchronise les rôles système d'un tenant (les rôles personnalisés ne sont pas touchés). */
    public static function syncTenant(int $companyId): void
    {
        $all = Permission::where('scope', 'tenant')->get()->mapWithKeys(fn ($p) => [substr($p->key, 2) => $p->id]);
        foreach (self::TENANT_ROLES as $key => [$name, $rank, $perms]) {
            $role = Role::firstOrCreate(['scope' => 'tenant', 'scope_id' => $companyId, 'key' => $key], ['name' => $name, 'rank' => $rank, 'is_system' => true]);
            $role->permissions()->sync($perms === ['*'] ? $all->values() : $all->only($perms)->values());
        }
        Role::firstOrCreate(['scope' => 'courier', 'scope_id' => $companyId, 'key' => 'courier'], ['name' => 'Livreur', 'rank' => 10, 'is_system' => true]);
    }

    public static function sync(): void
    {
        DB::transaction(function () {
            foreach (self::PLATFORM as $key => [$module, $label]) {
                Permission::updateOrCreate(['key' => $key], ['scope' => 'platform', 'module' => $module, 'label' => $label]);
            }
            $all = Permission::where('scope', 'platform')->pluck('id', 'key');
            foreach (self::PLATFORM_ROLES as $key => [$name, $rank, $perms]) {
                $role = Role::updateOrCreate(['scope' => 'platform', 'scope_id' => null, 'key' => $key], ['name' => $name, 'rank' => $rank, 'is_system' => true]);
                $ids = $perms === ['*'] ? $all->values() : $all->only($perms)->values();
                $role->permissions()->sync($ids);
            }
            foreach (self::TENANT as $key => [$module, $label]) {
                Permission::updateOrCreate(['key' => 't:'.$key], ['scope' => 'tenant', 'module' => $module, 'label' => $label]);
            }
            foreach (Role::where('scope', 'tenant')->distinct()->pluck('scope_id') as $cid) {
                self::syncTenant((int) $cid);
            }
            foreach (self::MERCHANT as $key => [$module, $label]) {
                Permission::updateOrCreate(['key' => 'm:'.$key], ['scope' => 'merchant', 'module' => $module, 'label' => $label]);
            }
            foreach (Role::where('scope', 'merchant')->distinct()->pluck('scope_id') as $mid) {
                self::syncMerchant((int) $mid);
            }
        });
    }

    public static function permissionsOf(User $user, string $scope, ?int $scopeId = null): array
    {
        $bag = app()->bound('request') ? request()->attributes : null;
        $k = 'perms|'.$user->id.'|'.$scope.'|'.$scopeId.'|'.$user->session_version;
        if ($bag && $bag->has($k)) {
            return $bag->get($k);
        }
        $cache = [];
        if ($user->status !== 'active') {
            return [];
        }
        $m = Membership::where('user_id', $user->id)->where('scope', $scope)
            ->where('status', 'active')
            ->when($scopeId === null, fn ($q) => $q->whereNull('scope_id'), fn ($q) => $q->where('scope_id', $scopeId))
            ->with('role.permissions')->first();

        $perms = $m ? $m->role->permissions->pluck('key')->map(fn ($k) => (str_starts_with($k, 't:') || str_starts_with($k, 'm:')) ? substr($k, 2) : $k)->all() : [];
        $bag?->set($k, $perms);

        return $perms;
    }

    public static function flush(): void
    {
        // Le cache statique est par requête ; rien à faire entre requêtes.
    }
}
