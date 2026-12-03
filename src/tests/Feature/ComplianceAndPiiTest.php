<?php

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\GuestDocument;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\Compliance\GuestComplianceService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ComplianceAndPiiTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantAndProperty(): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Compliance Group',
            'slug' => 'kala-comp-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Canggu',
            'code' => 'KCG-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);

        return [$tenant, $property];
    }

    private function createTestGuest(Tenant $tenant, Property $property, array $overrides = []): Guest
    {
        $cols = Schema::getColumnListing('guests');
        $data = [
            'tenant_id' => $tenant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $defaults = [
            'uuid' => (string) Str::uuid(),
            'property_id' => $property->id,
            'full_name' => 'John Doe',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.' . Str::random(4) . '@example.com',
            'phone' => '+61400111222',
            'nationality_code' => 'AU',
            'passport_number_encrypted' => Crypt::encryptString('PA1234567'),
            'passport_blind_index' => hash('sha256', 'AU:PA1234567'),
            'visa_type' => 'VOA',
            'arrival_port' => 'DPS - Ngurah Rai',
            'arrival_date_indonesia' => '2026-12-09',
        ];

        $merged = array_merge($defaults, $overrides);

        foreach ($merged as $k => $v) {
            if (in_array($k, $cols, true)) {
                $data[$k] = $v;
            }
        }

        $id = DB::table('guests')->insertGetId($data);

        return Guest::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_encrypted_passport_upload_decrypt_and_scheduled_auto_purge(): void
    {
        Storage::fake('local');
        [$tenant, $property] = $this->createTenantAndProperty();
        $guest = $this->createTestGuest($tenant, $property);

        $service = app(GuestComplianceService::class);
        $rawPassportBytes = 'FAKE-PASSPORT-JPEG-BINARY-CONTENT-12345';

        $doc = $service->storeEncryptedDocument(
            $tenant,
            $property,
            $guest,
            'passport',
            $rawPassportBytes,
            'image/jpeg',
            30,
            'local'
        );

        // File must be stored encrypted (raw plaintext must not appear in stored file)
        Storage::disk('local')->assertExists($doc->storage_path);
        $storedCiphertext = Storage::disk('local')->get($doc->storage_path);
        $this->assertStringNotContainsString($rawPassportBytes, $storedCiphertext);

        // Decryption returns exact original bytes
        $this->assertSame($rawPassportBytes, $service->readDecryptedDocument($doc));

        // Simulate expiration & run scheduled auto-purge command
        $doc->update(['expires_at' => now()->subMinute()]);
        $this->artisan('kala:purge-expired-documents')->assertExitCode(0);

        $doc->refresh();
        $this->assertTrue($doc->isPurged());
        $this->assertNull($doc->storage_path);

        // Reading a purged document must fail closed
        $this->expectException(DomainException::class);
        $service->readDecryptedDocument($doc);
    }

    public function test_apoa_cakrawasi_report_includes_multi_foreign_guests_and_excludes_wni(): void
    {
        [$tenant, $property] = $this->createTenantAndProperty();

        $guestAu = $this->createTestGuest($tenant, $property, [
            'full_name' => 'Sarah Connor',
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'nationality_code' => 'AU',
            'passport_number_encrypted' => Crypt::encryptString('AU998877'),
        ]);

        $guestDe = $this->createTestGuest($tenant, $property, [
            'full_name' => 'Lukas Weber',
            'first_name' => 'Lukas',
            'last_name' => 'Weber',
            'nationality_code' => 'DE',
            'passport_number_encrypted' => Crypt::encryptString('DE554433'),
        ]);

        $guestId = $this->createTestGuest($tenant, $property, [
            'full_name' => 'Made Wijaya',
            'first_name' => 'Made',
            'last_name' => 'Wijaya',
            'nationality_code' => 'ID',
        ]);

        $service = app(GuestComplianceService::class);

        // Two foreign guests in Room 101 + one WNI guest in Room 102
        $report = $service->generateForeignGuestReport($property, '2026-12-10', 'APOA', [
            ['room_number' => '101', 'check_in' => '2026-12-10', 'check_out' => '2026-12-14', 'guest' => $guestAu],
            ['room_number' => '101', 'check_in' => '2026-12-10', 'check_out' => '2026-12-14', 'guest' => $guestDe],
            ['room_number' => '102', 'check_in' => '2026-12-10', 'check_out' => '2026-12-12', 'guest' => $guestId],
        ]);

        $this->assertSame('APOA', $report->report_type);
        $this->assertSame(2, $report->foreign_guest_count);
        $this->assertCount(2, $report->payload_snapshot);
        $this->assertSame('AU998877', $report->payload_snapshot[0]['passport_number']);
        $this->assertSame('DE554433', $report->payload_snapshot[1]['passport_number']);
    }

    public function test_right_to_erasure_anonymizes_guest_pii_and_purges_documents(): void
    {
        Storage::fake('local');
        [$tenant, $property] = $this->createTenantAndProperty();
        $guest = $this->createTestGuest($tenant, $property);

        $service = app(GuestComplianceService::class);
        $doc = $service->storeEncryptedDocument($tenant, $property, $guest, 'passport', 'SECRET-ID', 'image/png', 30, 'local');
        $storedPath = $doc->storage_path;

        $anonymized = $service->anonymizeGuestPii($guest);

        $this->assertNotNull($anonymized->anonymized_at);
        $this->assertNull($anonymized->passport_number_encrypted);
        $this->assertNull($anonymized->passport_blind_index);

        $doc->refresh();
        $this->assertTrue($doc->isPurged());
        Storage::disk('local')->assertMissing($storedPath);
    }
}
