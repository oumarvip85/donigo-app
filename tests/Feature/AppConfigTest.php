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

    private function putApps(array $body, int $status = 200)
    {
        $v = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data.version');

        return $this->as($this->owner)->putJson('/api/v1/platform/settings/apps', $body + ['version' => $v, 'confirm_sensitive' => true])->assertStatus($status);
    }

    public function test_buttons_texts_banner_and_contacts(): void
    {
        $this->settings();
        $d = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->assertOk()->json('data');
        $this->assertSame('Envoyer un colis', collect($d['buttons'])->firstWhere('key', 'home_send')['default_label']);
        $this->assertCount(8, $d['palette']);
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.buttons.home_send.visible', true)->assertJsonPath('data.buttons.home_send.label', null)
            ->assertJsonPath('data.banner', null)->assertJsonPath('data.texts.home_title', null)->assertJsonMissingPath('data.buttons.offer_accept');

        // garde-fous : bouton indispensable non masquable, couleur illisible refusée, texte trop long, bandeau sans texte
        $e = $this->putApps(['buttons' => ['offer_accept' => ['visible' => false], 'home_group' => ['color' => '#FFD600'], 'home_send' => ['color' => '#888888']], 'texts' => ['home_title' => str_repeat('a', 61)],
            'banner' => ['enabled' => true, 'text' => '', 'tone' => 'info', 'apps' => ['expediteur']]], 422)->json('error.fields');
        $this->assertSame('Ce bouton est indispensable au parcours : il ne peut pas être masqué.', $e['buttons.offer_accept.visible'][0]);
        $this->assertSame('Maximum 60 caractères.', $e['texts.home_title'][0]);
        $this->assertSame('Texte du bandeau obligatoire pour l’afficher.', $e['banner.text'][0]);
        $this->assertArrayHasKey('buttons.home_send.color', $e); // bouton à fond blanc : gris moyen trop pâle sur blanc
        $e = $this->putApps(['buttons' => ['home_group' => ['color' => '#FFD600']]], 422)->json('error.fields');
        $this->assertStringContainsString('Couleur trop peu contrastée (1,4:1', $e['buttons.home_group.color'][0]);
        $this->putApps(['buttons' => ['xx' => ['visible' => true]]], 422)->assertJsonPath('error.code', 'unknown_button');

        // réglage valide : couleur claire avec texte foncé choisi automatiquement
        $this->putApps(['features' => ['station' => false]]);
        $this->putApps([
            'buttons' => ['home_send' => ['label' => 'Expédier maintenant', 'color' => '#B42336'], 'home_group' => ['visible' => false], 'offer_accept' => ['label' => 'Je prends', 'color' => '#00695C'], 'resend' => ['label' => 'Réexpédier', 'color' => '#4A1640']],
            'texts' => ['home_title' => 'Livraison rapide à Abidjan', 'courier_home_title' => 'Courses autour de vous'],
            'banner' => ['enabled' => true, 'text' => 'Service réduit ce dimanche.', 'tone' => 'warning', 'apps' => ['expediteur', 'livreur'], 'until' => now()->addDays(2)->toIso8601String()],
            'contacts' => ['phone' => '+2250700000001', 'whatsapp' => '+2250700000002', 'email' => 'aide@donigo.ci'],
        ]);
        $this->getJson('/api/v1/app-config/expediteur')
            ->assertJsonPath('data.features.station', false) // parties non envoyées conservées
            ->assertJsonPath('data.buttons.home_send.label', 'Expédier maintenant')->assertJsonPath('data.buttons.home_send.color', '#B42336')->assertJsonPath('data.buttons.home_send.on_color', '#FFFFFF')
            ->assertJsonPath('data.buttons.home_group.visible', false)
            ->assertJsonPath('data.buttons.resend.label', null)->assertJsonPath('data.buttons.resend.color', null) // valeurs d'origine non stockées
            ->assertJsonPath('data.texts.home_title', 'Livraison rapide à Abidjan')->assertJsonPath('data.texts.home_subtitle', null)
            ->assertJsonPath('data.banner.text', 'Service réduit ce dimanche.')->assertJsonPath('data.banner.tone', 'warning')
            ->assertJsonPath('data.contacts.whatsapp', '+2250700000002');
        $this->getJson('/api/v1/app-config/livreur')->assertJsonPath('data.buttons.offer_accept.label', 'Je prends')->assertJsonPath('data.buttons.offer_accept.on_color', '#FFFFFF')
            ->assertJsonPath('data.texts.courier_home_title', 'Courses autour de vous')->assertJsonPath('data.banner.tone', 'warning');
        $this->getJson('/api/v1/app-config/entreprise')->assertJsonPath('data.banner', null); // bandeau non destiné à l'entreprise

        // bandeau échu : plus affiché
        $this->travel(3)->days();
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.banner', null);
    }

    /** Corps complet envoyé par la console (tous les boutons, textes vides, bandeau masqué) : accepté tel quel. */
    public function test_console_full_payload_accepted(): void
    {
        $this->settings();
        $d = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data');
        $body = [
            'features' => collect($d['features'])->mapWithKeys(fn ($f) => [$f['key'] => $f['enabled']])->all(),
            'buttons' => collect($d['buttons'])->mapWithKeys(fn ($b) => [$b['key'] => ['visible' => $b['visible'], 'label' => null, 'color' => $b['default_color']]])->all(),
            'texts' => collect($d['texts'])->mapWithKeys(fn ($t) => [$t['key'] => null])->all(),
            'banner' => ['enabled' => false, 'text' => null, 'tone' => 'info', 'apps' => ['expediteur', 'livreur', 'entreprise'], 'until' => null],
            'contacts' => ['phone' => '+2250700000000', 'whatsapp' => null, 'email' => null],
        ];
        $body['buttons']['home_send'] = ['visible' => true, 'label' => 'Expédier', 'color' => '#087D5D'];
        $this->putApps($body);
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.buttons.home_send.label', 'Expédier')->assertJsonPath('data.buttons.home_group.color', null)
            ->assertJsonPath('data.banner', null)->assertJsonPath('data.contacts.phone', '+2250700000000');
    }

    /** Phase 3 : thème par application, contraste vérifié, retour aux couleurs d'origine. */
    public function test_theme_per_app_with_contrast_and_reset(): void
    {
        $this->settings();
        $d = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data');
        $this->assertSame('#4A1640', $d['theme_defaults']['primary']);
        $this->assertCount(5, $d['bg_palette']);
        $this->getJson('/api/v1/app-config/livreur')->assertJsonPath('data.theme', ['primary' => null, 'bg' => null]);

        // illisible : couleur trop claire, fond trop foncé, application inconnue
        $e = $this->putApps(['theme' => ['expediteur' => ['primary' => '#FFD600', 'bg' => '#FFFFFF'], 'livreur' => ['primary' => '#4A1640', 'bg' => '#9AA0AE']]], 422)->json('error.fields');
        $this->assertStringContainsString('Couleur principale trop claire', $e['theme.expediteur.primary'][0]);
        $this->assertStringContainsString('Fond trop foncé', $e['theme.livreur.bg'][0]);
        $this->assertArrayNotHasKey('theme.livreur.primary', $e);
        $this->putApps(['theme' => ['xx' => ['primary' => '#2458A6']]], 422)->assertJsonPath('error.code', 'unknown_app');

        // thème valide : chaque application garde le sien, les autres parties sont conservées
        $this->putApps(['contacts' => ['phone' => '+2250700000009']]);
        $this->putApps(['theme' => ['livreur' => ['primary' => '#00695c', 'bg' => '#FFFFFF'], 'expediteur' => ['primary' => '#4A1640', 'bg' => '#F5F6FA']]]);
        $this->getJson('/api/v1/app-config/livreur')->assertJsonPath('data.theme', ['primary' => '#00695C', 'bg' => '#FFFFFF'])->assertJsonPath('data.contacts.phone', '+2250700000009');
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.theme', ['primary' => null, 'bg' => null]); // valeurs d'origine non stockées
        $this->getJson('/api/v1/app-config/entreprise')->assertJsonPath('data.theme.primary', null);
        $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->assertJsonPath('data.theme.livreur.primary', '#00695C');

        // « Couleurs d'origine »
        $this->putApps(['theme' => ['livreur' => ['primary' => null, 'bg' => null]]]);
        $this->getJson('/api/v1/app-config/livreur')->assertJsonPath('data.theme', ['primary' => null, 'bg' => null]);
    }

    /** Phase 4 : fonction en essai (comptes de test), maintenance, version minimale et conseillée. */
    public function test_rollout_maintenance_and_minimum_version(): void
    {
        [$stok, $user] = $this->sender();
        [$otok] = $this->sender();
        $this->network();
        $this->settings();
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.maintenance', null)->assertJsonPath('data.update.min_build', 0)
            ->assertJsonPath('data.update.url', rtrim(config('app.url'), '/').'/telechargement/donigo-expediteur.apk');

        // garde-fous
        $e = $this->putApps(['testers' => ['pas-un-contact'], 'update' => ['expediteur' => ['min_build' => 160, 'recommended_build' => 150]]], 422)->json('error.fields');
        $this->assertArrayHasKey('testers.0', $e);
        $this->putApps(['update' => ['expediteur' => ['min_build' => 160, 'recommended_build' => 150]]], 422)->assertJsonPath('error.fields', fn ($f) => isset($f['update.expediteur.recommended_build']));
        $this->putApps(['audience' => ['inconnue' => 'testers']], 422)->assertJsonPath('error.code', 'unknown_feature');

        // déploiement progressif : messagerie réservée aux comptes de test
        $this->putApps(['testers' => [strtoupper($user->email), '+2250700000000'], 'audience' => ['chat' => 'testers', 'reviews' => 'all']]);
        $cfg = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data');
        $this->assertSame('testers', collect($cfg['features'])->firstWhere('key', 'chat')['audience']);
        $this->assertSame([mb_strtolower($user->email), '+2250700000000'], $cfg['testers']);
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.chat', false); // sans compte
        $this->bt($otok)->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.chat', false);
        $this->bt($stok)->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.chat', true)->assertJsonPath('data.features.reviews', true);
        $this->bt($otok)->getJson('/api/v1/sender/config')->assertJsonPath('data.features.chat', false);
        $this->bt($stok)->getJson('/api/v1/sender/config')->assertJsonPath('data.features.chat', true);

        // maintenance de l'application expéditeur : refus 503, comptes de test exemptés, autres applications ouvertes
        $this->putApps(['maintenance' => ['expediteur' => ['enabled' => true, 'message' => 'Mise à jour du service jusqu’à 14 h.', 'until' => null]]]);
        $this->bt($otok)->getJson('/api/v1/sender/config')->assertStatus(503)->assertJsonPath('error.code', 'maintenance')->assertJsonPath('error.message', 'Mise à jour du service jusqu’à 14 h.');
        $this->bt($otok)->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.maintenance.message', 'Mise à jour du service jusqu’à 14 h.');
        $this->bt($stok)->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.maintenance', null);
        $this->bt($stok)->getJson('/api/v1/sender/config')->assertOk();
        $this->getJson('/api/v1/app-config/livreur')->assertJsonPath('data.maintenance', null);
        $this->putApps(['maintenance' => ['expediteur' => ['enabled' => true, 'message' => null, 'until' => now()->addHour()->toIso8601String()]]]);
        $until = $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data.maintenance.expediteur.until');
        $this->travel(2)->hours();
        $this->bt($otok)->getJson('/api/v1/sender/config')->assertOk(); // fin passée : application rouverte
        // la console renvoie la date passée inchangée : accepté, maintenance éteinte ; une nouvelle date passée est refusée
        $this->putApps(['maintenance' => ['expediteur' => ['enabled' => true, 'message' => null, 'until' => $until]]]);
        $this->assertFalse($this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data.maintenance.expediteur.enabled'));
        $this->putApps(['maintenance' => ['expediteur' => ['enabled' => true, 'until' => now()->subMinute()->toIso8601String()]]], 422)->assertJsonPath('error.fields', fn ($f) => isset($f['maintenance.expediteur.until']));
        $this->travelBack();
        $this->putApps(['maintenance' => ['expediteur' => ['enabled' => false]]]);

        // version minimale : sans numéro (ancienne version) ou trop ancienne, refus 426 ; version récente acceptée
        $this->putApps(['update' => ['expediteur' => ['min_build' => 160, 'recommended_build' => 162, 'message' => null]]]);
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.update.min_build', 160)->assertJsonPath('data.update.recommended_build', 162);
        $this->bt($otok)->getJson('/api/v1/sender/config')->assertStatus(426)->assertJsonPath('error.code', 'update_required');
        $this->bt($otok)->withHeaders(['X-App-Build' => '159'])->getJson('/api/v1/sender/config')->assertStatus(426);
        $this->bt($otok)->withHeaders(['X-App-Build' => '160'])->getJson('/api/v1/sender/config')->assertOk();
        $this->flushHeaders();
        $this->bt($otok)->getJson('/api/v1/sender/config')->assertStatus(426);
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertOk(); // livreur non concerné
        $this->putApps(['update' => ['expediteur' => ['min_build' => 0, 'recommended_build' => 0]]]);
        $this->bt($otok)->getJson('/api/v1/sender/config')->assertOk();
    }
}
