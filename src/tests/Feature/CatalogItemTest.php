<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\TaxRule;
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
 * C4.1: item catalog. Every extra charge was typed by hand (description and amount), so the same
 * minibar beer was billed at different prices by different staff and nothing tied a folio line to
 * what was sold. The property now keeps a catalog of items with a fixed price, category and tax
 * flag; staff post an item and a quantity to a folio, and the price always comes from the catalog.
 */
class CatalogItemTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'catalog-item-token';

    private Tenant $tenant;

    private Property $property;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Catalog Co', 'slug' => 'kala-catalog-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('CI');
        $this->owner = $this->staff('owner');
    }

    private function property(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Nusa Dua ' . $prefix,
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

    private function send(string $uri, array $payload = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function item(string $code, int $price, array $extra = [], ?Property $property = null): CatalogItem
    {
        $property ??= $this->property;

        // $extra first: with PHP's array union the left-hand keys win, so overrides must come first.
        return CatalogItem::create($extra + [
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'code' => $code,
            'name' => "{$code} item",
            'category' => 'minibar',
            'price_minor' => $price,
            'apply_taxes' => true,
            'is_active' => true,
        ]);
    }

    private function openFolio(): Folio
    {
        return app(TenantContext::class)->runAs($this->tenant, function (): Folio {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ketut', 'last_name' => 'Minibar', 'email' => 'ketut@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => $this->property->code . '-' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id,
                'status' => 'checked_in',
                'check_in_date' => '2026-12-09',
                'check_out_date' => '2026-12-11',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 2_000_000,
                'source' => 'direct',
            ]);

            return app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
        });
    }

    /** @return \Illuminate\Support\Collection<int, FolioEntry> */
    private function entries(Folio $folio)
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->orderBy('id')->get();
    }

    public function test_managers_build_the_catalog(): void
    {
        $this->send('/items', [
            'code' => 'bintang',
            'name' => 'Bintang 330ml',
            'category' => 'minibar',
            'price_minor' => 45_000,
            'apply_taxes' => true,
        ], $this->staff('manager'))->assertSessionHasNoErrors()->assertSessionHas('success');

        $item = CatalogItem::withoutGlobalScopes()->where('property_id', $this->property->id)->firstOrFail();
        $this->assertSame('BINTANG', $item->code);
        $this->assertSame(45_000, (int) $item->price_minor);
        $this->assertTrue((bool) $item->is_active);

        // Codes are unique per property, compared upper-cased.
        $this->send('/items', ['code' => 'Bintang', 'name' => 'Copy', 'category' => 'minibar', 'price_minor' => 1])
            ->assertSessionHasErrors('code');
        $this->send('/items', ['code' => 'X1', 'name' => 'Bad', 'category' => 'weapons', 'price_minor' => 1])
            ->assertSessionHasErrors('category');

        $this->assertSame(1, CatalogItem::withoutGlobalScopes()->where('property_id', $this->property->id)->count());
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'catalog_item.created')->exists());
    }

    public function test_an_item_is_edited_but_keeps_its_code_and_can_be_switched_off(): void
    {
        $item = $this->item('NASGOR', 75_000, ['category' => 'food_beverage']);

        $this->send("/items/{$item->id}", [
            'code' => 'CHANGED',
            'name' => 'Nasi Goreng Kampung',
            'category' => 'food_beverage',
            'price_minor' => 85_000,
            'apply_taxes' => false,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $item->refresh();
        $this->assertSame('NASGOR', $item->code);
        $this->assertSame('Nasi Goreng Kampung', $item->name);
        $this->assertSame(85_000, (int) $item->price_minor);
        $this->assertFalse((bool) $item->apply_taxes);

        $this->send("/items/{$item->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse((bool) $item->fresh()->is_active);
    }

    public function test_posting_an_item_bills_the_catalog_price_times_the_quantity(): void
    {
        TaxRule::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'SVC',
            'name' => 'Service 10%',
            'rate_bps' => 1000,
            'is_compound' => false,
            'is_inclusive' => false,
            'calculation_order' => 1,
            'is_active' => true,
        ]);
        $beer = $this->item('BINTANG', 45_000);
        $folio = $this->openFolio();

        // A crafted price is ignored: the catalog decides.
        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $beer->id, 'quantity' => 2, 'amount_minor' => 1])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $entries = $this->entries($folio);
        $addon = $entries->firstWhere('entry_type', 'addon');
        $this->assertSame(90_000, (int) $addon->amount_minor);
        $this->assertSame('BINTANG item × 2', $addon->description);
        $this->assertSame((int) $beer->id, (int) $addon->catalog_item_id);
        $this->assertSame(2, (int) $addon->quantity);
        $this->assertSame(9_000, (int) $entries->where('entry_type', '!=', 'addon')->sum('amount_minor'));
    }

    public function test_an_item_without_taxes_posts_a_single_line(): void
    {
        TaxRule::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'SVC',
            'name' => 'Service 10%',
            'rate_bps' => 1000,
            'is_compound' => false,
            'is_inclusive' => false,
            'calculation_order' => 1,
            'is_active' => true,
        ]);
        $transfer = $this->item('AIRPORT', 350_000, ['category' => 'transport', 'apply_taxes' => false]);
        $folio = $this->openFolio();

        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $transfer->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $entries = $this->entries($folio);
        $this->assertCount(1, $entries);
        $this->assertSame(350_000, (int) $entries->first()->amount_minor);
        $this->assertSame('AIRPORT item', $entries->first()->description);
    }

    public function test_inactive_foreign_or_odd_postings_are_refused(): void
    {
        $folio = $this->openFolio();
        $off = $this->item('OFF', 10_000, ['is_active' => false]);
        $elsewhere = $this->item('FAR', 10_000, [], $this->property('OT'));
        $beer = $this->item('BINTANG', 45_000);

        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $off->id, 'quantity' => 1])->assertSessionHasErrors('catalog_item_id');
        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $elsewhere->id, 'quantity' => 1])->assertSessionHasErrors('catalog_item_id');
        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $beer->id, 'quantity' => 0])->assertSessionHasErrors('quantity');
        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $beer->id, 'quantity' => 1000])->assertSessionHasErrors('quantity');

        $folio->forceFill(['status' => 'closed'])->save();
        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $beer->id, 'quantity' => 1])->assertSessionHas('error');

        $this->assertCount(0, $this->entries($folio));
    }

    public function test_front_desk_cannot_change_the_catalog_or_post_items(): void
    {
        $frontDesk = $this->staff('front_desk');
        $beer = $this->item('BINTANG', 45_000);
        $folio = $this->openFolio();

        $this->send('/items', ['code' => 'X', 'name' => 'X', 'category' => 'other', 'price_minor' => 1], $frontDesk)->assertForbidden();
        $this->send("/items/{$beer->id}", ['name' => 'Cheap', 'category' => 'minibar', 'price_minor' => 1], $frontDesk)->assertForbidden();
        $this->send("/folios/{$folio->id}/items", ['catalog_item_id' => $beer->id, 'quantity' => 1], $frontDesk)->assertForbidden();

        $this->assertSame(45_000, (int) $beer->fresh()->price_minor);
        $this->assertCount(0, $this->entries($folio));
    }

    public function test_pages_offer_the_catalog(): void
    {
        $this->item('BINTANG', 45_000);
        $this->item('OFF', 10_000, ['is_active' => false]);
        $this->item('FAR', 10_000, [], $this->property('OT'));
        $folio = $this->openFolio();

        $this->actingAs($this->owner)->withSession(['active_property_id' => $this->property->id])
            ->get('/items')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Items/Index')
                ->has('items', 2)
                ->where('items.0.code', 'BINTANG')
                ->where('items.1.is_active', false)
                ->has('categories'));

        $this->actingAs($this->owner)->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$folio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('catalogItems', 1)
                ->where('catalogItems.0.code', 'BINTANG')
                ->where('catalogItems.0.price_minor', 45_000));
    }
}
