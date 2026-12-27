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
 * A charge moved to another folio is billed there: on the folio it left it is not discounted or
 * reversed again. A move is undone by reversing its "transfer out" line, which takes the matching
 * line off the folio it went to, so neither folio ends up owing or crediting it twice.
 */
class MovedLineGuardsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private CatalogItem $beer;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Moved', 'slug' => 'kala-moved-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Moved',
            'code' => 'KMV' . Str::upper(Str::random(3)),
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

    /** @return array{0: Folio, 1: Folio, 2: FolioEntry} guest folio, house account folio, the moved beer */
    private function moved(): array
    {
        $account = $this->account();
        $guest = $this->guestWithBeer();
        $beer = $this->beerLine($guest);
        $this->as('finance')->post("/folios/entries/{$beer->id}/transfer", ['target_folio_id' => $this->folioOf($account)->id])->assertSessionHas('success');

        return [$guest, $this->folioOf($account), $beer];
    }

    public function test_a_moved_charge_is_not_discounted_on_the_folio_it_left(): void
    {
        $this->withoutVite();
        [$guest, , $beer] = $this->moved();

        $this->as('finance')->get("/folios/{$guest->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entries.0.id', $beer->id)
                ->where('entries.0.moved', true)
                ->where('entries.0.discountable_minor', null));

        $this->as('finance')->post("/folio-entries/{$beer->id}/discount", ['type' => 'amount', 'value' => 10_000, 'reason' => 'Late drink'])
            ->assertSessionHasErrors('entry');
        $this->assertSame(0, FolioEntry::withoutGlobalScopes()->where('entry_type', 'discount')->count());
        $this->assertSame(0, $this->balanceOf($guest));
    }

    public function test_a_moved_charge_and_the_line_it_became_are_not_reversed_on_their_own(): void
    {
        [$guest, $house, $beer] = $this->moved();

        $this->as('finance')->post("/folio-entries/{$beer->id}/reverse", ['reason' => 'Wrong guest'])->assertSessionHas('error');
        $in = FolioEntry::withoutGlobalScopes()->where('folio_id', $house->id)->where('entry_type', 'transfer_in')->orderBy('id')->firstOrFail();
        $this->as('finance')->post("/folio-entries/{$in->id}/reverse", ['reason' => 'Wrong account'])->assertSessionHas('error');

        $this->assertSame(0, FolioEntry::withoutGlobalScopes()->where('entry_type', 'reversal')->count());
        $this->assertSame(0, $this->balanceOf($guest));
        $this->assertSame(121_000, $this->balanceOf($house));
    }

    public function test_reversing_a_transfer_out_takes_the_line_off_the_other_folio_too(): void
    {
        [$guest, $house, $beer] = $this->moved();
        $out = FolioEntry::withoutGlobalScopes()->where('folio_id', $guest->id)->where('entry_type', 'transfer_out')
            ->where('parent_entry_id', $beer->id)->firstOrFail();

        $this->as('finance')->post("/folio-entries/{$out->id}/reverse", ['reason' => 'Not on the house after all'])->assertSessionHas('success');

        // The beer itself is back on the guest; its service charge and tax are still on the house account.
        $this->assertSame(100_000, $this->balanceOf($guest));
        $this->assertSame(21_000, $this->balanceOf($house));
        $this->assertSame(2, FolioEntry::withoutGlobalScopes()->where('entry_type', 'reversal')->count());

        // Undone, the beer can be moved again; it takes along only what still stands on the guest's folio.
        $other = $this->account('Staff meals');
        $this->as('finance')->post("/folios/entries/{$beer->id}/transfer", ['target_folio_id' => $this->folioOf($other)->id])->assertSessionHas('success');
        $this->assertSame(0, $this->balanceOf($guest));
        $this->assertSame(100_000, $this->balanceOf($this->folioOf($other)));
    }
}
