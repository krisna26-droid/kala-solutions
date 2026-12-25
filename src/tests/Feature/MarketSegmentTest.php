<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\MarketSegment;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Market segments: why a guest stays (leisure, corporate, group, government, ...), kept apart from the
 * booking source (how the booking arrived). Rate managers keep the list per property; staff set a
 * segment on a reservation; the production report splits business by segment as well as by source.
 */
class MarketSegmentTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    /** @var array<string, Room> */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Segment', 'slug' => 'kala-seg-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty($this->tenant, 'Kala SEG');
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 3, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['G1', 'G2', 'G3'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->type->id, 'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function makeProperty(Tenant $tenant, string $name): Property
    {
        return Property::create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'code' => 'SEG-' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function asTenant(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(TenantContext::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function signedIn(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function segment(string $code, string $name, bool $active = true, ?Property $property = null): MarketSegment
    {
        $property ??= $this->property;

        return $this->asTenant(fn () => MarketSegment::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $code,
            'name' => $name,
            'is_active' => $active,
        ]), Tenant::find($property->tenant_id));
    }

    /** @param array<string, int> $rates */
    private function book(string $room, string $in, string $out, string $source, array $rates, ?MarketSegment $segment = null): Reservation
    {
        $reservation = $this->asTenant(function () use ($room, $in, $out, $source, $rates): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Tamu', 'last_name' => Str::random(5)]);

            return app(ReservationBookingService::class)->createReservation(
                $this->property, $guest, CarbonImmutable::parse($in), CarbonImmutable::parse($out),
                [['room_type_id' => $this->type->id, 'room_id' => $this->rooms[$room]->id, 'nightly_rates' => $rates]], $source, null, false,
            );
        });

        if ($segment !== null) {
            $reservation->forceFill(['market_segment_id' => $segment->id])->save();
        }

        return $reservation->fresh();
    }

    private function lastAudit(string $action): ?AuditLog
    {
        return AuditLog::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('action', $action)->latest('id')->first();
    }

    public function test_rate_managers_keep_the_segment_list_and_codes_are_unique_per_property(): void
    {
        $this->signedIn('manager')->post('/segments', ['code' => ' corp ', 'name' => 'Corporate'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $segment = MarketSegment::withoutGlobalScopes()->where('property_id', $this->property->id)->sole();
        $this->assertSame('CORP', $segment->code);
        $this->assertSame('Corporate', $segment->name);
        $this->assertTrue($segment->is_active);
        // assertEquals: the JSON column does not keep key order.
        $this->assertEquals(['code' => 'CORP', 'before' => [], 'after' => ['name' => 'Corporate']], $this->lastAudit('market_segment.created')->metadata);

        $this->signedIn('manager')->post('/segments', ['code' => 'CORP', 'name' => 'Corporate again'])
            ->assertSessionHasErrors(['code' => 'This segment code is already used at this property.']);
        $this->signedIn('manager')->post('/segments', ['code' => 'NO SPACES', 'name' => 'Bad'])->assertSessionHasErrors('code');

        // Another property of the same tenant may reuse the code.
        $other = $this->makeProperty($this->tenant, 'Kala SEG 2');
        $this->segment('CORP', 'Corporate', true, $other);
        $this->assertSame(2, MarketSegment::withoutGlobalScopes()->where('code', 'CORP')->count());

        $this->signedIn('front_desk')->get('/segments')->assertForbidden();
        $this->signedIn('front_desk')->post('/segments', ['code' => 'GOV', 'name' => 'Government'])->assertForbidden();
        $this->signedIn('housekeeping')->get('/segments')->assertForbidden();
    }

    public function test_the_list_shows_this_property_only_with_usage_and_names_can_change_and_segments_switch_off(): void
    {
        $leisure = $this->segment('LEIS', 'Leisure');
        $this->segment('OLD', 'Old segment', false);
        $this->segment('ELSE', 'Other property', true, $this->makeProperty($this->tenant, 'Kala SEG 2'));
        $this->book('G1', '2026-12-12', '2026-12-14', 'direct', ['2026-12-12' => 1_000_000, '2026-12-13' => 1_000_000], $leisure);

        $this->withoutVite();
        $this->signedIn('finance')->get('/segments')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Segments/Index')
                ->has('segments', 2)
                ->where('segments.0.code', 'LEIS')
                ->where('segments.0.name', 'Leisure')
                ->where('segments.0.is_active', true)
                ->where('segments.0.reservations', 1)
                ->where('segments.1.code', 'OLD')
                ->where('segments.1.is_active', false)
                ->where('segments.1.reservations', 0));

        $this->signedIn('manager')->post("/segments/{$leisure->id}", ['name' => 'Leisure / FIT', 'code' => 'HACK'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Leisure / FIT', $leisure->fresh()->name);
        $this->assertSame('LEIS', $leisure->fresh()->code);
        $this->assertSame(['name' => 'Leisure'], $this->lastAudit('market_segment.updated')->metadata['before']);

        $this->signedIn('manager')->post("/segments/{$leisure->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse($leisure->fresh()->is_active);
        $this->assertNotNull($this->lastAudit('market_segment.deactivated'));
        // The reservation keeps its segment when the segment is switched off.
        $this->assertSame($leisure->id, (int) Reservation::withoutGlobalScopes()->sole()->market_segment_id);

        $this->signedIn('manager')->post("/segments/{$leisure->id}/toggle")->assertSessionHasNoErrors();
        $this->assertTrue($leisure->fresh()->is_active);

        $elsewhere = MarketSegment::withoutGlobalScopes()->where('code', 'ELSE')->sole();
        $this->signedIn('manager')->post("/segments/{$elsewhere->id}", ['name' => 'Hijack'])->assertNotFound();
        $this->signedIn('manager')->post("/segments/{$elsewhere->id}/toggle")->assertNotFound();
    }

    public function test_staff_set_a_segment_when_booking_and_only_active_segments_of_this_property_count(): void
    {
        $group = $this->segment('GRP', 'Group');
        $retired = $this->segment('RET', 'Retired', false);
        $elsewhere = $this->segment('ELSE', 'Other property', true, $this->makeProperty($this->tenant, 'Kala SEG 2'));

        $this->withoutVite();
        $this->signedIn('front_desk')->get('/reservations')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('segmentOptions', 1)
                ->where('segmentOptions.0.id', $group->id)
                ->where('segmentOptions.0.code', 'GRP')
                ->where('segmentOptions.0.name', 'Group'));

        $payload = [
            'first_name' => 'Wayan', 'last_name' => 'Group', 'room_id' => $this->rooms['G1']->id,
            'check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-13',
        ];

        foreach ([$retired, $elsewhere] as $bad) {
            $this->signedIn('front_desk')->post('/reservations', $payload + ['market_segment_id' => $bad->id])
                ->assertSessionHasErrors('market_segment_id');
        }
        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());

        $this->signedIn('front_desk')->post('/reservations', $payload + ['market_segment_id' => $group->id])->assertSessionHasNoErrors();
        $this->assertSame($group->id, (int) Reservation::withoutGlobalScopes()->sole()->market_segment_id);

        // Older forms send no segment: the reservation simply has none.
        $this->signedIn('front_desk')->post('/reservations', ['room_id' => $this->rooms['G2']->id] + $payload)->assertSessionHasNoErrors();
        $this->assertNull(Reservation::withoutGlobalScopes()->latest('id')->first()->market_segment_id);
    }

    public function test_staff_change_the_segment_in_the_details_and_the_change_is_audited_by_code(): void
    {
        $leisure = $this->segment('LEIS', 'Leisure');
        $corporate = $this->segment('CORP', 'Corporate');
        $retired = $this->segment('RET', 'Retired', false);
        $reservation = $this->book('G1', '2026-12-12', '2026-12-14', 'direct', ['2026-12-12' => 1_000_000, '2026-12-13' => 1_000_000], $leisure);
        $details = ['adults' => 2, 'children' => 0, 'source' => 'direct'];

        $this->withoutVite();
        $this->signedIn('front_desk')->get("/reservations/{$reservation->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('reservation.market_segment.id', $leisure->id)
                ->where('reservation.market_segment.code', 'LEIS')
                ->where('reservation.market_segment.name', 'Leisure')
                ->has('segment_options', 2));

        $this->signedIn('front_desk')->post("/reservations/{$reservation->id}/details", $details + ['market_segment_id' => $corporate->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($corporate->id, (int) $reservation->fresh()->market_segment_id);
        $changes = AuditLog::withoutGlobalScopes()->where('action', 'reservation.details_updated')->latest('id')->first()->metadata['changes'];
        $this->assertEquals(['market_segment' => ['from' => 'LEIS', 'to' => 'CORP']], $changes);

        // A form that does not send the segment leaves it alone.
        $this->signedIn('front_desk')->post("/reservations/{$reservation->id}/details", ['notes' => 'VIP'] + $details)->assertSessionHasNoErrors();
        $this->assertSame($corporate->id, (int) $reservation->fresh()->market_segment_id);

        // A switched-off segment cannot be picked anew, but the current one stays valid after it is switched off.
        $this->signedIn('front_desk')->post("/reservations/{$reservation->id}/details", $details + ['market_segment_id' => $retired->id])
            ->assertSessionHasErrors('market_segment_id');
        $corporate->forceFill(['is_active' => false])->save();
        $this->signedIn('front_desk')->post("/reservations/{$reservation->id}/details", $details + ['market_segment_id' => $corporate->id, 'notes' => 'Still corporate'])
            ->assertSessionHasNoErrors();
        $this->assertSame($corporate->id, (int) $reservation->fresh()->market_segment_id);

        // Clearing it is allowed.
        $this->signedIn('front_desk')->post("/reservations/{$reservation->id}/details", $details + ['market_segment_id' => null, 'notes' => 'Still corporate'])
            ->assertSessionHasNoErrors();
        $this->assertNull($reservation->fresh()->market_segment_id);
        $changes = AuditLog::withoutGlobalScopes()->where('action', 'reservation.details_updated')->latest('id')->first()->metadata['changes'];
        $this->assertSame(['market_segment'], array_keys($changes));
        $this->assertSame('CORP', $changes['market_segment']['from']);
        $this->assertNull($changes['market_segment']['to']);
    }

    public function test_the_production_report_also_splits_business_by_segment_and_exports_it(): void
    {
        $leisure = $this->segment('LEIS', 'Leisure');
        $corporate = $this->segment('CORP', 'Corporate');
        // Leisure: three nights. Corporate: one night. No segment: two nights.
        $this->book('G1', '2026-12-12', '2026-12-15', 'direct', ['2026-12-12' => 1_000_000, '2026-12-13' => 1_000_000, '2026-12-14' => 1_000_000], $leisure);
        $this->book('G2', '2026-12-12', '2026-12-13', 'phone', ['2026-12-12' => 1_200_000], $corporate);
        $this->book('G3', '2026-12-20', '2026-12-22', 'ota', ['2026-12-20' => 1_500_000, '2026-12-21' => 1_500_000]);

        $this->withoutVite();
        $this->signedIn('manager')->get('/reports/sources?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Sources')
                ->has('report.sources', 3)
                ->has('report.segments', 3)
                ->where('report.segments.0.segment', 'LEIS')
                ->where('report.segments.0.segment_name', 'Leisure')
                ->where('report.segments.0.reservations', 1)
                ->where('report.segments.0.room_nights', 3)
                ->where('report.segments.0.room_revenue_minor', 3_000_000)
                ->where('report.segments.0.share_pct', 50)
                ->where('report.segments.1.segment', null)
                ->where('report.segments.1.segment_name', null)
                ->where('report.segments.1.room_nights', 2)
                ->where('report.segments.1.room_revenue_minor', 3_000_000)
                ->where('report.segments.2.segment', 'CORP')
                ->where('report.segments.2.room_nights', 1)
                ->where('report.segments.2.adr_minor', 1_200_000)
                ->where('report.totals.room_nights', 6));

        $response = $this->signedIn('finance')->get('/reports/sources/export?from=2026-12-01&to=2026-12-31&by=segment')->assertOk();
        $this->assertStringContainsString('segments-', (string) $response->headers->get('Content-Disposition'));
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $response->streamedContent()))));
        $this->assertCount(5, $rows); // header, three segments, total
        $this->assertSame('Segment', $rows[0][0]);
        $this->assertSame(['LEIS', 'Leisure', '1', '3', '3000000'], array_slice($rows[1], 0, 5));
        $this->assertSame(['(none)', '', '1', '2', '3000000'], array_slice($rows[2], 0, 5));
        $this->assertSame(['TOTAL', '', '3', '6', '7200000'], array_slice($rows[4], 0, 5));

        // The source export is unchanged.
        $sources = $this->signedIn('finance')->get('/reports/sources/export?from=2026-12-01&to=2026-12-31')->assertOk();
        $this->assertSame('Source', str_getcsv(explode("\n", $sources->streamedContent())[0])[0]);
    }
}
