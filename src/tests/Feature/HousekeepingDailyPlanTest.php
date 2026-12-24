<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\HousekeepingTask;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\KalaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C6.2: every business day starts with a cleaning list. Rooms whose guests stay on get a
 * stayover task (the room is marked dirty so it is serviced), rooms left by a guest keep their
 * turnover task, and the desk can rebuild the list without duplicates. A daily report shows what
 * was cleaned, by whom and when.
 */
class HousekeepingDailyPlanTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'hk-plan-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    /** @var array<string, Room> */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala HK Plan', 'slug' => 'kala-hkp-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Plan',
            'code' => 'HKP' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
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
        foreach (['101', '102', '103', '104', '105'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->type->id,
                'room_number' => $number,
                'housekeeping_status' => 'clean',
                'is_active' => true,
            ]);
        }

        // 101 stays on (arrived yesterday, leaves in two days), 102 leaves today, 103 arrived today,
        // 104 is booked but not yet arrived, 105 is empty.
        $this->stay('101', 'checked_in', '2026-12-09', '2026-12-12');
        $this->stay('102', 'checked_in', '2026-12-08', '2026-12-10');
        $this->stay('103', 'checked_in', '2026-12-10', '2026-12-13');
        $this->stay('104', 'confirmed', '2026-12-09', '2026-12-12');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function stay(string $room, string $status, string $in, string $out): Reservation
    {
        return $this->asTenant(function () use ($room, $status, $in, $out): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Guest', 'last_name' => $room]);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => 'HKP-' . $room,
                'primary_guest_id' => $guest->id,
                'status' => $status,
                'check_in_date' => $in,
                'check_out_date' => $out,
                'currency_code' => 'IDR',
                'source' => 'direct',
            ]);
            ReservationRoom::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'reservation_id' => $reservation->id,
                'room_type_id' => $this->type->id,
                'room_id' => $this->rooms[$room]->id,
                'check_in_date' => $in,
                'check_out_date' => $out,
                'status' => 'active',
            ]);

            return $reservation;
        });
    }

    private function staff(string $role, string $name = 'Staff'): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => $name]), $role);
    }

    private function plan(User $user)
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/housekeeping/plan', ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function tasks()
    {
        return HousekeepingTask::withoutGlobalScopes()->where('property_id', $this->property->id)->orderBy('id')->get();
    }

    public function test_the_desk_builds_the_list_of_rooms_to_service_once(): void
    {
        $desk = $this->staff('front_desk');

        $this->plan($desk)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->plan($desk)->assertSessionHasNoErrors();

        $tasks = $this->tasks();
        $this->assertCount(1, $tasks, 'only the room whose guest stays on is serviced');
        $task = $tasks->sole();
        $this->assertSame($this->rooms['101']->id, (int) $task->room_id);
        $this->assertSame('stayover', $task->task_type);
        $this->assertSame('pending', $task->status);
        $this->assertSame('2026-12-10', $task->business_date->toDateString());
        $this->assertSame('dirty', $this->rooms['101']->fresh()->housekeeping_status);
        foreach (['102', '103', '104', '105'] as $untouched) {
            $this->assertSame('clean', $this->rooms[$untouched]->fresh()->housekeeping_status, "room {$untouched}");
        }
    }

    public function test_a_room_already_on_the_list_is_not_added_again(): void
    {
        $this->asTenant(fn () => HousekeepingTask::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_id' => $this->rooms['101']->id,
            'business_date' => '2026-12-09',
            'status' => 'in_progress',
        ]));

        $this->plan($this->staff('front_desk'))->assertSessionHasNoErrors();

        $this->assertCount(1, $this->tasks());
    }

    public function test_housekeepers_cannot_rebuild_the_list(): void
    {
        $this->plan($this->staff('housekeeping'))->assertForbidden();
        $this->assertCount(0, $this->tasks());
    }

    public function test_the_night_audit_starts_each_day_with_the_list(): void
    {
        $this->travelTo('2026-12-21 00:30:00');
        $this->seed(KalaDemoSeeder::class);
        $property = Property::withoutGlobalScopes()->where('code', 'KSV')->firstOrFail();
        $today = $property->current_business_date->toDateString();

        $stayingOn = ReservationRoom::withoutGlobalScopes()
            ->where('property_id', $property->id)
            ->where('status', 'active')
            ->whereNotNull('room_id')
            ->whereDate('check_in_date', '<', $today)
            ->whereDate('check_out_date', '>', $today)
            ->whereHas('reservation', fn ($q) => $q->withoutGlobalScopes()->where('status', 'checked_in'))
            ->pluck('room_id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();
        $this->assertNotEmpty($stayingOn, 'the demo has guests staying on');

        // Each room whose guest stays on is on today's list: a stayover opened today, or one from an
        // earlier day that nobody has finished yet.
        $stayovers = HousekeepingTask::withoutGlobalScopes()
            ->where('property_id', $property->id)
            ->where('task_type', 'stayover')
            ->where(fn ($q) => $q->whereDate('business_date', $today)->orWhereIn('status', HousekeepingTask::OPEN_STATUSES))
            ->whereIn('room_id', $stayingOn)
            ->pluck('room_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();
        $this->assertSame($stayingOn, $stayovers);

        $this->assertGreaterThan(0, HousekeepingTask::withoutGlobalScopes()->where('property_id', $property->id)->where('task_type', 'turnover')->count());
    }

    public function test_the_daily_report_shows_what_was_cleaned_by_whom(): void
    {
        $hk = $this->staff('housekeeping', 'Made Bersih');
        $this->asTenant(function () use ($hk): void {
            HousekeepingTask::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_id' => $this->rooms['102']->id,
                'task_type' => 'turnover',
                'business_date' => '2026-12-10',
                'status' => 'clean',
                'assigned_to_user_id' => $hk->id,
                'completed_at' => '2026-12-10 03:15:00',
            ]);
            HousekeepingTask::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_id' => $this->rooms['101']->id,
                'task_type' => 'stayover',
                'business_date' => '2026-12-10',
                'status' => 'pending',
            ]);
            HousekeepingTask::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_id' => $this->rooms['105']->id,
                'business_date' => '2026-12-09',
                'status' => 'clean',
            ]);
        });

        $desk = $this->staff('front_desk');
        $this->actingAs($desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/housekeeping/report')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Housekeeping/Report')
                ->where('date', '2026-12-10')
                ->where('summary.total', 2)
                ->where('summary.done', 1)
                ->where('summary.open', 1)
                ->where('summary.by_type.turnover', 1)
                ->where('summary.by_type.stayover', 1)
                ->where('summary.by_housekeeper.0.name', 'Made Bersih')
                ->where('summary.by_housekeeper.0.done', 1)
                ->has('rows', 2)
                ->where('rows.0.room_number', '101')
                ->where('rows.0.task_type', 'stayover')
                ->where('rows.1.room_number', '102')
                ->where('rows.1.assigned_to_name', 'Made Bersih')
                ->where('rows.1.completed_at', '11:15'));

        $this->actingAs($desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/housekeeping/report?date=2026-12-09')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('summary.total', 1)->where('rows.0.room_number', '105'));

        $this->actingAs($desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/housekeeping/report?date=nope')
            ->assertSessionHasErrors('date');

        $csv = $this->actingAs($desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/housekeeping/report.csv?date=2026-12-10')
            ->assertOk()
            ->streamedContent();
        // Read it as a spreadsheet would: quoting of values with spaces is up to the CSV writer.
        $lines = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", $csv))));
        $this->assertSame(['room', 'type', 'task', 'status', 'housekeeper', 'completed'], $lines[0]);
        $this->assertContains(['102', 'Deluxe', 'turnover', 'clean', 'Made Bersih', '11:15'], $lines);
        $this->assertContains(['101', 'Deluxe', 'stayover', 'pending', '', ''], $lines);
    }

    public function test_the_board_says_what_kind_of_cleaning_each_room_needs(): void
    {
        $desk = $this->staff('front_desk');
        $this->plan($desk);

        $this->actingAs($desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/housekeeping')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rooms.0.room_number', '101')
                ->where('rooms.0.task.task_type', 'stayover'));
    }
}
