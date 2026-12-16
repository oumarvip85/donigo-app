<?php

namespace Tests\Feature;

use App\Models\IntegrationConfig;
use App\Support\Sms;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** ChapChapSend : clé X-Api-Key, template validé, statut interrogé (pas de rappel), aucune fuite de la clé. */
class SmsChapChapSendTest extends PlatformTestCase
{
    private const KEY = 'ccs_live_not_real_123456789';

    private const TPL = '0199a1b2-aaaa-7c3d-9b20-5d2a1f6b7c90';

    private function configure($o, array $public = [])
    {
        return $this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'save', 'provider' => 'chapchapsend', 'public' => $public + ['sender' => '', 'test_template' => self::TPL], 'secret' => ['api_key' => self::KEY], 'password' => 'Secret-Passw0rd!']);
    }

    private function fake(array $templates, int $send = 201, string $status = 'delivered'): void
    {
        Http::fake([
            'api.chapchapsend.com/api/integrations/sms/templates' => Http::response(['items' => $templates]),
            'api.chapchapsend.com/api/integrations/sms/credits' => Http::response(['sms' => [['country_code' => 'CI', 'balance' => 18], ['country_code' => 'SN', 'balance' => 0]], 'whatsapp' => 200]),
            'api.chapchapsend.com/api/integrations/sms/send-template' => $send === 201
                ? Http::response(['message_id' => 'msg-42', 'to' => '+2250707070707', 'status' => 'sent', 'sender' => null], 201)
                : Http::response(['detail' => 'Téléphone passerelle hors ligne.'], $send),
            'api.chapchapsend.com/api/integrations/sms/messages/*' => Http::response(['message_id' => 'msg-42', 'status' => $status]),
        ]);
    }

    public function test_connection_test_send_and_delivery_status(): void
    {
        $o = $this->platformUser();
        // champs Orange non exigés ; template de test exigé
        $this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'save', 'provider' => 'chapchapsend', 'secret' => ['api_key' => self::KEY], 'password' => 'Secret-Passw0rd!'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['public.test_template']]])->assertJsonMissingPath('error.fields.public\.account');
        $this->configure($o)->assertOk();

        // template absent de la liste validée : pas d'activation
        $this->fake([['template_id' => 'autre', 'name' => 'Autre', 'required_variables' => []]]);
        $row = collect($this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'test'])->assertOk()->json('integrations'))->firstWhere('key', 'sms');
        $this->assertSame('configured', $row['status']);
        $this->assertStringContainsString('template de test', $row['last_test_result']);

        Http::swap(new Factory);
        $this->fake([['template_id' => self::TPL, 'name' => 'Test console', 'required_variables' => []]]);
        $r = $this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'test'])->assertOk();
        $this->assertStringNotContainsString(self::KEY, $r->getContent());
        $row = collect($r->json('integrations'))->firstWhere('key', 'sms');
        $this->assertSame(['active', true], [$row['status'], $row['send_test']]);
        $this->assertStringContainsString("solde SMS Côte d'Ivoire : 18 ; WhatsApp : 200", $row['last_test_result']);
        Http::assertNotSent(fn ($q) => str_contains($q->url(), 'send-template'));
        Http::assertSent(fn ($q) => $q->hasHeader('X-Api-Key', self::KEY));

        // SMS test : template de test, numéro E.164, pas de texte libre
        $this->as($o)->postJson('/api/v1/platform/integrations/sms/send-test', ['phone' => '07 07 07 07 07'])->assertOk()->assertJsonPath('ok', true)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'ChapChapSend') && str_contains($m, 'msg-42'));
        Http::assertSent(fn ($q) => str_ends_with($q->url(), '/send-template') && $q['to'] === '+2250707070707' && $q['template_id'] === self::TPL && ! isset($q['sender_name']) && ! isset($q['variables']));
        $log = DB::table('sms_messages')->latest('id')->first();
        $this->assertSame(['chapchapsend', 'sent', 'msg-42', null], [$log->provider, $log->status, $log->provider_id, $log->delivery_status]);

        // journal : statut relu chez ChapChapSend, sans URL d'accusé Orange
        $j = $this->as($o)->getJson('/api/v1/platform/integrations/sms/log')->assertOk()->assertJsonPath('provider', 'chapchapsend')->assertJsonPath('dr_url', null);
        $this->assertSame('DeliveredToTerminal', $j->json('data.0.delivery_status'));
        $this->as($o)->getJson('/api/v1/platform/integrations/sms/diagnostic')->assertOk()->assertJsonPath('verdict.state', 'ok');

        // envoi métier avec template et variables
        [$ok] = Sms::send('0505050505', '', 'delivery_code', true, ['id' => 'tpl-code', 'vars' => ['code' => 482913]]);
        $this->assertTrue($ok);
        Http::assertSent(fn ($q) => str_ends_with($q->url(), '/send-template') && $q['template_id'] === 'tpl-code' && $q['variables'] === ['code' => '482913']);
        // sans template : refus explicite, aucun appel
        [$ok, $msg] = Sms::send('0505050505', 'texte', 'other');
        $this->assertFalse($ok);
        $this->assertStringContainsString('aucun template', $msg);
    }

    public function test_event_templates_are_checked(): void
    {
        $o = $this->platformUser();
        $ev = '0199a1b2-aaaa-7c3d-9b20-5d2a1f6b7c91';
        $this->configure($o, ['tpl_recipient_code' => $ev])->assertOk();
        $test = ['template_id' => self::TPL, 'name' => 'Test console', 'required_variables' => []];
        $this->fake([$test]);
        $res = fn () => collect($this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'test'])->assertOk()->json('integrations'))->firstWhere('key', 'sms');
        $this->assertStringContainsString('livreur trouvé + code', $res()['last_test_result']);
        $this->assertSame('configured', $res()['status']);

        Http::swap(new Factory);
        $this->fake([$test, ['template_id' => $ev, 'name' => 'Code', 'required_variables' => ['code', 'montant']]]);
        $this->assertStringContainsString('montant', $res()['last_test_result']);

        Http::swap(new Factory);
        $this->fake([$test, ['template_id' => $ev, 'name' => 'Code', 'required_variables' => ['code', 'lien'], 'contact_variables' => ['prenom']]]);
        $r = $res();
        $this->assertSame('active', $r['status']);
        $this->assertStringContainsString('SMS automatiques : livreur trouvé + code', $r['last_test_result']);
        $this->assertSame('SMS livreur trouvé + code de remise', collect($r['public_fields'])->firstWhere('key', 'tpl_recipient_code')['short']);
    }

    public function test_refusal_is_reported_and_diagnosed(): void
    {
        $o = $this->platformUser();
        $this->configure($o, ['sender' => 'DoniGo'])->assertOk();
        IntegrationConfig::where('key', 'sms')->update(['status' => 'active']);
        $this->fake([['template_id' => self::TPL, 'name' => 'Test', 'required_variables' => []]], 409);
        $this->as($o)->postJson('/api/v1/platform/integrations/sms/send-test', ['phone' => '0707070707'])->assertOk()->assertJsonPath('ok', false)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'HTTP 409') && str_contains($m, 'hors ligne'));
        Http::assertSent(fn ($q) => str_ends_with($q->url(), '/send-template') && $q['sender_name'] === 'DoniGo');
        $d = $this->as($o)->getJson('/api/v1/platform/integrations/sms/diagnostic')->assertOk()->json();
        $this->assertSame('fail', $d['verdict']['state']);
        $this->assertStringContainsString('SMS Gateway', implode(' ', $d['verdict']['actions']));
    }
}
