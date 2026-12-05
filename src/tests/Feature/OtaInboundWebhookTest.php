<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\ChannelConnection;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Security\RbacSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OtaInboundWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_ota_inbound_webhook_verifies_hmac_ingests_idempotently_blocks_overbooking_and_isolates_properties(): void
    {
        Event::fake([TapeChartUpdated::class]);
        RbacSetupService::sync();

        $tenant = Tenant::create(['name' => 'Kala OTA Group', 'slug' => 'kala-ota-group']);
        $propSanur = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Sanur',
            'code' => 'KSN',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $propUbud = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'KUB',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $propSanur->id,
            'code' => 'DLX',
            'name' => 'Deluxe Pool',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_800_000,
        ]);
        // Only 1 physical room so second overlapping booking must trigger 409 overbooking
        Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $propSanur->id,
            'room_type_id' => $roomType->id,
            'room_number' => '101',
        ]);
        $ratePlan = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $propSanur->id,
            'room_type_id' => $roomType->id,
            'code' => 'BAR',
            'name' => 'Best Available Rate',
            'meal_plan' => 'BB',
            'base_rate_minor' => 1_800_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 300_000,
            'is_active' => true,
        ]);

        $owner = User::factory()->create(['tenant_id' => $tenant->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $owner->assignRole('owner');

        $csrf = 'ota-csrf-token';
        $headers = ['X-CSRF-TOKEN' => $csrf];
        $secret = 'super-secret-booking-com-key-2026';

        // 1. Owner connects Booking.com with custom encrypted secret & creates mapping via UI endpoints
        $this->actingAs($owner)
            ->withSession(['_token' => $csrf, 'active_property_id' => $propSanur->id])
            ->post('/channels', [
                '_token' => $csrf,
                'channel_code' => 'booking_com',
                'name' => 'Booking.com Sanur',
                'webhook_secret' => $secret,
                'is_active' => true,
            ], $headers)
            ->assertRedirect();

        $conn = ChannelConnection::withoutGlobalScopes()
            ->where('property_id', $propSanur->id)
            ->where('channel_code', 'booking_com')
            ->firstOrFail();

        // Stored encrypted in DB & never leaked to /channels Inertia props
        $rawSecret = DB::table('channel_connections')->where('id', $conn->id)->value('webhook_secret_encrypted');
        $this->assertNotSame($secret, $rawSecret);

        $this->actingAs($owner)
            ->withSession(['active_property_id' => $propSanur->id])
            ->get('/channels')
            ->assertOk()
            ->assertDontSee($secret)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connections.0.has_webhook_secret', true)
            );

        $this->actingAs($owner)
            ->withSession(['_token' => $csrf, 'active_property_id' => $propSanur->id])
            ->post("/channels/{$conn->id}/mappings", [
                '_token' => $csrf,
                'room_type_id' => $roomType->id,
                'rate_plan_id' => $ratePlan->id,
                'external_room_id' => 'BDC-RM-101',
                'external_rate_id' => 'BDC-RT-BAR',
            ], $headers)
            ->assertRedirect();

        $bookingPayload = [
            'external_booking_id' => 'BDC-RES-2026-9001',
            'external_room_id' => 'BDC-RM-101',
            'external_rate_id' => 'BDC-RT-BAR',
            'check_in' => '2026-12-10',
            'check_out' => '2026-12-12',
            'adults' => 2,
            'children' => 0,
            'currency' => 'IDR',
            'total_minor' => 3_600_000,
            'guest' => [
                'first_name' => 'Elena',
                'last_name' => 'Rostova',
                'email' => 'elena@example.com',
                'nationality_code' => 'DE',
            ],
        ];
        $rawJson = json_encode($bookingPayload, JSON_THROW_ON_ERROR);
        $validHmac = 'sha256=' . hash_hmac('sha256', $rawJson, $secret);

        // 2. Invalid signature fails closed (401)
        $this->call('POST', '/webhooks/ota/booking_com/KSN', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KALA_OTA_SIGNATURE' => 'sha256=deadbeef',
        ], $rawJson)->assertUnauthorized();

        // 3. Cross-property replay to KUB fails closed (401)
        $this->call('POST', '/webhooks/ota/booking_com/KUB', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KALA_OTA_SIGNATURE' => $validHmac,
        ], $rawJson)->assertUnauthorized();

        // 4. Valid HMAC ingests booking (201), allocates room 101, locks 2 room_nights, broadcasts Reverb
        $res = $this->call('POST', '/webhooks/ota/booking_com/KSN', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KALA_OTA_SIGNATURE' => $validHmac,
        ], $rawJson);

        $res->assertCreated()
            ->assertJsonPath('status', 'ingested')
            ->assertJsonPath('idempotent_skip', false)
            ->assertJsonPath('room_number', '101');

        Event::assertDispatched(TapeChartUpdated::class, fn ($e) => $e->propertyId === $propSanur->id && $e->action === 'ota_booking_ingested');
        $this->assertDatabaseCount('room_nights', 2);

        // 5. Idempotent replay returns 200 without duplicating reservation or room_nights
        $this->call('POST', '/webhooks/ota/booking_com/KSN', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KALA_OTA_SIGNATURE' => $validHmac,
        ], $rawJson)->assertOk()
            ->assertJsonPath('idempotent_skip', true)
            ->assertJsonPath('status', 'already_ingested');

        $this->assertDatabaseCount('room_nights', 2);

        // 6. Second distinct booking on overlapping dates returns 409 Conflict (anti-overbooking)
        $overbookPayload = $bookingPayload;
        $overbookPayload['external_booking_id'] = 'BDC-RES-2026-9002';
        $rawOverbook = json_encode($overbookPayload, JSON_THROW_ON_ERROR);

        $this->call('POST', '/webhooks/ota/booking_com/KSN', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KALA_OTA_SECRET' => $secret,
        ], $rawOverbook)->assertStatus(409);
    }
}
