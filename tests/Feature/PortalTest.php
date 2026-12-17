<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_lists_three_distinct_portals(): void
    {
        $r = $this->get('/')->assertOk();
        foreach (['/pro/inscription', '/pro/connexion'] as $href) {
            $r->assertSee('href="'.$href.'"', false);
        }
        // pas d'accès web pour particuliers/commerçants et livreurs ; sans APK publié, aucun lien de téléchargement mort
        $r->assertDontSee('href="/expediteur', false)->assertDontSee('href="/livreur', false)->assertDontSee('.apk', false);
        $r->assertSee('Aucun document demandé')->assertSee('Application Android en cours de publication');
    }

    public function test_mobile_only_spaces_redirect_to_downloads(): void
    {
        foreach (['/expediteur/', '/expediteur/connexion', '/livreur/inscription', '/entreprise/demandes/abc'] as $u) {
            $this->get($u)->assertRedirect('/#applications');
        }
        // l'API des applications reste disponible
        $this->getJson('/api/v1/sender/config')->assertStatus(401);
    }

    public function test_download_buttons_appear_when_apk_published(): void
    {
        $dir = public_path('telechargement');
        @mkdir($dir, 0755, true);
        file_put_contents($dir.'/donigo-livreur.apk', str_repeat('x', 2048));
        file_put_contents($dir.'/donigo-livreur-32bits.apk', str_repeat('y', 1024));
        file_put_contents($dir.'/SHA256SUMS', hash('sha256', str_repeat('x', 2048)).'  donigo-livreur.apk'."\n".hash('sha256', str_repeat('y', 1024)).'  donigo-livreur-32bits.apk'."\n");
        try {
            $this->get('/')->assertOk()->assertSee('href="/telechargement/donigo-livreur.apk"', false)
                ->assertSee('href="/telechargement/donigo-livreur-32bits.apk"', false)->assertSee('Ancien téléphone (Android 32 bits)', false)
                ->assertSee(hash('sha256', str_repeat('x', 2048)))->assertSee(hash('sha256', str_repeat('y', 1024)))
                ->assertDontSee('href="/telechargement/donigo-expediteur.apk"', false)->assertDontSee('donigo-expediteur-32bits.apk', false);
        } finally {
            @unlink($dir.'/donigo-livreur.apk');
            @unlink($dir.'/donigo-livreur-32bits.apk');
            @unlink($dir.'/SHA256SUMS');
        }
    }
}
