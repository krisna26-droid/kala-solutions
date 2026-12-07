<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\MaintenanceTicket;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class OperationsUiAndWebhookTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private function seedStaffAndProperty(): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala UI Group',
            'slug' => 'kala-ui-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Jimbaran',
            'code' => 'KJM-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe Room',
            'base_occupancy' => 2,
            'max_occupancy' => 3,
            'base_rate_minor' => 1_500_000,
        ]);

        $room = Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => '301',
        ]);

        $userCols = Schema::getColumnListing('users');
        $userData = array_intersect_key([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Manager',
            'email' => 'manager.' . Str::random(5) . '@kala.test',
            'password' => Hash::make('password'),
            'role' => 'manager',
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], array_flip($userCols));

        $userId = DB::table('users')->insertGetId($userData);
        $user = $this->grantRole(User::withoutGlobalScopes()->findOrFail($userId));

        return [$tenant, $property, $roomType, $room, $user];
    }

    public function test_tape_chart_inertia_page_renders_for_authenticated_staff(): void
    {
        $this->withoutVite();
        [, $property, , , $user] = $this->seedStaffAndProperty();

        $response = $this->actingAs($user)->get('/tape-chart');

        $response->assertOk();
        $response->assertSee('TapeChart');
        $response->assertSee($property->code);
    }

    public function test_staff_can_create_and_resolve_ooo_ticket_via_http(): void
    {
        [, , , $room, $user] = $this->seedStaffAndProperty();

        $createRes = $this->actingAs($user)
            ->withSession(['_token' => 'test-token'])
            ->postJson('/operations/maintenance', [
                'room_id' => $room->id,
                'title' => 'Water Heater Replacement',
                'priority' => 'high',
                'blocks_room' => true,
                'ooo_start_date' => '2026-12-10',
                'ooo_end_date' => '2026-12-12',
            ], ['X-CSRF-TOKEN' => 'test-token']);

        $createRes->assertCreated()
            ->assertJsonPath('ticket.status', 'open');

        $ticketId = $createRes->json('ticket.id');
        $this->assertSame(
            2,
            DB::table('room_nights')->where('maintenance_ticket_id', $ticketId)->where('block_type', 'ooo')->count()
        );

        $resolveRes = $this->actingAs($user)
            ->withSession(['_token' => 'test-token'])
            ->postJson("/operations/maintenance/{$ticketId}/resolve", [], ['X-CSRF-TOKEN' => 'test-token']);

        $resolveRes->assertOk()
            ->assertJsonPath('ticket.status', 'resolved');

        $this->assertSame(
            0,
            DB::table('room_nights')->where('maintenance_ticket_id', $ticketId)->count()
        );
    }

    public function test_staff_can_create_payment_link_and_public_webhook_settles_it_idempotently(): void
    {
        [, , , , $user] = $this->seedStaffAndProperty();

        $createRes = $this->actingAs($user)
            ->withSession(['_token' => 'test-token'])
            ->postJson('/operations/payments', [
                'provider' => 'xendit',
                'amount_minor' => 2_500_000,
                'currency' => 'IDR',
                'customer_name' => 'Putu Mahendra',
            ], ['X-CSRF-TOKEN' => 'test-token']);

        $createRes->assertCreated()
            ->assertJsonPath('transaction.provider', 'xendit')
            ->assertJsonPath('transaction.status', 'pending');

        $externalRef = $createRes->json('transaction.external_reference');

        // Public webhook with invalid token must return 401
        $badWebhook = $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_http_bad',
            'external_reference' => $externalRef,
            'status' => 'paid',
        ], ['X-Callback-Token' => 'invalid-token']);
        $badWebhook->assertStatus(401);

        // Public webhook with valid token settles transaction (no auth, no CSRF)
        $okWebhook = $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_http_001',
            'external_reference' => $externalRef,
            'status' => 'paid',
        ], ['X-Callback-Token' => 'kala-xendit-dev-token']);
        $okWebhook->assertOk()
            ->assertJsonPath('idempotent_skip', false)
            ->assertJsonPath('status', 'paid');

        // Duplicate webhook is skipped idempotently
        $dupWebhook = $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_http_001',
            'external_reference' => $externalRef,
            'status' => 'paid',
        ], ['X-Callback-Token' => 'kala-xendit-dev-token']);
        $dupWebhook->assertOk()
            ->assertJsonPath('idempotent_skip', true);

        $tx = PaymentTransaction::where('external_reference', $externalRef)->firstOrFail();
        $this->assertSame('paid', $tx->status);
    }

    public function test_staff_can_push_channel_ari_via_http(): void
    {
        [$tenant, $property, $roomType, , $user] = $this->seedStaffAndProperty();

        $ratePlan = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'code' => 'BAR-RO',
            'name' => 'Best Available Rate',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_500_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);

        $connection = ChannelConnection::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'channel_code' => 'booking_com',
            'name' => 'Booking.com',
            'is_active' => true,
        ]);

        ChannelRoomMapping::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'channel_connection_id' => $connection->id,
            'room_type_id' => $roomType->id,
            'rate_plan_id' => $ratePlan->id,
            'external_room_id' => 'BDC-100',
            'external_rate_id' => 'BDC-BAR',
            'is_active' => true,
        ]);

        $res = $this->actingAs($user)
            ->withSession(['_token' => 'test-token'])
            ->postJson("/operations/channels/{$connection->id}/push-ari", [
                'start_date' => '2026-12-10',
                'days' => 7,
            ], ['X-CSRF-TOKEN' => 'test-token']);

        $res->assertOk()
            ->assertJsonPath('items_pushed', 7);
    }
}
