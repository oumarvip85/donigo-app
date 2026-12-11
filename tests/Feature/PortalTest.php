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
        foreach (['/expediteur/inscription', '/expediteur/connexion', '/livreur/inscription', '/livreur/connexion', '/pro/inscription', '/pro/connexion'] as $href) {
            $r->assertSee('href="'.$href.'"', false);
        }
        $r->assertSee('Aucun document demandé');
    }

    public function test_old_sender_path_redirects(): void
    {
        $this->get('/entreprise/demandes/abc')->assertStatus(301)->assertRedirect('/expediteur/demandes/abc');
        $this->get('/entreprise')->assertStatus(301)->assertRedirect('/expediteur/');
    }
}
