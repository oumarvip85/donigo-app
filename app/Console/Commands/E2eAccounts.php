<?php

namespace App\Console\Commands;

use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Comptes de recette des applications mobiles (tests de persistance de session sur émulateur).
 * Refusé hors de l'environnement « e2e » : n'écrit JAMAIS dans la base de production.
 */
class E2eAccounts extends Command
{
    protected $signature = 'e2e:accounts {--revoke= : révoque les jetons de l\'application b|l|d}';

    protected $description = 'Recette mobile : crée les comptes de test (environnement e2e uniquement)';

    public const PASSWORD = 'Recette2026Passw0rdX';

    public function handle(): int
    {
        if (! app()->environment('e2e')) {
            $this->error('Refusé : commande réservée à l\'environnement e2e.');

            return self::FAILURE;
        }
        if ($p = $this->option('revoke')) {
            $n = DB::table('personal_access_tokens')->where('name', 'like', $p.':%')->delete();
            $this->info("revoked=$n");

            return self::SUCCESS;
        }
        DB::transaction(function () {
            $co = DeliveryCompany::firstOrCreate(['legal_name' => 'Recette Transport SARL'], ['trade_name' => 'Recette Transport', 'city' => 'Abidjan', 'contact_name' => 'Recette',
                'contact_email' => 'ops@e2e.test', 'contact_phone' => '+2250700000001', 'status' => 'approved', 'approved_at' => now(), 'source' => 'admin']);
            Rbac::syncTenant($co->id);
            $mk = fn (string $email, string $first) => User::updateOrCreate(['email' => $email], ['name' => $first.' Recette', 'first_name' => $first, 'last_name' => 'Recette',
                'phone' => '+22507'.random_int(10000000, 99999999), 'password' => self::PASSWORD, 'status' => 'active', 'email_verified_at' => now(), 'preferences' => ['onboarding' => 'sender']]);
            $mk('recette.b@e2e.test', 'Expediteur');
            $courier = $mk('recette.l@e2e.test', 'Livreur');
            CourierProfile::firstOrCreate(['user_id' => $courier->id], ['company_id' => $co->id, 'independent' => false, 'status' => 'approved', 'documents_status' => 'complete']);
            $admin = $mk('recette.d@e2e.test', 'Gerant');
            Membership::firstOrCreate(['user_id' => $admin->id, 'scope' => 'tenant', 'scope_id' => $co->id],
                ['role_id' => Role::where(['scope' => 'tenant', 'scope_id' => $co->id, 'key' => 'tenant_admin'])->value('id'), 'status' => 'active']);
        });
        $this->info('ok');

        return self::SUCCESS;
    }
}
