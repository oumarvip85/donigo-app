<?php

namespace Tests\Feature;

use App\Models\IntegrationConfig;
use App\Support\Sms;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class SmsOrangeTest extends PlatformTestCase
{
    private const ID = 'orange-client-id-test';

    private const SECRET = 'orange-secret-not-real-9876';

    private function configure($o, string $sender = ''): void
    {
        $this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'save', 'provider' => 'orange', 'public' => ['sender' => $sender, 'account' => self::ID], 'secret' => ['api_key' => self::SECRET], 'password' => 'Secret-Passw0rd!'])->assertOk();
    }

    private function fakeOrange(array $contracts, int $sendStatus = 201): void
    {
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['token_type' => 'Bearer', 'access_token' => 'tok-1', 'expires_in' => 3600]),
            'api.orange.com/sms/admin/v1/contracts*' => Http::response($contracts),
            'api.orange.com/smsmessaging/*' => Http::response($sendStatus === 201 ? ['outboundSMSMessageRequest' => ['resourceURL' => 'https://api.orange.com/smsmessaging/v1/outbound/tel%3A%2B2250000/requests/abc-123']]
                : ['requestError' => ['serviceException' => ['messageId' => 'SVC0002', 'text' => 'Invalid input value for message part %1', 'variables' => 'senderName']]], $sendStatus),
        ]);
    }

    public function test_orange_test_checks_balance_and_activates_without_sending(): void
    {
        Cache::flush();
        $o = $this->platformUser();
        // sender facultatif, client ID obligatoire
        $this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'save', 'provider' => 'orange', 'secret' => ['api_key' => self::SECRET], 'password' => 'Secret-Passw0rd!'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['public.account']]]);
        $this->configure($o);

        $this->fakeOrange([['availableUnits' => 0, 'status' => 'EXPIRED', 'country' => 'CIV', 'offerName' => 'SMS_OCB']]);
        $row = collect($this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'test'])->assertOk()->json('integrations'))->firstWhere('key', 'sms');
        $this->assertSame('configured', $row['status']);
        $this->assertStringContainsString('0 SMS', $row['last_test_result']);

        Cache::flush();
        Http::swap(new Factory);
        $this->fakeOrange([['availableUnits' => 1200, 'status' => 'ACTIVE', 'expirationDate' => '2027-03-12T00:00:00.000Z', 'country' => 'CIV', 'offerName' => 'SMS_OCB']]);
        $r = $this->as($o)->postJson('/api/v1/platform/integrations/sms', ['action' => 'test'])->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $r->getContent());
        $row = collect($r->json('integrations'))->firstWhere('key', 'sms');
        $this->assertSame('active', $row['status']);
        $this->assertTrue($row['testable']);
        $this->assertTrue($row['send_test']);
        $this->assertStringContainsString('1 200 SMS disponibles, expiration 12/03/2027', $row['last_test_result']);
        Http::assertSent(fn ($q) => str_contains($q->url(), 'oauth/v3/token') && $q->hasHeader('Authorization', 'Basic '.base64_encode(self::ID.':'.self::SECRET)) && $q['grant_type'] === 'client_credentials');
        Http::assertSent(fn ($q) => str_contains($q->url(), 'contracts?country=CIV') && $q->hasHeader('Authorization', 'Bearer tok-1'));
        Http::assertNotSent(fn ($q) => str_contains($q->url(), 'smsmessaging'));
    }

    public function test_send_test_without_and_with_sender_name_and_masked_log(): void
    {
        Cache::flush();
        $o = $this->platformUser();
        $this->configure($o);
        // inactif : refus
        $this->as($o)->postJson('/api/v1/platform/integrations/sms/send-test', ['phone' => '0707070707'])->assertStatus(422)->assertJsonPath('error.code', 'sms_inactive');
        IntegrationConfig::where('key', 'sms')->update(['status' => 'active']);
        $this->as($o)->postJson('/api/v1/platform/integrations/sms/send-test', ['phone' => '12345'])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['phone']]]);

        $this->fakeOrange([]);
        $this->as($o)->postJson('/api/v1/platform/integrations/sms/send-test', ['phone' => '07 07 07 07 07'])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('message', fn ($m) => str_contains($m, 'abc-123'));
        Http::assertSent(fn ($q) => str_ends_with($q->url(), '/smsmessaging/v1/outbound/tel%3A%2B2250000/requests')
            && $q['outboundSMSMessageRequest']['address'] === 'tel:+2250707070707' && $q['outboundSMSMessageRequest']['senderAddress'] === 'tel:+2250000'
            && ! isset($q['outboundSMSMessageRequest']['senderName']) && str_contains($q['outboundSMSMessageRequest']['outboundSMSTextMessage']['message'], 'SMS de test'));
        $log = DB::table('sms_messages')->latest('id')->first();
        $this->assertSame(['console_test', 'sent', 'abc-123'], [$log->purpose, $log->status, $log->provider_id]);
        $this->assertSame('+22507••••••07', $log->to_masked);

        // nom d'expéditeur non validé par Orange : 400 remonté tel quel
        $this->configure($o, 'DoniGo');
        IntegrationConfig::where('key', 'sms')->update(['status' => 'active']);
        Http::swap(new Factory);
        $this->fakeOrange([], 400);
        $this->as($o)->postJson('/api/v1/platform/integrations/sms/send-test', ['phone' => '+225 05 05 05 05 05'])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('message', fn ($m) => str_contains($m, 'HTTP 400') && str_contains($m, 'SVC0002'));
        Http::assertSent(fn ($q) => str_contains($q->url(), 'smsmessaging') && ($q['outboundSMSMessageRequest']['senderName'] ?? null) === 'DoniGo');
        $this->assertSame('failed', DB::table('sms_messages')->latest('id')->value('status'));

        // champ vidé dans la console : le nom est bien effacé, l'envoi repart sans senderName
        $this->configure($o, '');
        $this->assertNull(IntegrationConfig::where('key', 'sms')->first()->public_config['sender'] ?? null);
        IntegrationConfig::where('key', 'sms')->update(['status' => 'active']);
        Http::swap(new Factory);
        $this->fakeOrange([]);
        $this->as($o)->postJson('/api/v1/platform/integrations/sms/send-test', ['phone' => '0505050505'])->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn ($q) => str_contains($q->url(), 'smsmessaging') && ! isset($q['outboundSMSMessageRequest']['senderName']));
    }

    public function test_expired_token_is_renewed_once(): void
    {
        Cache::flush();
        $o = $this->platformUser();
        $this->configure($o);
        IntegrationConfig::where('key', 'sms')->update(['status' => 'active']);
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::sequence()->push(['access_token' => 'old', 'expires_in' => 3600])->push(['access_token' => 'new', 'expires_in' => 3600]),
            'api.orange.com/smsmessaging/*' => Http::sequence()->push(['code' => 42, 'message' => 'Expired credentials'], 401)->push(['outboundSMSMessageRequest' => ['resourceURL' => 'x/requests/r-2']], 201),
        ]);
        $this->assertSame([true, 'r-2'], Sms::send('0101010101', 'Bonjour', 'unit'));
        Http::assertSentCount(4);
        $this->assertSame([false, 'Service SMS inactif'], (function () {
            IntegrationConfig::where('key', 'sms')->update(['status' => 'configured']);

            return Sms::send('0101010101', 'Bonjour', 'unit');
        })());
    }

    public function test_delivery_receipt_updates_log_and_console_shows_it(): void
    {
        Cache::flush();
        $o = $this->platformUser();
        $this->configure($o);
        IntegrationConfig::where('key', 'sms')->update(['status' => 'active']);
        $this->fakeOrange([]);
        $this->assertTrue(Sms::send('0707070707', 'Bonjour', 'unit')[0]);

        $body = ['deliveryInfoNotification' => ['callbackData' => 'abc-123', 'deliveryInfo' => ['address' => 'tel:+2250707070707', 'deliveryStatus' => 'DeliveryImpossible']]];
        $this->postJson('/api/v1/webhooks/orange/sms-dr/mauvais-jeton', $body)->assertNotFound();
        $this->postJson('/api/v1/webhooks/orange/sms-dr/'.Sms::drToken(), $body)->assertOk();
        $this->assertSame('DeliveryImpossible', DB::table('sms_messages')->where('provider_id', 'abc-123')->value('delivery_status'));
        $body['deliveryInfoNotification']['deliveryInfo']['deliveryStatus'] = 'Inconnu';
        $this->postJson('/api/v1/webhooks/orange/sms-dr/'.Sms::drToken(), $body)->assertOk();
        $this->assertSame('DeliveryImpossible', DB::table('sms_messages')->where('provider_id', 'abc-123')->value('delivery_status'));

        $r = $this->as($o)->getJson('/api/v1/platform/integrations/sms/log')->assertOk();
        $this->assertSame(Sms::drUrl(), $r->json('dr_url'));
        $this->assertSame('+22507••••••07', $r->json('data.0.to_masked'));
        $this->assertStringNotContainsString('Bonjour', $r->getContent());
        $this->as($this->platformUser('auditor'))->getJson('/api/v1/platform/integrations/sms/log')->assertForbidden();
    }

    public function test_diagnostic_explains_accepted_but_not_delivered(): void
    {
        Cache::flush();
        $o = $this->platformUser();
        $this->configure($o);
        IntegrationConfig::where('key', 'sms')->update(['status' => 'active']);
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            'api.orange.com/sms/admin/v1/contracts*' => Http::response([['availableUnits' => 18, 'status' => 'ACTIVE', 'expirationDate' => '2027-01-10T00:00:00Z']]),
            'api.orange.com/sms/admin/v1/statistics*' => Http::response(['partnerStatistics' => ['statistics' => [['service' => 'SMS_OCB', 'serviceStatistics' => [['country' => 'CIV', 'countryStatistics' => [['appid' => 'a', 'usage' => 2]]]]]]]]),
            'api.orange.com/smsmessaging/*' => Http::response(['outboundSMSMessageRequest' => ['resourceURL' => 'x/requests/r-9']], 201),
        ]);
        $d = $this->as($o)->getJson('/api/v1/platform/integrations/sms/diagnostic')->assertOk()->json();
        $this->assertSame('Prêt : aucun envoi encore', $d['verdict']['title']);
        $this->assertSame('18 SMS disponibles, expiration 10/01/2027.', collect($d['checks'])->firstWhere('label', 'Forfait SMS')['detail']);
        $this->assertStringContainsString('2 SMS décomptés', collect($d['checks'])->firstWhere('label', 'Consommation chez Orange')['detail']);
        $this->assertSame('warn', collect($d['checks'])->firstWhere('label', 'Nom d\'expéditeur')['state']);

        Sms::send('0707070707', 'x', 'unit');
        $d = $this->as($o)->getJson('/api/v1/platform/integrations/sms/diagnostic')->json();
        $this->assertSame(['warn', 'SMS acceptés par Orange, livraison non confirmée'], [$d['verdict']['state'], $d['verdict']['title']]);
        $id = DB::table('sms_messages')->value('id');
        $this->as($o)->postJson("/api/v1/platform/integrations/sms/log/$id/not-received")->assertOk()->assertJsonPath('data.0.delivery_status', 'ReportedNotReceived');
        $this->as($o)->postJson("/api/v1/platform/integrations/sms/log/$id/not-received")->assertNotFound();
        $this->assertSame('fail', $this->as($o)->getJson('/api/v1/platform/integrations/sms/diagnostic')->json('verdict.state'));
        DB::table('sms_messages')->update(['delivery_status' => null]);
        DB::table('sms_messages')->update(['created_at' => now()->subDays(2)]);
        $d = $this->as($o)->getJson('/api/v1/platform/integrations/sms/diagnostic')->json();
        $this->assertSame(['fail', 'Orange accepte et décompte les SMS, mais ne les livre pas'], [$d['verdict']['state'], $d['verdict']['title']]);
        $this->assertStringContainsString('« DoniGo »', implode(' ', $d['verdict']['actions']));
        DB::table('sms_messages')->update(['delivery_status' => 'DeliveredToTerminal']);
        $this->assertSame('ok', $this->as($o)->getJson('/api/v1/platform/integrations/sms/diagnostic')->json('verdict.state'));
        $this->as($this->platformUser('auditor'))->getJson('/api/v1/platform/integrations/sms/diagnostic')->assertForbidden();
    }
}
