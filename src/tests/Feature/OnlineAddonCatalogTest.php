<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C8.2c step 1: the booking engine can only offer extras (breakfast, airport pickup, surf lesson)
 * the property chose to sell online, priced the way a guest books them: once per stay, per night,
 * per guest, or per guest per night, with a short description the guest reads. Staff mark this on
 * the catalog item; items sold only at the desk stay as they are.
 */
class OnlineAddonCatalogTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'online-addon-token';

    private Tenant $tenant;

    private Property $property;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Addon Co', 'slug' => 'kala-addon-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Uluwatu',
            'code' => 'AD' . Str::upper(Str::random(3)),
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
        $this->owner = $this->staff('owner');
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

    private function postForm(string $uri, array $payload = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function item(string $code): CatalogItem
    {
        return CatalogItem::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => $code,
            'name' => "{$code} item",
            'category' => 'food_beverage',
            'price_minor' => 100_000,
            'apply_taxes' => true,
            'is_active' => true,
        ]);
    }

    private function stored(string $code): CatalogItem
    {
        return CatalogItem::withoutGlobalScopes()
            ->where('property_id', $this->property->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    public function test_an_item_is_put_on_sale_online_with_its_pricing_and_description(): void
    {
        $this->postForm('/items', [
            'code' => 'breakfast',
            'name' => 'Breakfast',
            'category' => 'food_beverage',
            'price_minor' => 150_000,
            'apply_taxes' => true,
            'sold_online' => true,
            'online_pricing' => 'per_guest_per_night',
            'description' => '  Balinese or western breakfast at the beach cafe.  ',
        ], $this->staff('manager'))->assertSessionHasNoErrors()->assertSessionHas('success');

        $item = $this->stored('BREAKFAST');
        $this->assertTrue((bool) $item->sold_online);
        $this->assertSame('per_guest_per_night', $item->online_pricing);
        $this->assertSame('Balinese or western breakfast at the beach cafe.', $item->description);

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'catalog_item.created')->firstOrFail();
        $this->assertTrue((bool) $audit->metadata['after']['sold_online']);
        $this->assertSame('per_guest_per_night', $audit->metadata['after']['online_pricing']);

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/items')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Items/Index')
                ->where('onlinePricings', CatalogItem::ONLINE_PRICINGS)
                ->where('items.0.code', 'BREAKFAST')
                ->where('items.0.sold_online', true)
                ->where('items.0.online_pricing', 'per_guest_per_night')
                ->where('items.0.description', 'Balinese or western breakfast at the beach cafe.'));
    }

    public function test_an_item_added_without_online_fields_stays_a_desk_only_item(): void
    {
        $this->postForm('/items', [
            'code' => 'BINTANG',
            'name' => 'Bintang 330ml',
            'category' => 'minibar',
            'price_minor' => 45_000,
        ])->assertSessionHasNoErrors();

        $item = $this->stored('BINTANG');
        $this->assertFalse((bool) $item->sold_online);
        $this->assertSame('per_stay', $item->online_pricing);
        $this->assertNull($item->description);
    }

    public function test_online_sale_pricing_and_description_are_edited_and_audited(): void
    {
        $item = $this->item('PICKUP');

        $this->postForm("/items/{$item->id}", [
            'name' => 'Airport pickup',
            'category' => 'transport',
            'price_minor' => 350_000,
            'apply_taxes' => true,
            'sold_online' => true,
            'online_pricing' => 'per_stay',
            'description' => 'Driver waits at arrivals with your name.',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $item->refresh();
        $this->assertTrue((bool) $item->sold_online);
        $this->assertSame('per_stay', $item->online_pricing);
        $this->assertSame('Driver waits at arrivals with your name.', $item->description);

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'catalog_item.updated')->latest('id')->firstOrFail();
        $this->assertFalse((bool) $audit->metadata['before']['sold_online']);
        $this->assertTrue((bool) $audit->metadata['after']['sold_online']);

        // An edit that does not send the online fields leaves them alone; an empty description clears it.
        $this->postForm("/items/{$item->id}", [
            'name' => 'Airport pickup (sedan)',
            'category' => 'transport',
            'price_minor' => 375_000,
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertTrue((bool) $item->sold_online);
        $this->assertSame('per_stay', $item->online_pricing);
        $this->assertSame('Driver waits at arrivals with your name.', $item->description);

        $this->postForm("/items/{$item->id}", [
            'name' => 'Airport pickup (sedan)',
            'category' => 'transport',
            'price_minor' => 375_000,
            'sold_online' => false,
            'description' => '',
        ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertFalse((bool) $item->sold_online);
        $this->assertNull($item->description);

        // Selling online is a pricing decision: front desk cannot switch it on.
        $this->postForm("/items/{$item->id}", [
            'name' => 'Airport pickup (sedan)',
            'category' => 'transport',
            'price_minor' => 375_000,
            'sold_online' => true,
        ], $this->staff('front_desk'))->assertForbidden();
        $this->assertFalse((bool) $item->fresh()->sold_online);
    }

    public function test_unknown_pricing_and_long_descriptions_are_refused(): void
    {
        $this->postForm('/items', [
            'code' => 'SURF',
            'name' => 'Surf lesson',
            'category' => 'activity',
            'price_minor' => 500_000,
            'sold_online' => true,
            'online_pricing' => 'per_wave',
        ])->assertSessionHasErrors('online_pricing');

        $this->postForm('/items', [
            'code' => 'SURF',
            'name' => 'Surf lesson',
            'category' => 'activity',
            'price_minor' => 500_000,
            'sold_online' => true,
            'online_pricing' => 'per_guest',
            'description' => str_repeat('a', 301),
        ])->assertSessionHasErrors('description');

        $this->assertSame(0, CatalogItem::withoutGlobalScopes()->where('property_id', $this->property->id)->count());
    }
}
