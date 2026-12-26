<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Finance\FinanceReportService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Moving from Cloudbeds: the owner uploads the reservations export (CSV) and checks what will
 * happen to each row before anything is written. Upcoming confirmed bookings are imported with
 * their guest, rooms, price and the money already paid in Cloudbeds; the rest is skipped with a
 * reason. Importing the same file again does not book anything twice.
 */
class ReservationImportTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    /** The default columns of the Cloudbeds export plus room numbers, accommodation total and notes. */
    private const HEADER = 'Name,Email,Phone Number,Reservation Number,Date Booked,Check-in Date,Check-out Date,Number of Nights,Adults,Children,Status,Room Type,Room Number/Name,Accommodation Total,Grand Total,Amount Paid,Balance Due,Source,Special Requests';

    private Tenant $tenant;

    private Property $property;

    private RoomType $standard;

    private RoomType $dorm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Import', 'slug' => 'kala-import-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Surf Camp',
            'code' => 'KSC' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-26',
        ]);
        $this->standard = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'STD', 'name' => 'Standard Room', 'max_occupancy' => 2, 'base_rate_minor' => 800_000,
        ]);
        $this->dorm = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DRM6F', 'name' => '6-Bed Deluxe Dorm (Female Only)', 'max_occupancy' => 1, 'base_rate_minor' => 250_000,
        ]);
        foreach (['34', '35'] as $number) {
            Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->standard->id, 'room_number' => $number]);
        }
        foreach (['33A', '33B', '33C'] as $bed) {
            Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->dorm->id, 'room_number' => $bed]);
        }
        app(TenantContext::class)->runAs($this->tenant, function (): void {
            foreach ([$this->standard, $this->dorm] as $type) {
                app(InventoryHorizonService::class)->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 3);
            }
        });
    }

    private function owner(): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'owner');

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** @param list<string> $lines */
    private function csv(array $lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('reservations.csv', "\u{FEFF}" . self::HEADER . "\n" . implode("\n", $lines) . "\n");
    }

    /** @return list<string> */
    private function sample(): array
    {
        return [
            // Upcoming, one standard room 34, 3 nights, partly paid.
            'Alexander Frazis,alex@example.com,+61400000001,2214207272521,20/12/2026,28/12/2026,31/12/2026,3,2,0,Confirmed,Standard Room,34,"Rp2.400.000,00","Rp2.904.000,00","Rp500.000,00","Rp2.404.000,00",Booking.com (Channel Collect Booking),Late arrival',
            // Upcoming, two dorm beds in one booking.
            'Hanna Jansson,hanna@example.com,,3230094262394,25/12/2026,06/01/2027,08/01/2027,2,2,0,Confirmed,"6-Bed Deluxe Dorm (Female Only), 6-Bed Deluxe Dorm (Female Only)","33A, 33B","Rp1.000.000,00","Rp1.210.000,00","Rp0,00","Rp1.210.000,00",Website/Booking Engine,',
            // Cancelled in Cloudbeds.
            'April Imut,april@example.com,,3971346163318,25/12/2026,29/12/2026,02/01/2027,4,1,0,Canceled,Standard Room,N/A,"Rp0,00","Rp0,00","Rp0,00","Rp0,00",Website/Booking Engine,',
            // Already in house on the go-live date.
            'Majed Najrani,majed@example.com,,3141699946445,25/12/2026,25/12/2026,30/12/2026,5,2,0,In-House,Standard Room,35,"Rp4.000.000,00","Rp4.840.000,00","Rp4.840.000,00","Rp0,00",Walk-In,',
            // A room type this property does not have.
            'Karla Ramos,karla@example.com,,1763750813892,24/12/2026,02/01/2027,04/01/2027,2,1,0,Confirmed,4-Bed Deluxe Dorm (Mixed),2A,"Rp500.000,00","Rp605.000,00","Rp0,00","Rp605.000,00",Phone,',
        ];
    }

    public function test_the_owner_sees_what_each_row_will_do_before_anything_is_written(): void
    {
        $this->withoutVite();
        $this->owner()->post('/settings/import/reservations/preview', [
            'file' => $this->csv($this->sample()),
            'date_format' => 'd/m/Y',
            'price_mode' => 'accommodation',
        ])->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Settings/ImportReservations')
                ->where('preview.mapping.reservation_number', 'Reservation Number')
                ->where('preview.mapping.name', 'Name')
                ->where('preview.mapping.check_in', 'Check-in Date')
                ->where('preview.mapping.room_type', 'Room Type')
                ->where('preview.mapping.room_number', 'Room Number/Name')
                ->where('preview.mapping.accommodation_total', 'Accommodation Total')
                ->where('preview.mapping.amount_paid', 'Amount Paid')
                ->where('preview.room_types.Standard Room', $this->standard->id)
                ->where('preview.room_types.6-Bed Deluxe Dorm (Female Only)', $this->dorm->id)
                ->where('preview.room_types.4-Bed Deluxe Dorm (Mixed)', null)
                ->where('preview.counts', ['import' => 2, 'skip' => 2, 'error' => 1])
                ->where('preview.rows.0.action', 'import')
                ->where('preview.rows.0.reference', '2214207272521')
                ->where('preview.rows.0.guest', 'Alexander Frazis')
                ->where('preview.rows.0.check_in', '2026-12-28')
                ->where('preview.rows.0.rooms', 'Standard Room 34')
                ->where('preview.rows.0.room_total_minor', 2_400_000)
                ->where('preview.rows.0.paid_minor', 500_000)
                ->where('preview.rows.1.rooms', '6-Bed Deluxe Dorm (Female Only) 33A, 6-Bed Deluxe Dorm (Female Only) 33B')
                ->where('preview.rows.2.action', 'skip')
                ->where('preview.rows.2.reason', 'Cancelled in Cloudbeds.')
                ->where('preview.rows.3.action', 'skip')
                ->where('preview.rows.3.reason', 'The guest arrived before the business date (2026-12-26): add an in-house guest at the desk.')
                ->where('preview.rows.4.action', 'error')
                ->where('preview.rows.4.reason', 'Room type "4-Bed Deluxe Dorm (Mixed)" is not set up here: pick one or add it first.'));

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
        $this->assertSame(0, Guest::withoutGlobalScopes()->count());
    }

    public function test_upcoming_bookings_are_imported_with_guest_rooms_price_and_money_paid(): void
    {
        // A returning guest keeps one profile.
        $returning = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Hanna', 'last_name' => 'Jansson', 'email' => 'HANNA@example.com']);

        $this->owner()->post('/settings/import/reservations', [
            'file' => $this->csv($this->sample()),
            'date_format' => 'd/m/Y',
            'price_mode' => 'accommodation',
            'room_types' => ['4-Bed Deluxe Dorm (Mixed)' => ''],
        ])->assertRedirect('/settings/import/reservations')
            ->assertSessionHas('import_result', ['imported' => 2, 'skipped' => 2, 'failed' => 1]);

        $frazis = Reservation::withoutGlobalScopes()->where('import_reference', '2214207272521')->sole();
        $this->assertSame('confirmed', $frazis->status);
        $this->assertSame('booking_com', $frazis->source);
        $this->assertSame(['2026-12-28', '2026-12-31'], [$frazis->check_in_date->toDateString(), $frazis->check_out_date->toDateString()]);
        $this->assertSame([2, 0], [(int) $frazis->adults, (int) $frazis->children]);
        $this->assertStringContainsString('Cloudbeds 2214207272521', (string) $frazis->notes);
        $this->assertStringContainsString('Booking.com (Channel Collect Booking)', (string) $frazis->notes);
        $this->assertStringContainsString('Late arrival', (string) $frazis->notes);

        $guest = Guest::withoutGlobalScopes()->find($frazis->primary_guest_id);
        $this->assertSame(['Alexander', 'Frazis', 'alex@example.com', '+61400000001'], [$guest->first_name, $guest->last_name, $guest->email, $guest->phone]);

        $stay = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $frazis->id)->sole();
        $this->assertSame('34', Room::withoutGlobalScopes()->find($stay->room_id)->room_number);
        // 2,400,000 over three nights, kept as the locked nightly price.
        $this->assertSame([800_000, 800_000, 800_000], \DB::table('reservation_room_rates')->where('reservation_room_id', $stay->id)->orderBy('stay_date')->pluck('rate_minor')->map(fn ($v) => (int) $v)->all());

        // What was paid in Cloudbeds is on the folio, so the desk only collects the rest.
        $paid = FolioEntry::withoutGlobalScopes()->where('entry_type', 'payment_prior')->sole();
        $this->assertSame(-500_000, (int) $paid->amount_minor);
        $this->assertSame(500_000, ReservationTotals::for($frazis)['paid_minor']);
        // ...but it was received in Cloudbeds, not here: finance reports leave it out.
        $this->assertSame([], app(FinanceReportService::class)->transactions($this->property, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-01-31')));

        $jansson = Reservation::withoutGlobalScopes()->where('import_reference', '3230094262394')->sole();
        $this->assertSame($returning->id, (int) $jansson->primary_guest_id);
        $this->assertSame('booking_engine', $jansson->source);
        $beds = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $jansson->id)->get()
            ->map(fn (ReservationRoom $room) => Room::withoutGlobalScopes()->find($room->room_id)->room_number)->sort()->values()->all();
        $this->assertSame(['33A', '33B'], $beds);
        $this->assertSame(0, FolioEntry::withoutGlobalScopes()->where('entry_type', 'payment_prior')->whereIn('folio_id', \DB::table('folios')->where('reservation_id', $jansson->id)->pluck('id'))->count());

        $this->assertSame(2, Reservation::withoutGlobalScopes()->count());
        $audit = AuditLog::withoutGlobalScopes()->where('action', 'property.reservations_imported')->sole();
        $this->assertSame(2, $audit->metadata['imported']);

        // The same file again books nothing twice.
        $this->owner()->post('/settings/import/reservations', [
            'file' => $this->csv($this->sample()),
            'date_format' => 'd/m/Y',
            'price_mode' => 'accommodation',
        ])->assertSessionHas('import_result', ['imported' => 0, 'skipped' => 4, 'failed' => 1]);
        $this->assertSame(2, Reservation::withoutGlobalScopes()->count());
        $this->assertSame(1, FolioEntry::withoutGlobalScopes()->where('entry_type', 'payment_prior')->count());
    }

    public function test_an_unknown_room_type_can_be_matched_by_hand_and_rooms_taken_are_left_open(): void
    {
        // Bed 33A is already taken on those nights here.
        app(TenantContext::class)->runAs($this->tenant, fn () => app(\App\Services\Booking\ReservationBookingService::class)->createReservation(
            $this->property,
            Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Walk', 'last_name' => 'In']),
            CarbonImmutable::parse('2027-01-02'),
            CarbonImmutable::parse('2027-01-05'),
            [['room_type_id' => $this->dorm->id, 'room_id' => Room::withoutGlobalScopes()->where('room_number', '33A')->value('id')]],
        ));

        $this->owner()->post('/settings/import/reservations', [
            'file' => $this->csv([
                'Karla Ramos,karla@example.com,,1763750813892,24/12/2026,02/01/2027,04/01/2027,2,1,0,Confirmed,4-Bed Deluxe Dorm (Mixed),33A,"Rp500.000,00","Rp605.000,00","Rp0,00","Rp605.000,00",Phone,',
            ]),
            'date_format' => 'd/m/Y',
            'price_mode' => 'accommodation',
            'room_types' => ['4-Bed Deluxe Dorm (Mixed)' => $this->dorm->id],
        ])->assertSessionHas('import_result', ['imported' => 1, 'skipped' => 0, 'failed' => 0]);

        $ramos = Reservation::withoutGlobalScopes()->where('import_reference', '1763750813892')->sole();
        $stay = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $ramos->id)->sole();
        $this->assertSame($this->dorm->id, (int) $stay->room_type_id);
        $this->assertNull($stay->room_id);
        $this->assertSame('phone', $ramos->source);
        $this->assertStringContainsString('33A', (string) $ramos->notes);
    }

    public function test_grand_totals_are_taken_as_prices_with_taxes(): void
    {
        foreach ([['SVC', 'service_charge', 1, false], ['PB1', 'tax', 2, true]] as [$code, $kind, $order, $compound]) {
            TaxRule::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'code' => $code, 'name' => $code, 'kind' => $kind, 'rate_bps' => 1000, 'calculation_order' => $order, 'is_compound' => $compound,
            ]);
        }

        $this->owner()->post('/settings/import/reservations', [
            'file' => $this->csv([
                'Alexander Frazis,alex@example.com,,2214207272521,20/12/2026,28/12/2026,31/12/2026,3,2,0,Confirmed,Standard Room,34,,"Rp2.904.000,00","Rp0,00","Rp2.904.000,00",Phone,',
            ]),
            'date_format' => 'd/m/Y',
            'price_mode' => 'grand_total',
        ])->assertSessionHas('import_result', ['imported' => 1, 'skipped' => 0, 'failed' => 0]);

        $reservation = Reservation::withoutGlobalScopes()->sole();
        $stay = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->sole();
        // 2,904,000 with service 10% and PB1 10% on top is 2,400,000 of room price.
        $this->assertSame(2_400_000, (int) \DB::table('reservation_room_rates')->where('reservation_room_id', $stay->id)->sum('rate_minor'));
        $this->assertSame(2_904_000, (int) $reservation->estimated_total_minor);
    }

    public function test_only_the_owner_imports_and_bad_files_are_refused(): void
    {
        $manager = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'manager');
        $this->actingAs($manager)->withSession(['active_property_id' => $this->property->id])
            ->get('/settings/import/reservations')->assertForbidden();

        // Refreshing the preview page (a GET on the preview address) goes back to the form.
        $this->owner()->get('/settings/import/reservations/preview')->assertRedirect('/settings/import/reservations');

        $this->withoutVite();
        $this->owner()->get('/settings/import/reservations')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/ImportReservations')->where('preview', null));

        $this->owner()->post('/settings/import/reservations/preview', [
            'file' => UploadedFile::fake()->create('rooms.pdf', 10, 'application/pdf'),
            'date_format' => 'd/m/Y', 'price_mode' => 'accommodation',
        ])->assertSessionHasErrors('file');

        $this->owner()->post('/settings/import/reservations/preview', [
            'file' => UploadedFile::fake()->createWithContent('reservations.csv', "Guest,Arrival\nA,B\n"),
            'date_format' => 'd/m/Y', 'price_mode' => 'accommodation',
        ])->assertSessionHasErrors(['file' => 'The file has no Reservation Number, Check-in Date, Check-out Date or Room Type column.']);

        $this->owner()->post('/settings/import/reservations/preview', [
            'file' => $this->csv($this->sample()), 'date_format' => 'Y/d/m', 'price_mode' => 'free',
        ])->assertSessionHasErrors(['date_format', 'price_mode']);
    }
}
