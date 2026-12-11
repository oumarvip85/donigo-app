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
            'couriers.read', 'couriers.restrict', 'shippers.read', 'shippers.suspend', 'shipments.read', 'plans.read', 'plans.update',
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

    /** Rôles tenant créés pour chaque entreprise de livraison (utilisés en phase D). */
    public const TENANT_ROLES = [
        'tenant_admin' => ['Administrateur entreprise', 100],
        'dispatcher' => ['Dispatcher', 60],
        'courier_verifier' => ['Vérificateur livreurs', 50],
        'accountant' => ['Comptable', 50],
        'support' => ['Support', 40],
    ];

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

        $perms = $m ? $m->role->permissions->pluck('key')->all() : [];
        $bag?->set($k, $perms);

        return $perms;
    }

    public static function flush(): void
    {
        // Le cache statique est par requête ; rien à faire entre requêtes.
    }
}
