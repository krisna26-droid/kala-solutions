<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\CashShift;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\GuestDocument;
use App\Models\HousekeepingTask;
use App\Models\Invoice;
use App\Models\MaintenanceTicket;
use App\Models\NightAuditRun;
use App\Models\PaymentTransaction;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\KalaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Go-live: the property was used for testing and demos; on the day the hotel starts using it, every
 * operational record of that property goes (stays, folios, payments, shifts, audits, tasks,
 * tickets, documents, guests who only stayed there) and the business date starts on the go-live
 * date. Its setup (rooms, rates, policies, taxes, staff, channels, gateways) stays as it is, and
 * other properties are never touched. Without --execute the command only reports.
 */
class GoLiveResetCommandTest extends TestCase
{
    use RefreshDatabase;

    private Property $demo;

    private Property $other;

    private Reservation $otherStay;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();
        Storage::fake('local');
        $this->travelTo('2026-12-21 00:30:00');

        $this->seed(KalaDemoSeeder::class);
        $this->demo = Property::withoutGlobalScopes()->where('code', KalaDemoSeeder::PROPERTY_CODE)->firstOrFail();

        // A second property of the same group, with a guest who also stayed at the demo property.
        $this->other = Property::create([
            'tenant_id' => $this->demo->tenant_id, 'name' => 'Kala Uluwatu', 'code' => 'KUL',
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-21',
        ]);
        $sharedGuest = Reservation::withoutGlobalScopes()->where('property_id', $this->demo->id)->firstOrFail()->primary_guest_id;
        $this->otherStay = app(TenantContext::class)->runAs(Tenant::query()->findOrFail($this->demo->tenant_id), function () use ($sharedGuest): Reservation {
            $type = RoomType::create([
                'tenant_id' => $this->demo->tenant_id, 'property_id' => $this->other->id, 'code' => 'STD',
                'name' => 'Standard', 'max_occupancy' => 2, 'base_rate_minor' => 700_000,
            ]);
            $room = Room::create(['tenant_id' => $this->demo->tenant_id, 'property_id' => $this->other->id, 'room_type_id' => $type->id, 'room_number' => 'U1']);
            app(\App\Services\Booking\InventoryHorizonService::class)->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 3);

            return app(ReservationBookingService::class)->createReservation(
                $this->other,
                Guest::withoutGlobalScopes()->findOrFail($sharedGuest),
                CarbonImmutable::parse('2027-01-05'),
                CarbonImmutable::parse('2027-01-07'),
                [['room_type_id' => $type->id, 'room_id' => $room->id]],
            );
        });

        // An identity document on file, so go-live must also remove the encrypted file.
        $guest = Guest::withoutGlobalScopes()->where('tenant_id', $this->demo->tenant_id)->whereKeyNot($sharedGuest)->firstOrFail();
        Storage::disk('local')->put('guest-docs/golive-test.bin', 'encrypted');
        app(TenantContext::class)->runAs(Tenant::query()->findOrFail($this->demo->tenant_id), fn () => GuestDocument::create([
            'tenant_id' => $this->demo->tenant_id, 'property_id' => $this->demo->id, 'guest_id' => $guest->id,
            'document_type' => 'PASSPORT', 'storage_disk' => 'local', 'storage_path' => 'guest-docs/golive-test.bin',
            'sha256_hash' => str_repeat('a', 64), 'expires_at' => now()->addDays(30),
        ]));
    }

    /** @return array<string, int> */
    private function demoCounts(): array
    {
        $id = $this->demo->id;

        return [
            'reservations' => Reservation::withoutGlobalScopes()->where('property_id', $id)->count(),
            'folios' => Folio::withoutGlobalScopes()->where('property_id', $id)->count(),
            'folio_entries' => FolioEntry::withoutGlobalScopes()->where('property_id', $id)->count(),
            'payments' => PaymentTransaction::withoutGlobalScopes()->where('property_id', $id)->count(),
            'night_audits' => NightAuditRun::withoutGlobalScopes()->where('property_id', $id)->count(),
            'housekeeping_tasks' => HousekeepingTask::withoutGlobalScopes()->where('property_id', $id)->count(),
            'room_nights' => RoomNight::withoutGlobalScopes()->where('property_id', $id)->count(),
            'documents' => GuestDocument::withoutGlobalScopes()->where('property_id', $id)->count(),
        ];
    }

    public function test_without_execute_it_only_reports_what_would_go(): void
    {
        $before = $this->demoCounts();
        $this->assertGreaterThan(0, $before['reservations']);
        $this->assertGreaterThan(0, $before['folio_entries']);
        $this->assertGreaterThan(0, $before['night_audits']);

        $this->artisan('pms:go-live', ['property' => 'KSV', '--business-date' => '2027-02-28'])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain("reservations: {$before['reservations']}")
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();

        $this->assertSame($before, $this->demoCounts());
        $this->assertSame('2026-12-21', $this->demo->fresh()->current_business_date->toDateString());
    }

    public function test_it_refuses_without_the_confirmations(): void
    {
        $before = $this->demoCounts();

        $this->artisan('pms:go-live', ['property' => 'KSV', '--business-date' => '2027-02-28', '--execute' => true, '--confirm' => 'KSV'])
            ->expectsOutputToContain('--backup-taken')
            ->assertFailed();
        $this->artisan('pms:go-live', ['property' => 'KSV', '--business-date' => '2027-02-28', '--execute' => true, '--backup-taken' => true, '--confirm' => 'KUL'])
            ->expectsOutputToContain('--confirm=KSV')
            ->assertFailed();
        $this->artisan('pms:go-live', ['property' => 'KSV', '--business-date' => '28-02-2027'])
            ->assertFailed();
        $this->artisan('pms:go-live', ['property' => 'NOPE', '--business-date' => '2027-02-28'])
            ->assertFailed();

        $this->assertSame($before, $this->demoCounts());
    }

    public function test_go_live_clears_the_operational_data_and_starts_on_the_go_live_date(): void
    {
        $setup = [
            'room_types' => RoomType::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'rooms' => Room::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'rate_plans' => RatePlan::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'policies' => BookingPolicy::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'users' => User::query()->count(),
        ];
        $sharedGuestId = (int) $this->otherStay->primary_guest_id;
        $demoReservationIds = Reservation::withoutGlobalScopes()->where('property_id', $this->demo->id)->pluck('id');
        $stayedHere = Reservation::withoutGlobalScopes()->whereIn('id', $demoReservationIds)->pluck('primary_guest_id')
            ->merge(\App\Models\ReservationGuest::withoutGlobalScopes()->whereIn('reservation_id', $demoReservationIds)->pluck('guest_id'))
            ->unique()->values();
        $this->assertTrue($stayedHere->contains($sharedGuestId));
        $promo = PromoCode::withoutGlobalScopes()->where('property_id', $this->demo->id)->first();
        $promo?->forceFill(['times_used' => 3])->save();

        $this->artisan('pms:go-live', [
            'property' => 'KSV', '--business-date' => '2027-02-28',
            '--execute' => true, '--backup-taken' => true, '--confirm' => 'KSV',
        ])->expectsOutputToContain('Go-live done')->assertSuccessful();

        // Every operational record of the property is gone.
        $this->assertSame(array_fill_keys(array_keys($this->demoCounts()), 0), $this->demoCounts());
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('property_id', $this->demo->id)->count());
        $this->assertSame(0, CashShift::withoutGlobalScopes()->where('property_id', $this->demo->id)->count());
        $this->assertSame(0, MaintenanceTicket::withoutGlobalScopes()->where('property_id', $this->demo->id)->count());
        $this->assertFalse(Storage::disk('local')->exists('guest-docs/golive-test.bin'));

        // Nothing is sold or blocked any more, every room is ready, promo use starts again.
        $this->assertSame(0, (int) RoomTypeDailyInventory::withoutGlobalScopes()->where('property_id', $this->demo->id)->sum('booked_count'));
        $this->assertSame(0, (int) RoomTypeDailyInventory::withoutGlobalScopes()->where('property_id', $this->demo->id)->sum('ooo_rooms'));
        $this->assertSame(['clean'], Room::withoutGlobalScopes()->where('property_id', $this->demo->id)->distinct()->pluck('housekeeping_status')->all());
        if ($promo !== null) {
            $this->assertSame(0, (int) $promo->fresh()->times_used);
        }
        $this->assertTrue(RoomTypeDailyInventory::withoutGlobalScopes()->where('property_id', $this->demo->id)->where('stay_date', '2027-08-31')->exists());

        // The business date starts on the go-live date.
        $this->assertSame('2027-02-28', $this->demo->fresh()->current_business_date->toDateString());

        // The setup stays.
        $this->assertSame($setup, [
            'room_types' => RoomType::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'rooms' => Room::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'rate_plans' => RatePlan::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'policies' => BookingPolicy::withoutGlobalScopes()->where('property_id', $this->demo->id)->count(),
            'users' => User::query()->count(),
        ]);

        // Guests who only stayed here are gone; a guest who also stays at another property stays.
        $this->assertSame([$sharedGuestId], Guest::withoutGlobalScopes()->whereIn('id', $stayedHere)->pluck('id')->map(fn ($id) => (int) $id)->all());

        // The other property is untouched.
        $this->assertSame('confirmed', $this->otherStay->fresh()->status);
        $this->assertSame(2, RoomNight::withoutGlobalScopes()->where('property_id', $this->other->id)->count());
        $this->assertSame('2026-12-21', $this->other->fresh()->current_business_date->toDateString());

        // The reset itself is on record.
        $audit = AuditLog::withoutGlobalScopes()->where('action', 'property.go_live')->sole();
        $this->assertSame('2027-02-28', $audit->metadata['business_date']);
        $this->assertGreaterThan(0, $audit->metadata['deleted']['reservations']);
    }
}
