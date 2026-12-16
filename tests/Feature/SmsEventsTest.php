<?php

namespace Tests\Feature;

use App\Models\IntegrationConfig;
use App\Models\Shipment;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/** SMS automatiques au destinataire seulement : code + lien à l'acceptation puis chaque étape ; un seul envoi par événement ; rien à l'expéditeur. */
class SmsEventsTest extends TenantTestCase
{
    use MarketplaceSetup;

    private const T_CODE = '0199a1b2-aaaa-7c3d-9b20-000000000001';

    private const T_LINK = '0199a1b2-aaaa-7c3d-9b20-000000000002';

    private const T_COLL = '0199a1b2-aaaa-7c3d-9b20-000000000003';

    private const T_ARR = '0199a1b2-aaaa-7c3d-9b20-000000000004';

    private const T_DONE = '0199a1b2-aaaa-7c3d-9b20-000000000005';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        Http::fake(['api.chapchapsend.com/*' => Http::sequence()->whenEmpty(Http::response(['message_id' => 'msg-'.uniqid()], 201))]);
    }

    private function smsConfig(array $tpl): void
    {
        IntegrationConfig::updateOrCreate(['key' => 'sms'], ['label' => 'SMS', 'provider' => 'chapchapsend', 'status' => 'active',
            'public_config' => ['test_template' => '0199a1b2-aaaa-7c3d-9b20-00000000000t'] + $tpl, 'secret' => json_encode(['api_key' => 'ccs_live_not_real'])]);
    }

    private function act(string $ctok, Shipment $s, string $a, array $extra = [])
    {
        return $this->bt($ctok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => $a] + $extra, ['Accept' => 'application/json']);
    }

    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (HttpRequest $r) => str_ends_with($r->url(), '/send-template'))->map(fn (HttpRequest $r) => $r->data())->values()->all();
    }

    public function test_recipient_gets_code_and_every_step_once(): void
    {
        $this->smsConfig(['tpl_recipient_code' => self::T_CODE, 'tpl_recipient_link' => self::T_LINK, 'tpl_recipient_collected' => self::T_COLL, 'tpl_recipient_arrived' => self::T_ARR, 'tpl_recipient_delivered' => self::T_DONE]);
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Ibrahim', 5.3610, -3.9905);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['require_delivery_code' => true]))->assertCreated()->json('data.id');
        $this->assertSame([], $this->sent(), 'rien avant acceptation');

        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data');
        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame(self::T_CODE, $sent[0]['template_id']);
        $this->assertSame('+2250708090807', $sent[0]['to']);
        $this->assertEquals(['expediteur' => 'Aya', 'lien' => $d['track_url'], 'code' => $d['delivery_code']], $sent[0]['variables']);
        $this->assertMatchesRegularExpression('#/suivi/[A-Za-z0-9]{32}$#', $d['track_url']);
        $this->assertSame(1, DB::table('sms_messages')->where('purpose', 'recipient_code')->where('ref', $d['reference'])->where('status', 'sent')->count());

        $s = Shipment::where('public_id', $d['shipment']['id'])->firstOrFail();
        $this->act($ctok, $s, 'start_pickup')->assertOk();
        $this->act($ctok, $s, 'collect', ['code' => $d['shipment']['pickup_code'], 'photo' => UploadedFile::fake()->image('c.jpg')])->assertOk();
        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertSame(self::T_COLL, $sent[1]['template_id']);
        $this->assertSame(['expediteur' => 'Aya', 'lien' => $d['track_url']], $sent[1]['variables']);
        $this->act($ctok, $s, 'start_dropoff')->assertOk();
        $this->assertCount(2, $this->sent(), 'pas de SMS au départ vers la livraison');
        $this->act($ctok, $s, 'arrive_dropoff')->assertOk();
        $this->act($ctok, $s, 'deliver', ['photo' => UploadedFile::fake()->image('r.jpg'), 'otp' => $d['delivery_code']])->assertOk();
        $sent = $this->sent();
        $this->assertCount(4, $sent);
        $this->assertSame([self::T_ARR, ['expediteur' => 'Aya']], [$sent[2]['template_id'], $sent[2]['variables']]);
        $this->assertSame(self::T_DONE, $sent[3]['template_id']);
        $this->assertSame('livré', $sent[3]['variables']['statut']);
        $this->assertMatchesRegularExpression('/^\d{2}h\d{2}$/', $sent[3]['variables']['heure']);
        foreach ($sent as $m) {
            $this->assertSame('+2250708090807', $m['to'], 'jamais à l\'expéditeur');
        }

        // anti-doublon : nouvel appel sur le même événement ignoré
        \App\Support\SmsEvents::handle($s->id, 'DELIVERED');
        \App\Support\SmsEvents::handle($s->id, 'ASSIGNED');
        $this->assertCount(4, $this->sent());
    }

    public function test_link_only_without_code_and_nothing_when_template_missing(): void
    {
        $this->smsConfig(['tpl_recipient_link' => self::T_LINK]);
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Ibrahim', 5.3610, -3.9905);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data');
        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame(self::T_LINK, $sent[0]['template_id']);
        $this->assertSame(['expediteur' => 'Aya', 'lien' => $d['track_url']], $sent[0]['variables']);

        // template « livré » absent : pas d'envoi ; service désactivé : rien non plus
        $s = Shipment::where('public_id', $d['shipment']['id'])->firstOrFail();
        \App\Support\SmsEvents::handle($s->id, 'DELIVERED');
        IntegrationConfig::where('key', 'sms')->update(['status' => 'disabled']);
        DB::table('sms_messages')->delete();
        \App\Support\SmsEvents::handle($s->id, 'ASSIGNED');
        $this->assertCount(1, $this->sent());
    }
}
