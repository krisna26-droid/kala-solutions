<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C6.2a: a maintenance page where anyone looking after rooms reports a problem, the desk triages
 * it (priority, who fixes it, in progress), and it is resolved with a note that stays in the
 * history. Taking a room out of order changes what can be sold, so only operations staff do it.
 */
class MaintenanceTicketsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    private Room $room101;

    private Room $room102;

    private User $desk;

    private User $housekeeper;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Fix', 'slug' => 'kala-fx-' . Str::random(4)]);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Amed',
            'code' => 'FX-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        $this->room101 = $this->room('R101');
        $this->room102 = $this->room('R102');
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 1));

        $this->desk = $this->staff('front_desk', 'Desk Ayu');
        $this->housekeeper = $this->staff('housekeeping', 'Made Bersih');
        $this->manager = $this->staff('manager', 'Manager Wayan');
    }

    private function room(string $number): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->type->id,
            'room_number' => $number,
        ]);
    }

    private function staff(string $role, string $name, ?Tenant $tenant = null): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id, 'name' => $name]), $role);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function report(array $payload, ?User $as = null)
    {
        return $this->as($as ?? $this->desk)->post('/maintenance', $payload + ['room_id' => $this->room101->id, 'title' => 'AC bocor', 'priority' => 'medium']);
    }

    private function latestTicket(): MaintenanceTicket
    {
        return MaintenanceTicket::query()->latest('id')->firstOrFail();
    }

    private function oooOn(string $date): int
    {
        return (int) RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->type->id)->where('stay_date', $date)->value('ooo_rooms');
    }

    public function test_anyone_looking_after_rooms_reports_and_the_list_puts_urgent_first(): void
    {
        $this->report(['title' => 'AC bocor', 'priority' => 'high'], $this->housekeeper)->assertSessionHasNoErrors()->assertSessionHas('success');
        $reported = $this->latestTicket();
        $this->assertSame($this->housekeeper->id, (int) $reported->reported_by);
        $this->assertSame('open', $reported->status);
        $this->assertFalse((bool) $reported->blocks_room);
        $this->assertSame($this->property->id, (int) $reported->property_id);

        $this->report(['room_id' => $this->room102->id, 'title' => 'Lampu kamar mandi mati', 'priority' => 'low'])->assertSessionHasNoErrors();
        $this->report(['title' => 'Pipa pecah', 'priority' => 'urgent'], $this->manager)->assertSessionHasNoErrors();

        $this->as($this->desk)->get('/maintenance')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Maintenance/Index')
                ->where('filters.status', 'open')
                ->has('tickets', 3)
                ->where('tickets.0.title', 'Pipa pecah')
                ->where('tickets.0.priority', 'urgent')
                ->where('tickets.1.title', 'AC bocor')
                ->where('tickets.1.room_number', 'R101')
                ->where('tickets.1.reported_by_name', 'Made Bersih')
                ->where('tickets.2.title', 'Lampu kamar mandi mati')
                ->has('rooms', 2)
                ->where('can_block_rooms', true));

        $this->assertSame(3, AuditLog::withoutGlobalScopes()->where('action', 'maintenance.created')->count());

        // Bad reports are refused.
        $this->report(['title' => ''])->assertSessionHasErrors('title');
        $this->report(['priority' => 'whenever'])->assertSessionHasErrors('priority');
    }

    public function test_only_operations_staff_take_a_room_out_of_order(): void
    {
        $block = ['title' => 'Renovasi kamar mandi', 'blocks_room' => true, 'ooo_start_date' => '2026-12-12', 'ooo_end_date' => '2026-12-14'];

        $this->report($block, $this->housekeeper)->assertForbidden();
        $this->assertSame(0, MaintenanceTicket::query()->count());
        $this->as($this->housekeeper)->get('/maintenance')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can_block_rooms', false));

        $this->report($block)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->oooOn('2026-12-12'));
        $this->assertSame(1, $this->oooOn('2026-12-13'));
        $this->assertSame(0, $this->oooOn('2026-12-14'));

        // Dates are required and must make a range.
        $this->report(['blocks_room' => true, 'title' => 'X'] + ['room_id' => $this->room102->id])->assertSessionHasErrors('ooo_start_date');
        $this->report(['blocks_room' => true, 'title' => 'X', 'room_id' => $this->room102->id, 'ooo_start_date' => '2026-12-14', 'ooo_end_date' => '2026-12-12'])
            ->assertSessionHasErrors('ooo_end_date');
    }

    public function test_a_ticket_is_triaged_and_resolved_with_a_note(): void
    {
        $this->report(['title' => 'AC bocor', 'priority' => 'medium'])->assertSessionHasNoErrors();
        $ticket = $this->latestTicket();

        $this->as($this->desk)->post("/maintenance/{$ticket->id}", ['priority' => 'urgent', 'assigned_to' => $this->housekeeper->id, 'status' => 'in_progress'])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame('urgent', $ticket->priority);
        $this->assertSame($this->housekeeper->id, (int) $ticket->assigned_to);
        $this->assertSame('in_progress', $ticket->status);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'maintenance.updated')->count());

        // Only staff of this group who look after rooms can be given a ticket; resolving has its own step.
        $finance = $this->staff('finance', 'Finance');
        $this->as($this->desk)->post("/maintenance/{$ticket->id}", ['priority' => 'urgent', 'assigned_to' => $finance->id, 'status' => 'in_progress'])->assertSessionHasErrors('assigned_to');
        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $foreign = $this->staff('housekeeping', 'Foreign', $other);
        $this->as($this->desk)->post("/maintenance/{$ticket->id}", ['priority' => 'urgent', 'assigned_to' => $foreign->id, 'status' => 'in_progress'])->assertSessionHasErrors('assigned_to');
        $this->as($this->desk)->post("/maintenance/{$ticket->id}", ['priority' => 'urgent', 'status' => 'resolved'])->assertSessionHasErrors('status');

        // The housekeeper fixes it and says what was done.
        $this->as($this->housekeeper)->post("/maintenance/{$ticket->id}/resolve", ['resolution_note' => ''])->assertSessionHasErrors('resolution_note');
        $this->as($this->housekeeper)->post("/maintenance/{$ticket->id}/resolve", ['resolution_note' => 'Freon diisi ulang, saluran dibersihkan'])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame('resolved', $ticket->status);
        $this->assertSame($this->housekeeper->id, (int) $ticket->resolved_by);
        $this->assertSame('Freon diisi ulang, saluran dibersihkan', $ticket->resolution_note);
        $this->assertNotNull($ticket->resolved_at);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'maintenance.resolved')->count());

        // A resolved ticket is history: out of the open list, in the resolved one, and no longer editable.
        $this->as($this->desk)->get('/maintenance')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('tickets', 0));
        $this->as($this->desk)->get('/maintenance?status=resolved')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.status', 'resolved')
                ->has('tickets', 1)
                ->where('tickets.0.resolved_by_name', 'Made Bersih')
                ->where('tickets.0.resolution_note', 'Freon diisi ulang, saluran dibersihkan')
                ->where('tickets.0.assigned_to_name', 'Made Bersih'));
        $this->as($this->desk)->post("/maintenance/{$ticket->id}", ['priority' => 'low'])->assertSessionHasErrors('ticket');
        $this->as($this->desk)->post("/maintenance/{$ticket->id}/resolve", ['resolution_note' => 'Lagi'])->assertSessionHasErrors('ticket');
    }

    public function test_only_operations_staff_release_a_room_from_out_of_order(): void
    {
        $this->report(['title' => 'Renovasi', 'blocks_room' => true, 'ooo_start_date' => '2026-12-12', 'ooo_end_date' => '2026-12-14'])->assertSessionHasNoErrors();
        $ticket = $this->latestTicket();

        $this->as($this->housekeeper)->post("/maintenance/{$ticket->id}/resolve", ['resolution_note' => 'Selesai'])->assertForbidden();
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame(1, $this->oooOn('2026-12-12'));

        $this->as($this->desk)->post("/maintenance/{$ticket->id}/resolve", ['resolution_note' => 'Renovasi selesai, sudah dicek'])->assertSessionHasNoErrors();
        $this->assertSame('resolved', $ticket->fresh()->status);
        $this->assertSame(0, $this->oooOn('2026-12-12'));
        $this->assertSame(0, DB::table('room_nights')->where('maintenance_ticket_id', $ticket->id)->count());
    }

    public function test_tickets_stay_within_the_property(): void
    {
        $other = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Other',
            'code' => 'FY-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $otherType = RoomType::create(['tenant_id' => $this->tenant->id, 'property_id' => $other->id, 'code' => 'STD', 'name' => 'Std', 'max_occupancy' => 2, 'base_rate_minor' => 1]);
        $otherRoom = Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $other->id, 'room_type_id' => $otherType->id, 'room_number' => 'O1']);
        $foreignTicket = MaintenanceTicket::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $other->id, 'room_id' => $otherRoom->id,
            'title' => 'Elsewhere', 'priority' => 'low', 'status' => 'open',
        ]);

        $this->report(['room_id' => $otherRoom->id])->assertSessionHasErrors('room_id');
        $this->as($this->desk)->post("/maintenance/{$foreignTicket->id}", ['priority' => 'urgent'])->assertNotFound();
        $this->as($this->desk)->post("/maintenance/{$foreignTicket->id}/resolve", ['resolution_note' => 'Nope'])->assertNotFound();
        $this->assertSame('open', $foreignTicket->fresh()->status);
        $this->as($this->desk)->get('/maintenance?status=all')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('tickets', 0));

        $this->as($this->staff('finance', 'Finance'))->get('/maintenance')->assertForbidden();
    }

    public function test_refusals_and_results_follow_the_language_the_staff_picked(): void
    {
        $block = ['room_id' => $this->room101->id, 'title' => 'Renovasi kamar mandi', 'priority' => 'medium',
            'blocks_room' => true, 'ooo_start_date' => '2026-12-12', 'ooo_end_date' => '2026-12-14'];
        $in = fn (string $locale) => $this->actingAs($this->desk)
            ->withSession(['active_property_id' => $this->property->id, 'locale' => $locale]);

        $in('en')->post('/maintenance', $block)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Maintenance ticket created for room R101.');
        $in('en')->post('/maintenance', $block)
            ->assertSessionHasErrors(['maintenance' => 'Room already has an active reservation or OOO block in the selected date range.']);
        $in('id')->post('/maintenance', $block)
            ->assertSessionHasErrors(['maintenance' => 'Kamar ini sudah punya reservasi aktif atau blok OOO pada rentang tanggal tersebut.']);
    }
}
