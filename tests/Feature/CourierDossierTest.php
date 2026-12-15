<?php

namespace Tests\Feature;

use App\Domain\Couriers;
use App\Models\CourierProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/** Dossier livreur : pièces et champs selon le véhicule, plaque obligatoire si motorisé, photos prises à l'appareil. */
class CourierDossierTest extends TenantTestCase
{
    public function test_documents_depend_on_vehicle_and_plate_is_required_for_moto(): void
    {
        $this->assertSame(['identity', 'license', 'vehicle', 'insurance', 'vehicle_photo', 'selfie'], Couriers::requiredDocs('moto'));
        $this->assertSame(['identity', 'selfie'], Couriers::requiredDocs('bike'));
        $this->assertSame('Carte grise de la moto', Couriers::docLabel('vehicle', 'moto'));
        $this->assertSame('Photo de la moto', Couriers::docLabel('vehicle_photo', 'moto'));

        $net = $this->networkCompany();
        $u = User::create(['name' => 'Awa Livreuse', 'email' => 'awa'.uniqid().'@test.local', 'phone' => '+2250701020304', 'password' => 'Courier-Passw0rd!', 'status' => 'active', 'email_verified_at' => now()]);
        $cp = CourierProfile::create(['user_id' => $u->id, 'company_id' => $net->id, 'independent' => true, 'status' => 'pending', 'documents_status' => 'missing']);

        // moto sans plaque : refusé ; avec plaque : normalisée en majuscules
        $this->courierCall($cp, 'PUT', '/api/v1/courier/profile', ['vehicle' => 'moto', 'zone' => 'Abobo'])->assertStatus(422)->assertJsonPath('error.fields.plate_number.0', 'Numéro de plaque d\'immatriculation obligatoire pour ce véhicule.');
        $me = $this->courierCall($cp, 'PUT', '/api/v1/courier/profile', ['vehicle' => 'moto', 'zone' => 'Abobo', 'plate_number' => '1234 ab 01'])->assertOk()->json('me');
        $this->assertSame('1234 AB 01', $me['plate_number']);
        $this->assertSame(['identity', 'license', 'vehicle', 'insurance', 'vehicle_photo', 'selfie'], $me['required_documents']);
        $this->assertSame(['identity', 'selfie'], $me['requirements']['bike']['documents']);
        $this->assertFalse($me['requirements']['bike']['plate']);
        $this->assertSame('Photo de la moto', $me['doc_types']['vehicle_photo']);

        // vélo : pas de plaque
        $me = $this->courierCall($cp, 'PUT', '/api/v1/courier/profile', ['vehicle' => 'bike', 'zone' => 'Abobo', 'plate_number' => '1234 AB 01'])->assertOk()->json('me');
        $this->assertNull($me['plate_number']);

        // selfie et photo du véhicule : image seulement (prise à l'appareil photo dans l'application)
        $this->courierCall($cp, 'POST', '/api/v1/courier/documents', ['type' => 'selfie', 'file' => UploadedFile::fake()->create('selfie.pdf', 10, 'application/pdf')])
            ->assertStatus(422)->assertJsonPath('error.code', 'photo_required');
        $this->courierCall($cp, 'POST', '/api/v1/courier/documents', ['type' => 'selfie', 'file' => UploadedFile::fake()->image('selfie.jpg')])->assertCreated();
    }
}
