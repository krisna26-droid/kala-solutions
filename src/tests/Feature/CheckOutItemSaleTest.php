<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C4.1 at the desk: the minibar is counted when the guest checks out, but the item catalog could
 * only be sold from the folio page, which front desk cannot open. The check-out page now sells
 * catalog items onto the stay's folios. Front desk picks an item and a quantity only: the price
 * comes from the catalog, and hand-typed charges stay with finance.
 */
class CheckOutItemSaleTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'check-out-item-token';

    private Tenant $tenant;

    private Property $property;

    private User $frontDesk;

    private CatalogItem $beer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Minibar Co', 'slug' => 'kala-minibar-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('MB');
        $this->beer = $this->item('BINTANG', 45_000);
        $this->frontDesk = $this->staff('front_desk');
    }

    private function property(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Amed ' . $prefix,
            'code' => $prefix . Str::upper(Str::random(3)),
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function staff(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    private function item(string $code, int $price, array $overrides = [], ?Property $property = null): CatalogItem
    {
        return CatalogItem::create($overrides + [
            'tenant_id' => $this->tenant->id,
            'property_id' => ($property ?? $this->property)->id,
            'code' => $code,
            'name' => "{$code} item",
            'category' => 'minibar',
            'price_minor' => $price,
            'apply_taxes' => false,
            'is_active' => true,
        ]);
    }

    /** An in-house guest departing today, with an open master folio. */
    private function departing(string $status = 'checked_in'): array
    {
        return app(TenantContext::class)->runAs($this->tenant, function () use ($status): array {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Nyoman', 'last_name' => 'Minibar', 'email' => 'nyoman@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => $this->property->code . '-' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id,
                'status' => $status,
                'check_in_date' => '2026-12-08',
                'check_out_date' => '2026-12-10',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 2_000_000,
                'source' => 'direct',
            ]);

            return [$reservation, app(FolioService::class)->getOrCreatePrimaryFolio($reservation)];
        });
    }

    private function sell(Reservation $reservation, array $payload, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/reservations/{$reservation->id}/check-out/items", ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** @return \Illuminate\Support\Collection<int, FolioEntry> */
    private function entries(Folio $folio)
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->orderBy('id')->get();
    }

    public function test_front_desk_bills_the_minibar_at_check_out(): void
    {
        [$reservation, $folio] = $this->departing();

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-out")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('FrontDesk/CheckOut')
                ->has('catalog_items', 1)
                ->where('catalog_items.0.code', 'BINTANG')
                ->where('catalog_items.0.price_minor', 45_000));

        // Whatever amount is sent, the catalog decides the price.
        $this->sell($reservation, ['folio_id' => $folio->id, 'catalog_item_id' => $this->beer->id, 'quantity' => 3, 'amount_minor' => 1])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $line = $this->entries($folio)->sole();
        $this->assertSame(135_000, (int) $line->amount_minor);
        $this->assertSame('BINTANG item × 3', $line->description);
        $this->assertSame((int) $this->beer->id, (int) $line->catalog_item_id);
        $this->assertSame(3, (int) $line->quantity);
        $this->assertSame((int) $this->frontDesk->id, (int) $line->posted_by_user_id);
    }

    public function test_only_active_items_of_this_property_and_sensible_quantities(): void
    {
        [$reservation, $folio] = $this->departing();
        $off = $this->item('OFF', 10_000, ['is_active' => false]);
        $far = $this->item('FAR', 10_000, [], $this->property('OT'));

        $this->sell($reservation, ['folio_id' => $folio->id, 'catalog_item_id' => $off->id, 'quantity' => 1])->assertSessionHasErrors('catalog_item_id');
        $this->sell($reservation, ['folio_id' => $folio->id, 'catalog_item_id' => $far->id, 'quantity' => 1])->assertSessionHasErrors('catalog_item_id');
        $this->sell($reservation, ['folio_id' => $folio->id, 'catalog_item_id' => $this->beer->id, 'quantity' => 0])->assertSessionHasErrors('quantity');
        $this->sell($reservation, ['folio_id' => $folio->id, 'catalog_item_id' => $this->beer->id, 'quantity' => 1000])->assertSessionHasErrors('quantity');

        $this->assertCount(0, $this->entries($folio));
    }

    public function test_only_open_folios_of_this_in_house_stay(): void
    {
        [$reservation, $folio] = $this->departing();
        [$other, $otherFolio] = $this->departing();

        $this->sell($reservation, ['folio_id' => $otherFolio->id, 'catalog_item_id' => $this->beer->id, 'quantity' => 1])->assertSessionHasErrors('folio_id');

        $folio->forceFill(['status' => 'closed'])->save();
        $this->sell($reservation, ['folio_id' => $folio->id, 'catalog_item_id' => $this->beer->id, 'quantity' => 1])->assertSessionHasErrors('folio_id');

        [$confirmed, $confirmedFolio] = $this->departing('confirmed');
        $this->sell($confirmed, ['folio_id' => $confirmedFolio->id, 'catalog_item_id' => $this->beer->id, 'quantity' => 1])->assertSessionHasErrors('status');

        $this->assertCount(0, $this->entries($folio));
        $this->assertCount(0, $this->entries($otherFolio));
        $this->assertCount(0, $this->entries($confirmedFolio));
    }

    public function test_housekeeping_cannot_sell_and_front_desk_still_cannot_type_charges(): void
    {
        [$reservation, $folio] = $this->departing();

        $this->sell($reservation, ['folio_id' => $folio->id, 'catalog_item_id' => $this->beer->id, 'quantity' => 1], $this->staff('housekeeping'))->assertForbidden();

        $this->actingAs($this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/folios/{$folio->id}/charges", ['_token' => self::TOKEN, 'description' => 'Anything', 'amount_minor' => 1], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertForbidden();

        $this->assertCount(0, $this->entries($folio));
    }
}
