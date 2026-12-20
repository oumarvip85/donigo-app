<?php

namespace Tests\Feature;

use App\Models\Shipment;
use Illuminate\Http\UploadedFile;

/** Article payé à la livraison : montant affiché partout, encaissé à la remise, remis au vendeur qui confirme ; blocage après délai. */
class ArticleCodTest extends TenantTestCase
{
    use MarketplaceSetup;

    private function act(string $ctok, Shipment $s, string $a, array $extra = [])
    {
        return $this->bt($ctok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => $a] + $extra, ['Accept' => 'application/json']);
    }

    private function deliverFlow(string $ctok, string $stok, string $id): Shipment
    {
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data');
        $s = Shipment::where('public_id', $d['shipment']['id'])->firstOrFail();
        $this->act($ctok, $s, 'start_pickup')->assertOk();
        $this->act($ctok, $s, 'collect', ['code' => $d['shipment']['pickup_code'], 'photo' => UploadedFile::fake()->image('c.jpg')])->assertOk();
        $this->act($ctok, $s, 'start_dropoff')->assertOk();
        $this->act($ctok, $s, 'arrive_dropoff')->assertOk();

        return $s;
    }

    public function test_article_amount_collected_and_remitted_to_seller(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Ibrahim', 5.3610, -3.9905);
        $this->bt($stok)->getJson('/api/v1/sender/config')->assertJsonPath('data.article_cod.available', true);
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['article_xof' => 0]))->assertStatus(422);
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['kind' => 'station', 'station_company' => 'UTB', 'station_city' => 'Bouaké', 'station_fare_xof' => 3000, 'article_xof' => 5000]))
            ->assertStatus(422)->assertJsonPath('error.code', 'article_station');
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['article_xof' => 15000]))->assertCreated()
            ->assertJsonPath('data.article.article_xof', 15000)->assertJsonPath('data.article.delivery_fee_xof', 2000)->assertJsonPath('data.article.total_xof', 17000)->json('data.id');

        // offre : le livreur voit l'article et le total à encaisser avant d'accepter
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.article_xof', 15000)->assertJsonPath('data.0.collect_at_dropoff_xof', 17000)->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $url = $this->bt($stok)->postJson("/api/v1/sender/requests/$id/share")->json('data.url');
        $this->flushHeaders();
        $this->getJson('/api/v1/suivi/'.basename($url))->assertJsonPath('data.to_pay.total_xof', 17000)->assertJsonPath('data.to_pay.article_xof', 15000)->assertJsonPath('data.to_pay.delivery_xof', 2000);

        $s = $this->deliverFlow($ctok, $stok, $id);
        $this->bt($ctok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertJsonPath('data.article.total_xof', 17000)->assertJsonPath('data.article.status', 'expected');
        $this->act($ctok, $s, 'deliver', ['photo' => UploadedFile::fake()->image('r.jpg')])->assertStatus(422)->assertJsonPath('error.code', 'cod_required');
        $this->act($ctok, $s, 'deliver', ['photo' => UploadedFile::fake()->image('r.jpg'), 'cod_collected_xof' => 15000, 'cod_method' => 'cash'])->assertOk()
            ->assertJsonPath('data.article.status', 'collected')->assertJsonPath('data.article.collected_xof', 15000);
        $this->assertSame('paid', $s->fresh()->payment_status);

        // à remettre au vendeur : liste du livreur, contact du vendeur
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertJsonPath('me.articles_pending.total_xof', 15000);
        $this->bt($ctok)->getJson('/api/v1/courier/articles')->assertJsonPath('data.total_xof', 15000)->assertJsonPath('data.items.0.seller.phone', '+2250102030405')->assertJsonPath('data.items.0.status', 'collected');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/article-received", ['received' => false])->assertStatus(422)->assertJsonPath('error.code', 'article_not_handed');
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/article-handed", ['method' => 'mobile_money'])->assertOk()->assertJsonPath('data.items.0.status', 'handed');

        // vendeur : non reçu → redevient à remettre ; puis reçu → clôturé
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/article-received", ['received' => false])->assertOk()->assertJsonPath('data.article.status', 'collected')->assertJsonPath('data.article.handed_at', null);
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/article-handed", ['method' => 'cash'])->assertOk();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/article-received", ['received' => true])->assertOk()->assertJsonPath('data.article.status', 'remitted')->assertJsonPath('data.article.handed_method', 'cash');
        $this->bt($ctok)->getJson('/api/v1/courier/articles')->assertJsonPath('data.total_xof', 0)->assertJsonCount(0, 'data.items');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/article-received", ['received' => true])->assertStatus(422);
        $this->as($this->owner)->getJson('/api/v1/platform/marketplace')->assertJsonPath('data.requests.0.article_status', 'remitted')->assertJsonCount(0, 'data.articles');
    }

    public function test_overdue_remittance_blocks_new_offers_and_cancel_clears(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings(['article_remit_hours' => 24]);
        [, $ctok] = $this->independent('Awa', 5.3610, -3.9905);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['article_xof' => 8000, 'payment_mode' => 'cash_pickup']))->assertCreated()
            ->assertJsonPath('data.article.total_xof', 8000)->json('data.id');
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.collect_at_dropoff_xof', 8000)->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $s = $this->deliverFlow($ctok, $stok, $id);
        $this->act($ctok, $s, 'deliver', ['photo' => UploadedFile::fake()->image('r.jpg'), 'cod_collected_xof' => 8000, 'cod_method' => 'cash'])->assertOk();
        $this->as($this->owner)->getJson('/api/v1/platform/marketplace')->assertJsonPath('data.articles.0.amount_xof', 8000)->assertJsonPath('data.articles.0.status', 'collected');

        // envoi annulé après attribution : plus rien à encaisser
        $id3 = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['article_xof' => 3000]))->assertCreated()->json('data.id');
        $o3 = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$o3, ['action' => 'accept'])->assertOk();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id3/cancel", ['reason' => 'Client absent'])->assertOk();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id3")->assertJsonPath('data.article.status', 'cancelled');

        // délai dépassé : nouvelles courses refusées tant que la somme n'est pas remise
        $this->travel(25)->hours();
        $this->bt($ctok)->postJson('/api/v1/courier/position', ['lat' => 5.3610, 'lng' => -3.9905])->assertOk();
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertJsonPath('me.articles_pending.blocked', true);
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        $o2 = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->assertNotNull($o2);
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$o2, ['action' => 'accept'])->assertStatus(422)->assertJsonPath('error.code', 'article_overdue');
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/article-handed", ['method' => 'cash'])->assertOk();
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertJsonPath('me.articles_pending.blocked', false);
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$o2, ['action' => 'accept'])->assertOk();
    }

    public function test_group_parcels_carry_article_amounts(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Koffi', 5.3610, -3.9905);
        $p = $this->payload();
        $parcel = fn ($over) => $over + ['dropoff_label' => 'Zone 4', 'dropoff_commune' => 'Marcory', 'dropoff_lat' => 5.30, 'dropoff_lng' => -3.98, 'recipient_phone' => '+2250708090807', 'parcel_description' => 'Robe', 'proposed_price_xof' => 1500, 'payment_mode' => 'cash_delivery'];
        $g = $this->bt($stok)->postJson('/api/v1/sender/groups', ['pickup_label' => $p['pickup_label'], 'pickup_commune' => 'Cocody', 'pickup_lat' => $p['pickup_lat'], 'pickup_lng' => $p['pickup_lng'], 'pickup_contact' => 'Aya', 'pickup_phone' => '+2250102030405',
            'parcels' => [$parcel(['article_xof' => 10000]), $parcel(['payment_mode' => 'cash_pickup'])]])->assertCreated()->assertJsonPath('data.article_xof', 10000)->json('data');
        $this->assertSame(11500, $g['parcels'][0]['article']['total_xof'] ?? $g['parcels'][1]['article']['total_xof']);
        $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.article_xof', 10000)->assertJsonPath('data.0.collect_at_dropoff_xof', 11500);
    }
}
