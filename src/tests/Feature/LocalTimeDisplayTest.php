<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\ChannelSyncLog;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Found in the production smoke test of 2026-12-13: times on the maintenance and channel pages were
 * shown in UTC (a ticket reported at 13:48 in Bali read 05:48). Staff read times in the property's
 * own time zone.
 */
class LocalTimeDisplayTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Time', 'slug' => 'kala-tz-' . Str::random(4)]);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Bali',
            'code' => 'TZ-' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-13',
        ]);
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        $this->room = Room::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'room_type_id' => $type->id, 'room_number' => 'T1',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $role)
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    public function test_maintenance_times_are_shown_in_the_property_time_zone(): void
    {
        // 05:48 UTC is 13:48 in Bali (UTC+8).
        Carbon::setTestNow(Carbon::parse('2026-12-13 05:48:17', 'UTC'));

        $this->as('front_desk')->post('/maintenance', ['room_id' => $this->room->id, 'title' => 'AC bocor', 'priority' => 'low'])
            ->assertSessionHasNoErrors();
        $this->as('front_desk')->get('/maintenance')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tickets.0.created_at', '2026-12-13 13:48'));

        Carbon::setTestNow(Carbon::parse('2026-12-13 16:05:00', 'UTC'));
        $ticketId = \App\Models\MaintenanceTicket::query()->latest('id')->value('id');
        $this->as('front_desk')->post("/maintenance/{$ticketId}/resolve", ['resolution_note' => 'Freon diisi'])->assertSessionHasNoErrors();

        // 16:05 UTC is already the next day in Bali.
        $this->as('front_desk')->get('/maintenance?status=resolved')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tickets.0.created_at', '2026-12-13 13:48')
                ->where('tickets.0.resolved_at', '2026-12-14 00:05'));
    }

    public function test_channel_sync_times_are_shown_in_the_property_time_zone(): void
    {
        app(TenantContext::class)->runAs($this->tenant, function (): void {
            $connection = ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'channel_code' => 'booking_com',
                'name' => 'Booking.com',
                'is_active' => true,
                'last_synced_at' => Carbon::parse('2026-12-13 05:00:00', 'UTC'),
            ]);
            ChannelSyncLog::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'channel_connection_id' => $connection->id,
                'direction' => 'outbound',
                'external_event_id' => 'evt-1',
                'status' => 'success',
                'processed_at' => Carbon::parse('2026-12-13 23:30:00', 'UTC'),
            ]);
        });

        $this->as('owner')->get('/channels')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connections.0.last_synced_at', '2026-12-13 13:00')
                ->where('logs.0.processed_at', '2026-12-14 07:30'));
    }
}
