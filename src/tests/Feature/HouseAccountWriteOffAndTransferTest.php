<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\HouseAccount;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * What a house account like Complimentary holds is never paid: finance writes the balance off with
 * a reason, and the finance report shows write-offs apart from revenue and money received. A
 * guest's charge can be moved onto an open house account (a drink on the house), and it moves with
 * its service charge and tax so the guest is not left paying tax on it.
 */
class HouseAccountWriteOffAndTransferTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private CatalogItem $beer;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Comp', 'slug' => 'kala-comp-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Comp',
            'code' => 'KCO' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
            'night_audit_hour' => 2,
        ]);
        TaxRule::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'SVC', 'name' => 'Service', 'kind' => 'service_charge', 'rate_bps' => 1000, 'calculation_order' => 1, 'is_compound' => false,
        ]);
        TaxRule::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'PB1', 'name' => 'PB1', 'kind' => 'tax', 'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true,
        ]);
        $this->beer = CatalogItem::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'BEER', 'name' => 'Beer', 'category' => 'food_beverage', 'price_minor' => 100_000, 'apply_taxes' => true,
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function as(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function account(string $name = 'Complimentary'): HouseAccount
    {
        $this->as('finance')->post('/house-accounts', ['name' => $name])->assertSessionHasNoErrors();

        return HouseAccount::withoutGlobalScopes()->where('name', $name)->where('status', 'open')->firstOrFail();
    }

    private function folioOf(HouseAccount $account): Folio
    {
        return Folio::withoutGlobalScopes()->where('house_account_id', $account->id)->firstOrFail();
    }

    private function balanceOf(Folio $folio): int
    {
        return $this->asTenant(fn (): int => $folio->fresh()->balanceMinor());
    }

    /** A guest in house with one beer (100,000 + 10% service + 10% tax on both = 121,000) on the folio. */
    private function guestWithBeer(): Folio
    {
        return $this->asTenant(function (): Folio {
            $type = RoomType::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'code' => 'GDN', 'name' => 'Garden', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
            ]);
            $room = Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $type->id, 'room_number' => '101']);
            app(InventoryHorizonService::class)->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => 'Tamu']),
                CarbonImmutable::parse('2026-12-09'),
                CarbonImmutable::parse('2026-12-12'),
                [['room_type_id' => $type->id, 'room_id' => $room->id]],
            );
            $reservation->forceFill(['status' => 'checked_in'])->save();
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            app(FolioService::class)->sellCatalogItem($folio, $this->beer, 1, '2026-12-10');

            return $folio;
        });
    }

    private function beerLine(Folio $folio): FolioEntry
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'addon')->firstOrFail();
    }

    public function test_finance_writes_off_a_complimentary_balance_with_a_reason(): void
    {
        $this->withoutVite();
        $account = $this->account();
        $folio = $this->folioOf($account);
        $this->as('front_desk')->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $this->beer->id, 'quantity' => 2])->assertSessionHas('success');
        $this->assertSame(242_000, $this->balanceOf($folio));

        $this->as('finance')->post("/house-accounts/{$account->id}/write-off", ['amount_minor' => 242_000])->assertSessionHasErrors('reason');
        $this->as('finance')->post("/house-accounts/{$account->id}/write-off", ['amount_minor' => 242_001, 'reason' => 'Welcome drinks'])->assertSessionHasErrors('amount_minor');
        $this->as('front_desk')->post("/house-accounts/{$account->id}/write-off", ['amount_minor' => 242_000, 'reason' => 'Welcome drinks'])->assertForbidden();
        $this->assertSame(242_000, $this->balanceOf($folio));

        $this->as('finance')->post("/house-accounts/{$account->id}/write-off", ['amount_minor' => 242_000, 'reason' => 'Welcome drinks'])
            ->assertSessionHas('success');

        $writeOff = FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'write_off')->firstOrFail();
        $this->assertSame(-242_000, (int) $writeOff->amount_minor);
        $this->assertSame('Welcome drinks', $writeOff->reason);
        $this->assertSame(0, $this->balanceOf($folio));
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'folio.written_off')->exists());

        // Revenue stays as sold; the write-off is its own line and is not money received.
        $this->as('owner')->get('/reports/finance?from=2026-12-10&to=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.totals.revenue.addon', 200_000)
                ->where('report.totals.revenue.total', 242_000)
                ->where('report.totals.write_offs', 242_000)
                ->where('report.totals.received.total', 0)
                ->has('transactions', 0));

        // A settled account can then be closed.
        $this->as('finance')->post("/house-accounts/{$account->id}/close")->assertSessionHas('success');
    }

    public function test_only_house_accounts_are_written_off_and_a_reversal_undoes_it(): void
    {
        $this->withoutVite();
        $account = $this->account();
        $folio = $this->folioOf($account);
        $this->as('front_desk')->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $this->beer->id, 'quantity' => 1]);
        $this->as('finance')->post("/house-accounts/{$account->id}/write-off", ['amount_minor' => 121_000, 'reason' => 'Staff drink']);
        $writeOff = FolioEntry::withoutGlobalScopes()->where('entry_type', 'write_off')->firstOrFail();

        $this->as('finance')->post("/folio-entries/{$writeOff->id}/reverse", ['reason' => 'Written off by mistake'])->assertSessionHas('success');
        $this->assertSame(121_000, $this->balanceOf($folio));
        $this->as('owner')->get('/reports/finance?from=2026-12-10&to=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('report.totals.write_offs', 0));

        // Nothing to write off on an account that owes nothing, and a guest's folio is never written off here.
        $guestFolio = $this->guestWithBeer();
        $this->assertSame(0, FolioEntry::withoutGlobalScopes()->where('folio_id', $guestFolio->id)->where('entry_type', 'write_off')->count());
        $this->asTenant(function () use ($guestFolio): void {
            $this->expectException(\RuntimeException::class);
            app(FolioService::class)->writeOff($guestFolio, 1_000, 'Not allowed', '2026-12-10', 1);
        });
    }

    public function test_a_guest_charge_moves_to_a_house_account_with_its_service_charge_and_tax(): void
    {
        $this->withoutVite();
        $account = $this->account();
        $guestFolio = $this->guestWithBeer();
        $this->assertSame(121_000, $this->balanceOf($guestFolio));
        $beer = $this->beerLine($guestFolio);

        // Finance sees open house accounts as places to move a line to.
        $this->as('finance')->get("/folios/{$guestFolio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('houseAccountFolios', 1)
                ->where('houseAccountFolios.0.name', 'Complimentary')
                ->where('houseAccountFolios.0.id', $this->folioOf($account)->id));

        // A closed house account takes nothing.
        $closed = $this->account('Old promo');
        $this->as('finance')->post("/house-accounts/{$closed->id}/close")->assertSessionHas('success');
        $this->as('finance')->post("/folios/entries/{$beer->id}/transfer", ['target_folio_id' => $this->folioOf($closed)->id])->assertSessionHas('error');
        $this->assertSame(121_000, $this->balanceOf($guestFolio));

        // Tax lines move with their charge, not on their own.
        $tax = FolioEntry::withoutGlobalScopes()->where('folio_id', $guestFolio->id)->where('entry_type', 'tax')->firstOrFail();
        $this->as('finance')->post("/folios/entries/{$tax->id}/transfer", ['target_folio_id' => $this->folioOf($account)->id])->assertSessionHas('error');

        $this->as('finance')->post("/folios/entries/{$beer->id}/transfer", ['target_folio_id' => $this->folioOf($account)->id])->assertSessionHas('success');
        $this->assertSame(0, $this->balanceOf($guestFolio));
        $this->assertSame(121_000, $this->balanceOf($this->folioOf($account)));
        $this->assertSame(3, FolioEntry::withoutGlobalScopes()->where('folio_id', $guestFolio->id)->where('entry_type', 'transfer_out')->count());

        // The same charge cannot be moved twice.
        $this->as('finance')->post("/folios/entries/{$beer->id}/transfer", ['target_folio_id' => $this->folioOf($account)->id])->assertSessionHas('error');
        $this->assertSame(121_000, $this->balanceOf($this->folioOf($account)));

        // Lines are never moved out of a house account.
        $in = FolioEntry::withoutGlobalScopes()->where('folio_id', $this->folioOf($account)->id)->where('entry_type', 'transfer_in')->firstOrFail();
        $this->as('finance')->post("/folios/entries/{$in->id}/transfer", ['target_folio_id' => $guestFolio->id])->assertSessionHas('error');
        $this->assertSame(0, $this->balanceOf($guestFolio));
    }
}
