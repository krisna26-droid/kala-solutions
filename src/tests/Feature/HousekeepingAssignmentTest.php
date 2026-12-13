<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\HousekeepingTask;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C6.1: the desk hands out the day's rooms to housekeepers, and each housekeeper sees and works
 * through their own list. A room keeps one open task: a checkout turnover task is assigned, not
 * duplicated.
 */
class HousekeepingAssignmentTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    /** @var array<string, Room> */
    private array $rooms = [];

    private Room $elsewhere;

    private User $desk;

    private User $hk1;

    private User $hk2;

    private HousekeepingTask $turnover;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala HK', 'slug' => 'kala-hk-' . Str::random(4)]);
        $this->property = $this->property('HKA');
        $type = $this->roomType($this->property);
        foreach (['101' => 'dirty', '102' => 'dirty', '103' => 'clean'] as $number => $status) {
            // Numeric string keys become integers in PHP arrays; the room number is a string.
            $this->rooms[$number] = $this->room($this->property, $type, (string) $number, $status);
        }
        $other = $this->property('HKB');
        $this->elsewhere = $this->room($other, $this->roomType($other), '201', 'dirty');

        $this->desk = $this->staff('front_desk', 'Desk Ayu');
        $this->hk1 = $this->staff('housekeeping', 'Made Bersih');
        $this->hk2 = $this->staff('housekeeping', 'Ketut Rapi');

        // Room 101 was checked out this morning and already has its turnover task.
        $this->turnover = $this->asTenant(fn (): HousekeepingTask => HousekeepingTask::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_id' => $this->rooms['101']->id,
            'business_date' => '2026-12-10',
            'status' => 'pending',
            'notes' => 'Checkout turnover (HK-1)',
        ]));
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

    private function roomType(Property $property): RoomType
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

    private function room(Property $property, RoomType $type, string $number, string $status): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $type->id,
            'room_number' => $number,
            'housekeeping_status' => $status,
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

    private function assign(array $rooms, ?int $userId, ?User $as = null)
    {
        return $this->as($as ?? $this->desk)->post('/housekeeping/assign', [
            'room_ids' => array_map(fn ($r) => $r instanceof Room ? $r->id : $r, $rooms),
            'user_id' => $userId,
        ]);
    }

    private function tasksOf(Room $room)
    {
        return HousekeepingTask::withoutGlobalScopes()->where('room_id', $room->id)->orderBy('id')->get();
    }

    public function test_the_desk_assigns_rooms_without_duplicating_tasks(): void
    {
        $this->assign([$this->rooms['101'], $this->rooms['102']], $this->hk1->id)
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        // The turnover task of 101 is assigned rather than doubled.
        $this->assertCount(1, $this->tasksOf($this->rooms['101']));
        $this->assertSame($this->hk1->id, (int) $this->tasksOf($this->rooms['101'])->first()->assigned_to_user_id);

        // 102 had no task: one is opened for today.
        $task = $this->tasksOf($this->rooms['102'])->sole();
        $this->assertSame($this->hk1->id, (int) $task->assigned_to_user_id);
        $this->assertSame('pending', $task->status);
        $this->assertSame('2026-12-10', $task->business_date->toDateString());
        $this->assertSame($this->property->id, (int) $task->property_id);

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'housekeeping.assigned')->sole();
        $this->assertSame($this->hk1->id, $audit->metadata['user_id']);
        $this->assertEqualsCanonicalizing([$this->rooms['101']->id, $this->rooms['102']->id], $audit->metadata['room_ids']);

        // Handing 102 to someone else moves the same task.
        $this->assign([$this->rooms['102']], $this->hk2->id)->assertSessionHasNoErrors();
        $this->assertSame($this->hk2->id, (int) $this->tasksOf($this->rooms['102'])->sole()->assigned_to_user_id);

        // Taking 101 back leaves its task unassigned, not deleted.
        $this->assign([$this->rooms['101']], null)->assertSessionHasNoErrors();
        $this->assertNull($this->tasksOf($this->rooms['101'])->sole()->assigned_to_user_id);
    }

    public function test_assignments_are_checked(): void
    {
        // A housekeeper does not hand out work.
        $this->assign([$this->rooms['102']], $this->hk2->id, $this->hk1)->assertForbidden();

        // Only housekeepers of this group can be given rooms.
        $this->assign([$this->rooms['102']], $this->desk->id)->assertSessionHasErrors('user_id');
        $otherTenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $foreign = $this->staff('housekeeping', 'Foreign', $otherTenant);
        $this->assign([$this->rooms['102']], $foreign->id)->assertSessionHasErrors('user_id');
        $this->assign([$this->rooms['102']], 999999)->assertSessionHasErrors('user_id');

        // Only rooms of the active property, all or nothing.
        $this->assign([$this->rooms['101'], $this->elsewhere], $this->hk1->id)->assertSessionHasErrors('room_ids');
        $this->assign([], $this->hk1->id)->assertSessionHasErrors('room_ids');

        $this->assertNull($this->turnover->fresh()->assigned_to_user_id);
        $this->assertCount(0, $this->tasksOf($this->rooms['102']));
        $this->assertCount(0, $this->tasksOf($this->elsewhere));

        // Staff without housekeeping access do not reach it at all.
        $this->assign([$this->rooms['102']], $this->hk1->id, $this->staff('finance', 'Finance'))->assertForbidden();
    }

    public function test_each_housekeeper_sees_their_own_rooms_and_the_desk_sees_the_board(): void
    {
        $this->assign([$this->rooms['101']], $this->hk1->id)->assertSessionHasNoErrors();
        $this->assign([$this->rooms['102']], $this->hk2->id)->assertSessionHasNoErrors();

        $this->as($this->hk1)->get('/housekeeping')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Housekeeping/Index')
                ->where('business_date', '2026-12-10')
                ->where('can_assign', false)
                ->has('staff', 0)
                ->has('my_tasks', 1)
                ->where('my_tasks.0.room_number', '101')
                ->where('my_tasks.0.status', 'pending')
                ->where('my_tasks.0.housekeeping_status', 'dirty')
                ->where('my_tasks.0.notes', 'Checkout turnover (HK-1)'));

        $this->as($this->desk)->get('/housekeeping')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can_assign', true)
                ->has('staff', 2)
                ->where('staff.0.name', 'Ketut Rapi')
                ->where('staff.1.name', 'Made Bersih')
                ->where('rooms', fn ($rooms) => collect($rooms)->firstWhere('room_number', '101')['task']['assigned_to_name'] === 'Made Bersih'
                    && collect($rooms)->firstWhere('room_number', '102')['task']['assigned_to_name'] === 'Ketut Rapi'
                    && collect($rooms)->firstWhere('room_number', '103')['task'] === null));
    }

    public function test_a_housekeeper_starts_and_finishes_their_room(): void
    {
        $this->assign([$this->rooms['101']], $this->hk1->id)->assertSessionHasNoErrors();
        $task = $this->turnover->fresh();

        // Someone else's room cannot be started.
        $this->as($this->hk2)->post("/housekeeping/tasks/{$task->id}/start")->assertForbidden();
        $this->assertSame('pending', $task->fresh()->status);

        $this->as($this->hk1)->post("/housekeeping/tasks/{$task->id}/start")->assertSessionHasNoErrors();
        $this->assertSame('in_progress', $task->fresh()->status);

        $this->as($this->hk1)->post("/housekeeping/rooms/{$this->rooms['101']->id}/status", ['status' => 'clean'])->assertSessionHasNoErrors();
        $this->assertSame('clean', $task->fresh()->status);
        $this->assertNotNull($task->fresh()->completed_at);
        $this->assertSame('clean', $this->rooms['101']->fresh()->housekeeping_status);

        // A finished room cannot be started again, and it stays on today's list as done.
        $this->as($this->hk1)->post("/housekeeping/tasks/{$task->id}/start")->assertSessionHasErrors('task');
        $this->as($this->hk1)->get('/housekeeping')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('my_tasks', 1)->where('my_tasks.0.status', 'clean'));

        // A task of another property is not found.
        $foreignTask = $this->asTenant(fn (): HousekeepingTask => HousekeepingTask::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->elsewhere->property_id,
            'room_id' => $this->elsewhere->id,
            'business_date' => '2026-12-10',
            'status' => 'pending',
            'assigned_to_user_id' => $this->hk1->id,
        ]));
        $this->as($this->hk1)->post("/housekeeping/tasks/{$foreignTask->id}/start")->assertNotFound();
    }
}
