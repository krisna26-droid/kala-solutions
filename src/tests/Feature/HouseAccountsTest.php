<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\HouseAccount;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * A house account is a folio that belongs to no stay: sales to people who are not staying
 * (a yoga class, a meal), complimentary items, staff purchases. Owner and finance open and close
 * the accounts; the front desk sells catalog items onto an open account and takes payment there.
 */
class HouseAccountsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private CatalogItem $yoga;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala House', 'slug' => 'kala-house-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('KHA');
        $this->yoga = CatalogItem::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'YOGA-OG', 'name' => 'Yoga session', 'category' => 'activity', 'price_minor' => 250_000, 'apply_taxes' => false,
        ]);
    }

    private function property(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala House ' . $prefix,
            'code' => $prefix . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
            'night_audit_hour' => 2,
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function user(string $role): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);
    }

    private function as(string|User $role, ?Property $property = null): static
    {
        $user = $role instanceof User ? $role : $this->user($role);

        return $this->actingAs($user)->withSession(['active_property_id' => ($property ?? $this->property)->id]);
    }

    private function open(string $name = 'Outside guests'): HouseAccount
    {
        $this->as('finance')->post('/house-accounts', ['name' => $name, 'notes' => 'Walk-in classes'])->assertSessionHasNoErrors();

        return HouseAccount::withoutGlobalScopes()->where('name', $name)->firstOrFail();
    }

    private function folioOf(HouseAccount $account): Folio
    {
        return Folio::withoutGlobalScopes()->where('house_account_id', $account->id)->firstOrFail();
    }

    private function balanceOf(HouseAccount $account): int
    {
        return $this->asTenant(fn (): int => $this->folioOf($account)->balanceMinor());
    }

    public function test_finance_opens_a_house_account_with_its_own_folio_and_the_front_desk_cannot(): void
    {
        $account = $this->open('FnB');

        $this->assertSame($this->property->id, (int) $account->property_id);
        $this->assertSame('open', $account->status);
        $folio = $this->folioOf($account);
        $this->assertNull($folio->reservation_id);
        $this->assertSame('open', $folio->status);
        $this->assertStringStartsWith('FOL-HA-', $folio->folio_number);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'house_account.opened')->where('auditable_id', $account->id)->exists());

        $this->as('finance')->post('/house-accounts', ['name' => 'FnB'])->assertSessionHasErrors('name');
        $this->as('front_desk')->post('/house-accounts', ['name' => 'Staff meals'])->assertForbidden();
        $this->as('housekeeping')->get('/house-accounts')->assertForbidden();
        $this->assertSame(1, HouseAccount::withoutGlobalScopes()->count());
    }

    public function test_the_front_desk_sells_items_and_takes_payment_on_an_open_account(): void
    {
        $this->withoutVite();
        $account = $this->open();
        $desk = $this->user('front_desk');

        $this->as($desk)->get('/house-accounts')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('HouseAccounts/Index')
                ->where('can_manage', false)
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Outside guests')
                ->where('accounts.0.balance_minor', 0));

        $this->as($desk)->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $this->yoga->id, 'quantity' => 2])
            ->assertSessionHas('success');
        $this->assertSame(500_000, $this->balanceOf($account));

        // Cash goes into the desk's own open drawer.
        $this->as($desk)->post("/house-accounts/{$account->id}/payments", ['method' => 'cash', 'amount_minor' => 200_000])
            ->assertSessionHasErrors('payment');
        $shift = CashShift::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'user_id' => $desk->id,
            'business_date' => '2026-12-10', 'status' => 'open', 'opening_cash_minor' => 0,
        ]);
        $this->as($desk)->post("/house-accounts/{$account->id}/payments", ['method' => 'cash', 'amount_minor' => 200_000])
            ->assertSessionHas('success');
        $this->as($desk)->post("/house-accounts/{$account->id}/payments", ['method' => 'transfer', 'amount_minor' => 300_000])
            ->assertSessionHasErrors('payment');
        $this->as($desk)->post("/house-accounts/{$account->id}/payments", ['method' => 'transfer', 'amount_minor' => 300_000, 'note' => 'BCA 7781'])
            ->assertSessionHas('success');
        $this->as($desk)->post("/house-accounts/{$account->id}/payments", ['method' => 'edc', 'amount_minor' => 1])
            ->assertSessionHasErrors('amount_minor');

        $this->assertSame(0, $this->balanceOf($account));
        $cash = FolioEntry::withoutGlobalScopes()->where('entry_type', 'payment_cash')->firstOrFail();
        $this->assertSame($shift->id, (int) $cash->cash_shift_id);

        $this->as($desk)->get("/house-accounts/{$account->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('HouseAccounts/Show')
                ->where('account.name', 'Outside guests')
                ->where('account.balance_minor', 0)
                ->where('account.can_post', true)
                ->where('can_manage', false)
                ->has('entries', 3)
                ->where('entries.0.description', 'Yoga session × 2')
                ->has('catalogItems', 1)
                ->where('hasOpenShift', true));
    }

    public function test_finance_sees_the_account_on_the_folio_page_invoice_and_finance_report(): void
    {
        $this->withoutVite();
        $account = $this->open('Retreat');
        $folio = $this->folioOf($account);
        $this->as('front_desk')->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $this->yoga->id, 'quantity' => 1]);
        $this->as('finance')->post("/folios/{$folio->id}/payments", ['method' => 'edc', 'amount_minor' => 250_000])->assertSessionHas('success');

        $this->as('finance')->get("/folios/{$folio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('folio.reservation_id', null)
                ->where('folio.house_account.id', $account->id)
                ->where('folio.house_account.name', 'Retreat')
                ->where('folio.stay_charges_complete', true)
                ->where('siblingFolios', []));

        $this->as('finance')->get("/folios/{$folio->id}/invoice")->assertOk()->assertSee('Retreat');

        $this->as('finance')->get('/reports/finance?from=2026-12-10&to=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.totals.received.edc', 250_000)
                ->where('report.totals.revenue.addon', 250_000)
                ->where('transactions.0.house_account', 'Retreat')
                ->where('transactions.0.guest_name', null));

        // A house account folio is not split and takes no entries moved from other folios.
        $this->as('finance')->post("/folios/{$folio->id}/split")->assertSessionHas('error');
        $this->assertSame(1, Folio::withoutGlobalScopes()->count());
    }

    public function test_an_account_closes_only_when_settled_and_then_takes_nothing(): void
    {
        $account = $this->open();
        $this->as('front_desk')->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $this->yoga->id, 'quantity' => 1]);

        $this->as('finance')->post("/house-accounts/{$account->id}/close")->assertSessionHasErrors('account');
        $this->assertSame('open', $account->fresh()->status);

        $this->as('front_desk')->post("/house-accounts/{$account->id}/payments", ['method' => 'edc', 'amount_minor' => 250_000]);
        $this->as('front_desk')->post("/house-accounts/{$account->id}/close")->assertForbidden();
        $this->as('finance')->post("/house-accounts/{$account->id}/close")->assertSessionHas('success');

        $account->refresh();
        $this->assertSame('closed', $account->status);
        $this->assertNotNull($account->closed_at);
        $this->assertSame('closed', $this->folioOf($account)->status);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'house_account.closed')->exists());

        $this->as('front_desk')->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $this->yoga->id, 'quantity' => 1])
            ->assertSessionHas('error');
        $this->assertSame(0, $this->balanceOf($account));

        // The name is free again for a new account.
        $this->open();
        $this->assertSame(2, HouseAccount::withoutGlobalScopes()->count());
    }

    public function test_accounts_stay_within_their_property(): void
    {
        $account = $this->open();
        $other = $this->property('KHB');
        $owner = $this->user('owner');

        $this->as($owner, $other)->get("/house-accounts/{$account->id}")->assertNotFound();
        $this->as($owner, $other)->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $this->yoga->id, 'quantity' => 1])->assertNotFound();
        $this->as($owner, $other)->post("/house-accounts/{$account->id}/close")->assertNotFound();

        $this->withoutVite();
        $this->as($owner, $other)->get('/house-accounts')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('accounts', 0)->where('can_manage', true));

        // An item of another property cannot be sold onto this account.
        $foreign = CatalogItem::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $other->id,
            'code' => 'MEAL', 'name' => 'Meal', 'category' => 'food_beverage', 'price_minor' => 90_000, 'apply_taxes' => false,
        ]);
        $this->as('front_desk')->post("/house-accounts/{$account->id}/items", ['catalog_item_id' => $foreign->id, 'quantity' => 1])
            ->assertSessionHasErrors('catalog_item_id');
        $this->assertSame(0, $this->balanceOf($account));
    }
}
