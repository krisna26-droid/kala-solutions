<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BookingPolicy;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * A stay's total is what the guest pays: the locked nightly prices with the property's taxes and
 * service. Online bookings already stored it that way, but staff bookings and any change of dates
 * or rooms stored the room price alone, so the first-night fee and the deposit of the same stay
 * changed with how it was booked or edited. Every direct booking now keeps the total with taxes.
 */
class StayTotalWithTaxesTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'stay-total-token';

    private Tenant $tenant;

    private Property $property;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Totals Co', 'slug' => 'kala-totals-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Canggu',
            'code' => 'ST' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        $this->room = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $type->id,
            'room_number' => '101',
        ]);
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** Service 10% then PB1 10% on top: one night of 1,000,000 costs 1,210,000. */
    private function baliTaxes(bool $inclusive = false): void
    {
        TaxRule::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'code' => 'SVC', 'name' => 'Service', 'rate_bps' => 1000, 'calculation_order' => 1, 'is_inclusive' => $inclusive]);
        TaxRule::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'code' => 'PB1', 'name' => 'PB1', 'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true, 'is_inclusive' => $inclusive]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function policy(array $overrides = []): void
    {
        BookingPolicy::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'name' => 'Flexible 7 days',
            'description' => 'Free cancellation up to 7 days before arrival.',
            'free_cancellation_days' => 7,
            'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'first_night',
            'deposit_type' => 'none',
            'is_default' => true,
        ], $overrides));
    }

    private function book(string $checkIn = '2026-12-12', string $checkOut = '2026-12-14'): Reservation
    {
        return $this->asTenant(function () use ($checkIn, $checkOut): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ketut', 'last_name' => 'Total']);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [['room_type_id' => $this->room->room_type_id, 'room_id' => $this->room->id]],
            );
        });
    }

    private function asOwner(string $uri, array $payload)
    {
        $owner = new User;
        $owner->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($owner, 'owner');

        return $this->actingAs($owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function storedTotal(Reservation $reservation): int
    {
        return (int) Reservation::withoutGlobalScopes()->whereKey($reservation->id)->value('estimated_total_minor');
    }

    public function test_a_staff_booking_records_its_total_with_taxes(): void
    {
        $this->baliTaxes();

        $this->assertSame(2_420_000, $this->storedTotal($this->book()));
    }

    public function test_changing_dates_keeps_taxes_in_the_total(): void
    {
        $this->baliTaxes();
        $reservation = $this->book();

        $this->asOwner("/reservations/{$reservation->id}/dates", ['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-15'])
            ->assertSessionHasNoErrors();

        $this->assertSame(3_630_000, $this->storedTotal($reservation));
    }

    public function test_extending_a_room_adds_the_night_with_taxes(): void
    {
        $this->baliTaxes();
        $reservation = $this->book();

        $this->asTenant(fn () => app(ReservationBookingService::class)->extendStay(
            $reservation->reservationRooms()->firstOrFail(),
            CarbonImmutable::parse('2026-12-15'),
        ));

        $this->assertSame(3_630_000, $this->storedTotal($reservation));
    }

    public function test_the_first_night_fee_includes_taxes(): void
    {
        $this->baliTaxes();
        $this->policy();
        $reservation = $this->book();

        $this->asOwner("/reservations/{$reservation->id}/cancel", ['reason' => 'Guest changed plans'])
            ->assertSessionHasNoErrors();

        $folioIds = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');
        $this->assertSame(1_210_000, (int) FolioEntry::withoutGlobalScopes()->whereIn('folio_id', $folioIds)->sum('amount_minor'));
    }

    public function test_the_deposit_is_taken_on_the_total_with_taxes(): void
    {
        $this->baliTaxes();
        $this->policy(['deposit_type' => 'percent', 'deposit_percent' => 50]);
        $reservation = $this->book();

        $this->assertSame(1_210_000, app(BookingPolicyService::class)->depositDueFor(
            Reservation::withoutGlobalScopes()->findOrFail($reservation->id),
        ));
    }

    public function test_nett_prices_are_not_taxed_again(): void
    {
        $this->baliTaxes(inclusive: true);

        $this->assertSame(2_000_000, $this->storedTotal($this->book()));
    }
}
