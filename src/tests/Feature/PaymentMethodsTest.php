<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Support\FolioInvoiceData;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Besides cash and EDC, the hotel is paid by bank transfer and by OTAs or other third parties that
 * collect from the guest themselves. Each is recorded with a reference so it can be matched with the
 * bank statement or the OTA payout, and each has its own line in the finance report. A payment can
 * also be taken on the folio page while the guest is still in house.
 */
class PaymentMethodsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Pay', 'slug' => 'kala-pay-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Pay',
            'code' => 'KPM' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
            'night_audit_hour' => 2,
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'GDN', 'name' => 'Garden', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        $this->room = Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->type->id, 'room_number' => '101']);
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function as(string $role = 'owner'): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** A guest in house from 12-09 to 12-12 who owes 1,000,000 on the folio. */
    private function inHouse(): Reservation
    {
        $reservation = $this->asTenant(function (): Reservation {
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ketut', 'last_name' => 'Sari']),
                CarbonImmutable::parse('2026-12-09'),
                CarbonImmutable::parse('2026-12-12'),
                [['room_type_id' => $this->type->id, 'room_id' => $this->room->id]],
            );
            app(FolioService::class)->postAddonCharge(app(FolioService::class)->getOrCreatePrimaryFolio($reservation), 'Surf lesson', 1_000_000, '2026-12-09', false);

            return $reservation;
        });
        $reservation->forceFill(['status' => 'checked_in'])->save();

        return $reservation->fresh();
    }

    private function folioOf(Reservation $reservation): Folio
    {
        return Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->orderBy('id')->firstOrFail();
    }

    private function balanceOf(Folio $folio): int
    {
        return $this->asTenant(fn (): int => $folio->fresh()->balanceMinor());
    }

    /** @return list<FolioEntry> */
    private function payments(Folio $folio): array
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)
            ->where('amount_minor', '<', 0)->orderBy('id')->get()->all();
    }

    public function test_a_payment_can_be_taken_on_the_folio_page_while_the_guest_is_in_house(): void
    {
        $folio = $this->folioOf($this->inHouse());

        $this->as('finance')->post("/folios/{$folio->id}/payments", ['method' => 'edc', 'amount_minor' => 500_000])
            ->assertSessionHas('success')
            ->assertSessionMissing('error');

        $payments = $this->payments($folio);
        $this->assertCount(1, $payments);
        $this->assertSame('payment_edc', $payments[0]->entry_type);
        $this->assertSame(-500_000, (int) $payments[0]->amount_minor);
    }

    public function test_a_bank_transfer_needs_a_reference_and_is_reported_as_a_transfer(): void
    {
        $this->withoutVite();
        $folio = $this->folioOf($this->inHouse());

        $this->as('finance')->post("/folios/{$folio->id}/payments", ['method' => 'transfer', 'amount_minor' => 400_000])
            ->assertSessionHas('error');
        $this->assertCount(0, $this->payments($folio));

        $this->as('finance')->post("/folios/{$folio->id}/payments", ['method' => 'transfer', 'amount_minor' => 400_000, 'note' => 'BCA 8812'])
            ->assertSessionHas('success');

        $payments = $this->payments($folio);
        $this->assertCount(1, $payments);
        $this->assertSame('payment_transfer', $payments[0]->entry_type);
        $this->assertNull($payments[0]->cash_shift_id);
        $this->assertStringContainsString('BCA 8812', $payments[0]->description);
        $this->assertSame(600_000, $this->balanceOf($folio));

        $labels = array_column($this->asTenant(fn () => FolioInvoiceData::document($folio->fresh(), $this->property))['lines'], 'label');
        $this->assertContains('Pembayaran transfer bank / Bank transfer', $labels);

        $this->as('owner')->get('/reports/finance?from=2026-12-10&to=2026-12-10&method=transfer')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.totals.received.transfer', 400_000)
                ->where('report.totals.received.total', 400_000)
                ->has('transactions', 1)
                ->where('transactions.0.method', 'transfer')
                ->where('transactions.0.kind', 'payment')
                ->where('transactions.0.amount_minor', 400_000));
    }

    public function test_a_payment_collected_by_an_ota_has_its_own_line_in_the_finance_report(): void
    {
        $this->withoutVite();
        $folio = $this->folioOf($this->inHouse());

        $this->as('finance')->post("/folios/{$folio->id}/payments", ['method' => 'ota', 'amount_minor' => 1_000_000])
            ->assertSessionHas('error');

        $this->as('finance')->post("/folios/{$folio->id}/payments", ['method' => 'ota', 'amount_minor' => 1_000_000, 'note' => 'Agoda 99881'])
            ->assertSessionHas('success');

        $payments = $this->payments($folio);
        $this->assertCount(1, $payments);
        $this->assertSame('payment_ota', $payments[0]->entry_type);
        $this->assertSame(0, $this->balanceOf($folio));

        $this->as('owner')->get('/reports/finance?from=2026-12-10&to=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.totals.received.ota', 1_000_000)
                ->where('report.totals.received.transfer', 0)
                ->where('report.totals.received.edc', 0)
                ->where('transactions.0.method', 'ota'));

        $this->as('owner')->get('/reports/finance?from=2026-12-10&to=2026-12-10&method=ota')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('transactions', 1)->where('method', 'ota'));
    }

    public function test_check_out_takes_transfer_and_ota_payments_and_refuses_an_unknown_method(): void
    {
        $reservation = $this->inHouse();
        $folio = $this->folioOf($reservation);

        $this->as('front_desk')->post("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id, 'method' => 'transfer', 'amount_minor' => 300_000, 'note' => 'Mandiri 1200',
        ])->assertSessionHas('success');

        $this->as('front_desk')->post("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id, 'method' => 'ota', 'amount_minor' => 200_000,
        ])->assertSessionHasErrors('payment');

        $this->as('front_desk')->post("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id, 'method' => 'ota', 'amount_minor' => 200_000, 'note' => 'Booking.com 4411',
        ])->assertSessionHas('success');

        $this->as('front_desk')->post("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id, 'method' => 'bitcoin', 'amount_minor' => 100_000, 'note' => 'x',
        ])->assertSessionHasErrors('method');

        $this->assertSame(['payment_transfer', 'payment_ota'], array_map(fn (FolioEntry $e) => $e->entry_type, $this->payments($folio)));
        $this->assertSame(500_000, $this->balanceOf($folio));
    }
}
