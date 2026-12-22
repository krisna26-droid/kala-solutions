<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\HousekeepingTask;
use App\Models\NightAuditRun;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\BookingSourceService;
use Carbon\CarbonImmutable;
use Database\Seeders\KalaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A local demo property built by driving the app itself: ten days of bookings, check-ins,
 * payments, check-outs and Night Audits up to today, so reports have history, and today has
 * arrivals to check in, departures to check out and in-house guests. Never runs in production.
 */
class KalaDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();
        // 08:30 in Bali on 21 December 2026.
        $this->travelTo('2026-12-21 00:30:00');
    }

    private function property(): Property
    {
        return Property::withoutGlobalScopes()->where('code', KalaDemoSeeder::PROPERTY_CODE)->firstOrFail();
    }

    /** @return \Illuminate\Support\Collection<int, Reservation> */
    private function reservations()
    {
        return Reservation::withoutGlobalScopes()->where('property_id', $this->property()->id)->get();
    }

    private function balance(Reservation $reservation): int
    {
        $folios = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return (int) FolioEntry::withoutGlobalScopes()->whereIn('folio_id', $folios)->sum('amount_minor');
    }

    public function test_the_demo_property_reaches_today_through_ten_audited_days(): void
    {
        $this->seed(KalaDemoSeeder::class);

        $property = $this->property();
        $this->assertSame('2026-12-21', $property->current_business_date->toDateString());
        $this->assertSame(10, NightAuditRun::withoutGlobalScopes()->where('property_id', $property->id)->count());

        $byStatus = $this->reservations()->countBy('status')->all();
        $this->assertSame(10, $byStatus['checked_out'] ?? 0);
        $this->assertSame(6, $byStatus['checked_in'] ?? 0);
        $this->assertSame(11, $byStatus['confirmed'] ?? 0);
        $this->assertSame(2, $byStatus['cancelled'] ?? 0);
        $this->assertSame(1, $byStatus['no_show'] ?? 0);

        // Every finished stay is paid in full and its folio closed.
        foreach ($this->reservations()->where('status', 'checked_out') as $stay) {
            $this->assertSame(0, $this->balance($stay), "{$stay->confirmation_code} left a balance");
            $this->assertSame(0, Folio::withoutGlobalScopes()->where('reservation_id', $stay->id)->where('status', '!=', 'closed')->count());
        }

        // Room nights and extras were posted by Night Audit on their own dates.
        $entries = FolioEntry::withoutGlobalScopes()->where('property_id', $property->id);
        $this->assertGreaterThan(30, (clone $entries)->where('entry_type', 'room_charge')->count());
        $this->assertGreaterThan(0, (clone $entries)->where('entry_type', 'addon')->where('idempotency_key', 'like', 'addon:%')->count());
        $this->assertSame(0, (clone $entries)->where('business_date', '>=', '2026-12-21')->where('entry_type', 'room_charge')->count());
    }

    public function test_today_has_arrivals_ready_departures_and_guests_in_house(): void
    {
        $this->seed(KalaDemoSeeder::class);
        $stays = $this->reservations();

        $arrivals = $stays->filter(fn (Reservation $r) => $r->status === 'confirmed' && $r->check_in_date->toDateString() === '2026-12-21');
        $this->assertCount(3, $arrivals);
        foreach ($arrivals as $arrival) {
            $roomId = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $arrival->id)->value('room_id');
            $room = Room::withoutGlobalScopes()->findOrFail($roomId);
            $this->assertContains($room->housekeeping_status, ['clean', 'inspected'], "room for {$arrival->confirmation_code} is not ready");
        }

        $departures = $stays->filter(fn (Reservation $r) => $r->status === 'checked_in' && $r->check_out_date->toDateString() === '2026-12-21')->values();
        $this->assertCount(2, $departures);
        $balances = $departures->map(fn (Reservation $r) => $this->balance($r))->sort()->values()->all();
        $this->assertSame(0, $balances[0], 'one departure is ready to check out');
        $this->assertGreaterThan(0, $balances[1], 'one departure still has a balance to collect');

        $this->assertCount(4, $stays->filter(fn (Reservation $r) => $r->status === 'checked_in' && $r->check_out_date->toDateString() > '2026-12-21'));
        foreach (['agoda', 'booking_com', 'booking_engine', 'direct', 'expedia'] as $source) {
            $this->assertTrue($stays->contains('source', $source), "no {$source} booking");
        }
    }

    public function test_the_booking_engine_and_staff_logins_are_ready_to_demo(): void
    {
        $this->seed(KalaDemoSeeder::class);
        $property = $this->property();
        $tenant = Tenant::query()->where('slug', KalaDemoSeeder::TENANT_SLUG)->firstOrFail();

        $this->assertSame(4, CatalogItem::withoutGlobalScopes()->where('property_id', $property->id)->where('sold_online', true)->where('is_active', true)->count());
        $this->assertSame(3, PromoCode::withoutGlobalScopes()->where('property_id', $property->id)->count());
        $this->assertSame('simulated', PropertyPaymentGateway::withoutGlobalScopes()->where('property_id', $property->id)->value('mode'));
        $this->assertSame(0, RoomType::withoutGlobalScopes()->where('property_id', $property->id)->whereNull('description')->count());

        $this->get("/book/{$property->code}?check_in=2026-12-24&check_out=2026-12-27&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/Book')
                ->has('offers', 3)
                ->has('addons', 4));

        $registrar = app(PermissionRegistrar::class);
        foreach (KalaDemoSeeder::USERS as $role => $email) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertSame($tenant->id, (int) $user->tenant_id);
            $this->assertTrue(Hash::check(KalaDemoSeeder::PASSWORD, $user->password));
            $registrar->setPermissionsTeamId($tenant->id);
            $this->assertTrue($user->unsetRelation('roles')->hasRole($role), "{$email} should be {$role}");
            $registrar->setPermissionsTeamId(null);
        }

        $owner = User::query()->where('email', KalaDemoSeeder::USERS['owner'])->firstOrFail();
        $this->actingAs($owner)->withSession(['active_property_id' => $property->id])->get('/reservations')->assertOk();
    }

    public function test_bookings_were_made_ahead_of_arrival_like_real_ones(): void
    {
        $this->seed(KalaDemoSeeder::class);
        $property = $this->property();

        foreach ($this->reservations() as $reservation) {
            $this->assertTrue($reservation->created_at->lessThanOrEqualTo(now()), "{$reservation->confirmation_code} was booked in the future");
            $bookedLocally = $reservation->created_at->copy()->setTimezone(KalaDemoSeeder::TIMEZONE)->toDateString();
            $this->assertLessThan($reservation->check_in_date->toDateString(), $bookedLocally, "{$reservation->confirmation_code} was booked on or after arrival");
        }

        $report = app(BookingSourceService::class)->forRange(
            $property,
            CarbonImmutable::parse('2026-12-11'),
            CarbonImmutable::parse('2027-01-15'),
        );
        $this->assertGreaterThanOrEqual(7.0, $report['totals']['avg_lead_days']);
        $this->assertLessThanOrEqual(60.0, $report['totals']['avg_lead_days']);
    }

    public function test_rooms_made_ready_for_guests_close_their_housekeeping_tasks(): void
    {
        $this->seed(KalaDemoSeeder::class);
        $property = $this->property();

        $tasks = HousekeepingTask::withoutGlobalScopes()->where('property_id', $property->id)->get();
        $this->assertGreaterThan(0, $tasks->whereNotIn('status', HousekeepingTask::OPEN_STATUSES)->count(), 'no turnover task was ever closed');

        $stale = [];
        foreach ($tasks->whereIn('status', HousekeepingTask::OPEN_STATUSES) as $task) {
            $room = Room::withoutGlobalScopes()->findOrFail($task->room_id);
            if ($room->housekeeping_status !== 'dirty') {
                $stale[] = "room {$room->room_number} is {$room->housekeeping_status} but still has an open task from {$task->business_date->toDateString()}";
            }
        }
        $this->assertSame([], $stale);
    }

    public function test_online_bookings_remember_their_rate_plan(): void
    {
        $this->seed(KalaDemoSeeder::class);

        $online = $this->reservations()->where('source', 'booking_engine')->pluck('id');
        $this->assertNotEmpty($online);
        $this->assertSame(0, ReservationRoom::withoutGlobalScopes()->whereIn('reservation_id', $online)->whereNull('rate_plan_id')->count());
    }

    public function test_the_demo_is_built_once_and_never_in_production(): void
    {
        $this->seed(KalaDemoSeeder::class);

        try {
            app(KalaDemoSeeder::class)->run();
            $this->fail('A second run must refuse instead of mixing demo data.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('migrate:fresh', $e->getMessage());
        }
        $this->assertSame(30, $this->reservations()->count());

        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        app(KalaDemoSeeder::class)->run();
    }
}
