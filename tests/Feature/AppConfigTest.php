<?php

namespace Tests\Feature;

use App\Models\AuditLog;

/** Fonctions des applications réglées depuis le tableau de bord super administrateur : console, configuration publique, refus serveur. */
class AppConfigTest extends TenantTestCase
{
    use MarketplaceSetup;

    private function req(array $over = []): array
    {
        return $over + ['pickup_label' => 'Riviera 2', 'pickup_commune' => 'Cocody', 'pickup_lat' => self::PICKUP['lat'], 'pickup_lng' => self::PICKUP['lng'],
            'pickup_contact' => 'Aya Traoré', 'pickup_phone' => '+2250102030405', 'dropoff_label' => 'Zone 4', 'dropoff_commune' => 'Marcory', 'dropoff_lat' => 5.30, 'dropoff_lng' => -3.98,
            'recipient_phone' => '+2250708090807', 'parcel_description' => 'Carton', 'proposed_price_xof' => 2000, 'payment_mode' => 'cash_delivery'];
    }

    private function setFeatures(array $f, int $status = 200)
    {
        $v = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->assertOk()->json('data.version');

        return $this->as($this->owner)->putJson('/api/v1/platform/settings/apps', ['features' => $f, 'version' => $v, 'confirm_sensitive' => true])->assertStatus($status);
    }

    public function test_features_toggled_from_console_are_hidden_and_refused(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();

        // par défaut : tout est activé, configuration publique par application
        $this->getJson('/api/v1/app-config/expediteur')->assertOk()->assertJsonPath('data.features.scheduled', true)->assertJsonPath('data.features.station', true)->assertJsonMissingPath('data.features.company_map');
        $this->getJson('/api/v1/app-config/livreur')->assertOk()->assertJsonPath('data.features.counter_offer', true)->assertJsonMissingPath('data.features.claims');
        $this->getJson('/api/v1/app-config/entreprise')->assertOk()->assertJsonPath('data.features.company_map', true);
        $this->getJson('/api/v1/app-config/autre')->assertNotFound();
        $cat = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->assertOk()->json('data.features');
        $this->assertSame('Livraison programmée', collect($cat)->firstWhere('key', 'scheduled')['label']);

        // garde-fous : confirmation, fonction inconnue, au moins un mode de paiement
        $v = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data.version');
        $this->as($this->owner)->putJson('/api/v1/platform/settings/apps', ['features' => ['scheduled' => false], 'version' => $v])->assertStatus(422)->assertJsonPath('error.code', 'confirmation_required');
        $this->setFeatures(['inconnue' => false], 422)->assertJsonPath('error.code', 'unknown_feature');
        $this->setFeatures(['pay_pickup' => false, 'pay_delivery' => false], 422)->assertJsonPath('error.code', 'payment_required');

        $this->setFeatures(['scheduled' => false, 'station' => false, 'pay_delivery' => false, 'chat' => false, 'counter_offer' => false, 'group' => false, 'company_map' => false]);
        $this->assertTrue(AuditLog::where(['action' => 'settings.updated', 'object_id' => 'apps'])->exists());
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.scheduled', false)->assertJsonPath('data.features.immediate', true)->assertJsonPath('data.version', 1);
        $this->bt($stok)->getJson('/api/v1/sender/config')->assertJsonPath('data.features.station', false)
            ->assertJsonPath('data.payment_modes.0.value', 'cash_delivery')->assertJsonPath('data.payment_modes.0.available', false)->assertJsonPath('data.group.payment_modes', ['cash_pickup']);

        // refus serveur (même depuis une ancienne version de l'application)
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->req(['scheduled_at' => now()->addDay()->toIso8601String()]))->assertStatus(403)
            ->assertJsonPath('error.code', 'feature_disabled')->assertJsonPath('error.message', '« Livraison programmée » est désactivé pour le moment.');
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->req())->assertStatus(403)->assertJsonPath('error.message', '« Paiement à la livraison » est désactivé pour le moment.');
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->req(['kind' => 'station', 'station_company' => 'UTB', 'station_city' => 'Bouaké', 'station_fare_xof' => 3000, 'recipient_name' => 'Moussa']))
            ->assertStatus(403)->assertJsonPath('error.message', '« Expédition en gare » est désactivé pour le moment.');
        $this->bt($stok)->postJson('/api/v1/sender/groups', [])->assertStatus(403)->assertJsonPath('error.code', 'feature_disabled');
        $this->bt($stok)->getJson('/api/v1/sender/stations')->assertStatus(403);

        // fonctions encore actives : livraison immédiate payée à la collecte, puis contre-offre refusée au livreur
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->req(['payment_mode' => 'cash_pickup']))->assertCreated();
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'counter', 'price_xof' => 2500])->assertStatus(403)->assertJsonPath('error.message', '« Contre-offre » est désactivé pour le moment.');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $s = \App\Models\Shipment::firstOrFail();
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/messages", ['body' => 'Bonjour'])->assertStatus(403);

        // réactivation : la fonction revient immédiatement
        $this->setFeatures(['scheduled' => true]);
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.scheduled', true)->assertJsonPath('data.features.station', false);
    }

    public function test_company_features_apply_to_mobile_app_only(): void
    {
        $a = $this->company();
        $u = $this->member($a, 'tenant_admin', ['email' => 'mob@test.local']);
        $this->setFeatures(['company_map' => false, 'company_claims' => false]);
        $this->flushSession();
        app('auth')->forgetGuards();
        $t = $this->postJson('/api/v1/mobile/auth/tenant/token', ['email' => 'mob@test.local', 'password' => 'Tenant-Passw0rd!', 'device' => 'Pixel'])->assertOk()->json('token.value');
        $h = ['Authorization' => 'Bearer '.$t];
        $this->getJson('/api/v1/mobile/tenant/map', $h)->assertStatus(403)->assertJsonPath('error.code', 'feature_disabled');
        $this->getJson('/api/v1/mobile/tenant/claims', $h)->assertStatus(403);
        $this->getJson('/api/v1/mobile/tenant/dashboard', $h)->assertOk();
    }
}
