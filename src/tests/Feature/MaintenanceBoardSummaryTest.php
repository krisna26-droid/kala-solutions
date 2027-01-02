<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The maintenance page opens with what needs attention: how many tickets each tab holds, how many
 * open ones are urgent or high, and how many rooms are out of order or out of service right now.
 * Counts are for the active property only.
 */
class MaintenanceBoardSummaryTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Fix Sum', 'slug' => 'kala-fxs-' . Str::random(4)]);
        $this->property = $this->property('FXS');
        $this->type = $this->type($this->property);
    }

    private function property(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala ' . $prefix,
            'code' => $prefix . '-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function type(Property $property): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
    }

    private function room(string $number, ?Property $property = null, ?RoomType $type = null): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => ($property ?? $this->property)->id,
            'room_type_id' => ($type ?? $this->type)->id,
            'room_number' => $number,
        ]);
    }

    private function ticket(Room $room, string $priority, string $status, array $extra = []): void
    {
        MaintenanceTicket::create($extra + [
            'tenant_id' => $this->tenant->id,
            'property_id' => $room->property_id,
            'room_id' => $room->id,
            'title' => 'Fix ' . $room->room_number,
            'priority' => $priority,
            'status' => $status,
        ]);
    }

    public function test_the_page_counts_tabs_priorities_and_closed_rooms(): void
    {
        $r101 = $this->room('101');
        $r102 = $this->room('102');
        $r103 = $this->room('103');

        $this->ticket($r101, 'urgent', 'open', ['blocks_room' => true, 'ooo_start_date' => '2026-12-09', 'ooo_end_date' => '2026-12-12']);
        // A second out-of-order ticket on the same room is still one room closed.
        $this->ticket($r101, 'high', 'in_progress', ['blocks_room' => true, 'ooo_start_date' => '2026-12-10', 'ooo_end_date' => '2026-12-11']);
        $this->ticket($r102, 'medium', 'open', ['out_of_service' => true]);
        $this->ticket($r103, 'low', 'open');
        // Resolved tickets count in the history, never as rooms closed or urgent work.
        $this->ticket($r103, 'urgent', 'resolved', ['blocks_room' => true, 'ooo_start_date' => '2026-12-01', 'ooo_end_date' => '2026-12-03']);
        $this->ticket($r102, 'high', 'resolved', ['out_of_service' => true]);

        $otherProperty = $this->property('FXO');
        $this->ticket($this->room('901', $otherProperty, $this->type($otherProperty)), 'urgent', 'open', ['out_of_service' => true]);

        $desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        $this->actingAs($desk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/maintenance?status=resolved')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Maintenance/Index')
                ->has('tickets', 2)
                ->where('status_counts', ['open' => 4, 'resolved' => 2, 'all' => 6])
                ->where('summary', ['urgent' => 1, 'high' => 1, 'rooms_out_of_order' => 1, 'rooms_out_of_service' => 1]));
    }
}
