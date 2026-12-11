<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\IntegrationConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class IntegrationsTest extends PlatformTestCase
{
    private const KEY = 'AIzaSyTEST-not-a-real-key-1234WXYZ';

    private function save(string $key, array $body)
    {
        return $this->postJson("/api/v1/platform/integrations/$key", ['action' => 'save'] + $body);
    }

    public function test_secrets_are_encrypted_masked_reauth_and_never_logged(): void
    {
        $o = $this->platformUser();
        $list = $this->as($o)->getJson('/api/v1/platform/settings')->assertOk()->json('integrations');
        $this->assertSame(['maps', 'payments.aggregator'], array_slice(array_column($list, 'key'), 0, 2));
        $maps = collect($list)->firstWhere('key', 'maps');
        $this->assertSame('not_configured', $maps['status']);
        $this->assertContains('server_key', array_column($maps['secret_fields'], 'key'));

        // ré-authentification obligatoire
        $this->as($o)->postJson('/api/v1/platform/integrations/maps', ['action' => 'save', 'provider' => 'google', 'secret' => ['server_key' => self::KEY]])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['password']]]);
        $this->as($o)->save('maps', ['provider' => 'google', 'secret' => ['server_key' => self::KEY], 'password' => 'mauvais'])->assertStatus(422);
        // champ requis + fournisseur inconnu
        $this->as($o)->save('maps', ['provider' => 'google', 'password' => 'Secret-Passw0rd!'])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['secret.server_key']]]);
        $this->as($o)->save('maps', ['provider' => 'bing', 'secret' => ['server_key' => self::KEY], 'password' => 'Secret-Passw0rd!'])->assertStatus(422);

        $r = $this->as($o)->save('maps', ['provider' => 'google', 'secret' => ['server_key' => self::KEY, 'web_key' => 'AIzaWEB-5678'], 'password' => 'Secret-Passw0rd!'])->assertOk();
        $this->assertStringNotContainsString(self::KEY, $r->getContent());
        $row = collect($r->json('integrations'))->firstWhere('key', 'maps');
        $this->assertSame('configured', $row['status']);
        $this->assertSame('••••WXYZ', collect($row['secret_fields'])->firstWhere('key', 'server_key')['hint']);
        $this->assertFalse(collect($row['secret_fields'])->firstWhere('key', 'ios_key')['set']);
        $raw = DB::table('integration_configs')->where('key', 'maps')->value('secret');
        $this->assertStringNotContainsString(self::KEY, $raw);
        $this->assertSame(self::KEY, IntegrationConfig::where('key', 'maps')->first()->secrets()['server_key']);
        $this->assertStringNotContainsString(self::KEY, json_encode(AuditLog::where('object_id', 'maps')->get()->toArray()));
        $this->assertStringNotContainsString(self::KEY, $this->as($o)->getJson('/api/v1/platform/settings')->getContent());

        // secret vide conservé ; effacement d'un secret facultatif
        $this->as($o)->save('maps', ['provider' => 'google', 'secret' => ['server_key' => ''], 'clear' => ['web_key'], 'password' => 'Secret-Passw0rd!'])->assertOk();
        $m = IntegrationConfig::where('key', 'maps')->first()->secrets();
        $this->assertSame(self::KEY, $m['server_key']);
        $this->assertArrayNotHasKey('web_key', $m);
    }

    public function test_connection_tests_real_adapters_and_blocked_providers(): void
    {
        $o = $this->platformUser();
        Http::fake(['maps.googleapis.com/*' => Http::sequence()->push(['status' => 'REQUEST_DENIED', 'error_message' => 'API key not valid'])->push(['status' => 'OK', 'results' => []])]);
        $this->as($o)->save('maps', ['provider' => 'google', 'secret' => ['server_key' => self::KEY], 'password' => 'Secret-Passw0rd!'])->assertOk();
        $t = $this->as($o)->postJson('/api/v1/platform/integrations/maps', ['action' => 'test'])->assertOk()->json('integrations');
        $this->assertSame('configured', collect($t)->firstWhere('key', 'maps')['status']);
        $this->assertStringContainsString('REQUEST_DENIED', collect($t)->firstWhere('key', 'maps')['last_test_result']);
        $t = $this->as($o)->postJson('/api/v1/platform/integrations/maps', ['action' => 'test'])->assertOk()->json('integrations');
        $this->assertSame('active', collect($t)->firstWhere('key', 'maps')['status']);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'geocode/json') && $req['key'] === self::KEY);
        $t = $this->as($o)->postJson('/api/v1/platform/integrations/maps', ['action' => 'disable'])->assertOk()->json('integrations');
        $this->assertSame('configured', collect($t)->firstWhere('key', 'maps')['status']);

        // paiement : clés stockées, jamais activé sans connecteur
        $this->as($o)->save('payments.aggregator', ['provider' => 'cinetpay', 'mode' => 'test', 'public' => ['merchant_id' => '123456'], 'secret' => ['api_key' => 'sk_test_abcdef'], 'password' => 'Secret-Passw0rd!'])->assertOk();
        $t = $this->as($o)->postJson('/api/v1/platform/integrations/payments.aggregator', ['action' => 'test'])->assertOk()->json('integrations');
        $p = collect($t)->firstWhere('key', 'payments.aggregator');
        $this->assertSame('configured', $p['status']);
        $this->assertStringContainsString('BLOQUÉE', $p['last_test_result']);
        $this->assertSame('123456', $p['public_fields'][0]['value']);
        $this->assertFalse($p['testable']);

        // validations spécifiques
        $this->as($o)->save('push', ['provider' => 'firebase', 'public' => ['project_id' => 'donigo'], 'secret' => ['service_account' => '{"type":"user"}'], 'password' => 'Secret-Passw0rd!'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['secret.service_account']]]);
        $this->as($o)->save('sms', ['provider' => 'twilio', 'public' => ['sender' => 'NOM-TROP-LONG-123'], 'secret' => ['api_key' => 'x'], 'password' => 'Secret-Passw0rd!'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['public.sender']]]);
        $this->as($o)->postJson('/api/v1/platform/integrations/inconnu', ['action' => 'test'])->assertNotFound();
    }

    public function test_only_settings_update_can_configure(): void
    {
        $viewer = $this->platformUser('auditor');
        $this->as($viewer)->getJson('/api/v1/platform/settings')->assertOk();
        $this->as($viewer)->save('maps', ['provider' => 'google', 'secret' => ['server_key' => self::KEY], 'password' => 'Secret-Passw0rd!'])->assertStatus(403);
        $this->assertNull(IntegrationConfig::where('key', 'maps')->value('secret'));
    }
}
