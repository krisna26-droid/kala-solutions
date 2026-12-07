<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class GuestsAndComplianceUiTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_staff_can_manage_guests_upload_encrypted_passport_and_anonymize(): void
    {
        Storage::fake('local');

        $tenant = Tenant::create(['name' => 'Kala Pilot', 'slug' => 'kala-pilot']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Puri Sanur Pilot Villa',
            'code' => 'PSV',
            'timezone' => 'Asia/Makassar',
            'currency' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);
        $user = $this->grantRole(User::factory()->create([
            'tenant_id' => $tenant->id,
        ]));

        $token = 'kala-test-csrf-token';

        // 1. View Guests page
        $this->actingAs($user)
            ->get('/guests')
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->component('Guests/Index'));

        // 2. Create Guest
        $this->actingAs($user)
            ->withSession(['_token' => $token])
            ->post('/guests', [
                '_token' => $token,
                'first_name' => 'Liam',
                'last_name' => 'Connor',
                'email' => 'liam@example.com',
                'doc_type' => 'PASSPORT',
                'issuing_country' => 'AU',
                'id_number' => 'PA998877',
            ], ['X-CSRF-TOKEN' => $token])
            ->assertRedirect();

        $guest = Guest::withoutGlobalScopes()->where('email', 'liam@example.com')->firstOrFail();

        // 3. Upload encrypted passport
        $file = UploadedFile::fake()->create('passport.pdf', 20, 'application/pdf');
        $this->actingAs($user)
            ->withSession(['_token' => $token])
            ->post("/guests/{$guest->id}/documents", [
                '_token' => $token,
                'document_type' => 'PASSPORT',
                'retention_days' => 30,
                'file' => $file,
            ], ['X-CSRF-TOKEN' => $token])
            ->assertRedirect();

        // 4. Generate APOA report
        $this->actingAs($user)
            ->withSession(['_token' => $token])
            ->post('/compliance/apoa/generate', [
                '_token' => $token,
                'report_date' => '2026-12-04',
                'report_type' => 'APOA',
            ], ['X-CSRF-TOKEN' => $token])
            ->assertRedirect();

        // 5. Right to Erasure (Anonymize)
        $this->actingAs($user)
            ->withSession(['_token' => $token])
            ->post("/guests/{$guest->id}/anonymize", [
                '_token' => $token,
            ], ['X-CSRF-TOKEN' => $token])
            ->assertRedirect();

        $guest->refresh();
        $this->assertSame('ANONYMIZED', $guest->first_name);
        $this->assertNull($guest->email);
    }
}