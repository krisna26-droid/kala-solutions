<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\CatalogItem;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\ManualNightAuditService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C8.2c step 2: a guest adds extras (breakfast, airport pickup) while booking. Only items the
 * property sells online are offered, counted the way the item says (per stay, per night, per guest,
 * per guest per night). The booking keeps a copy of each extra and its price, the total and the
 * deposit include them, and Night Audit posts each one to the folio on the night it belongs to, the
 * same way room nights are posted, so a cancelled or no-show stay is never billed for them.
 */
class AddonBookingEngineTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'addon-engine-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $plan;

    private CatalogItem $breakfast;

    private CatalogItem $pickup;

    private CatalogItem $surf;

    private CatalogItem $beer;

    private CatalogItem $elsewhere;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Addons', 'slug' => 'kala-ae-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('AE');
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'VIL', 'name' => 'Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR',
        ]);
        foreach (['P01', 'P02'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id, 'room_number' => $number, 'is_active' => true,
            ]);
        }
        $this->plan = RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => 'NRF', 'name' => 'Pay now and save', 'meal_plan' => 'RO', 'base_rate_minor' => 900_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
        ]);
        TaxRule::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'code' => 'SVC', 'name' => 'Service 10%',
            'kind' => TaxRule::KIND_SERVICE_CHARGE, 'rate_bps' => 1000, 'is_compound' => false, 'is_inclusive' => false,
            'calculation_order' => 1, 'is_active' => true,
        ]);

        $this->breakfast = $this->item('BREAKFAST', 'Breakfast', 150_000, ['online_pricing' => 'per_guest_per_night', 'description' => 'At the beach cafe.']);
        $this->pickup = $this->item('PICKUP', 'Airport pickup', 350_000, ['online_pricing' => 'per_stay', 'apply_taxes' => false]);
        $this->surf = $this->item('SURF', 'Surf lesson', 500_000, ['online_pricing' => 'per_guest', 'is_active' => false]);
        $this->beer = $this->item('BINTANG', 'Bintang', 45_000, ['sold_online' => false]);
        $this->elsewhere = $this->item('YOGA', 'Yoga', 200_000, ['online_pricing' => 'per_guest'], $this->makeProperty('OT'));

        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit', 'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co', 'secret_key_encrypted' => 'xnd_development_addon_key',
            'webhook_token_encrypted' => 'addon-webhook-secret', 'is_active' => true,
        ]);
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => 'inv_addon_001', 'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_addon_001',
                'expiry_date' => '2026-12-06T12:00:00.000Z', 'status' => 'PENDING',
            ], 200),
        ]);
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id, 'name' => "Kala {$prefix}", 'code' => $prefix . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-05',
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function item(string $code, string $name, int $price, array $extra = [], ?Property $property = null): CatalogItem
    {
        $property ??= $this->property;

        return CatalogItem::withoutGlobalScopes()->create($extra + [
            'tenant_id' => $this->tenant->id, 'property_id' => $property->id,
            'code' => $code, 'name' => $name, 'category' => 'other', 'price_minor' => $price,
            'apply_taxes' => true, 'is_active' => true, 'sold_online' => true, 'online_pricing' => 'per_stay',
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** @param list<int> $addons */
    private function checkout(array $addons): \Illuminate\Testing\TestResponse
    {
        return $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN, 'room_type_id' => $this->roomType->id, 'rate_plan_id' => $this->plan->id,
                'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2,
                'first_name' => 'Made', 'last_name' => 'Ayu', 'email' => 'made@guest.test',
                'addons' => $addons,
            ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function reservations(): \Illuminate\Support\Collection
    {
        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->orderBy('id')->get();
    }

    /** @return \Illuminate\Support\Collection<int, FolioEntry> */
    private function addonEntries(Reservation $reservation)
    {
        $folios = DB::table('folios')->where('reservation_id', $reservation->id)->pluck('id');

        return FolioEntry::withoutGlobalScopes()->whereIn('folio_id', $folios)->where('entry_type', 'addon')->orderBy('id')->get();
    }

    private function runNightAudit(string $businessDate): void
    {
        $this->property->update(['current_business_date' => $businessDate]);
        $this->asTenant(fn () => app(ManualNightAuditService::class)->run($this->property->fresh()));
    }

    public function test_the_engine_offers_only_extras_sold_online_priced_for_the_stay(): void
    {
        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('addons', 2)
                ->where('addons.0.code', 'PICKUP')
                ->where('addons.0.name', 'Airport pickup')
                ->where('addons.0.pricing', 'per_stay')
                ->where('addons.0.unit_price_minor', 350_000)
                ->where('addons.0.quantity', 1)
                ->where('addons.0.subtotal_minor', 350_000)
                ->where('addons.0.total_minor', 350_000)
                ->where('addons.1.code', 'BREAKFAST')
                ->where('addons.1.description', 'At the beach cafe.')
                ->where('addons.1.pricing', 'per_guest_per_night')
                ->where('addons.1.quantity', 4)
                ->where('addons.1.subtotal_minor', 600_000)
                ->where('addons.1.total_minor', 660_000)
                ->where('offers.0.plans.0.total_minor', 1_980_000));
    }

    public function test_a_booking_keeps_its_extras_and_charges_them_in_the_total_and_deposit(): void
    {
        $this->checkout([$this->breakfast->id, $this->pickup->id])->assertRedirect()->assertSessionHasNoErrors();

        $reservation = $this->reservations()->sole();
        $rows = DB::table('reservation_addons')->where('reservation_id', $reservation->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('Breakfast', $rows[0]->name);
        $this->assertSame('per_guest_per_night', $rows[0]->pricing);
        $this->assertSame(150_000, (int) $rows[0]->unit_price_minor);
        $this->assertSame(2, (int) $rows[0]->guests);
        $this->assertTrue((bool) $rows[0]->apply_taxes);
        $this->assertSame((int) $this->breakfast->id, (int) $rows[0]->catalog_item_id);
        $this->assertSame('Airport pickup', $rows[1]->name);
        $this->assertFalse((bool) $rows[1]->apply_taxes);

        // Room 1,800,000 + 10% service, breakfast 4 × 150,000 + 10%, pickup 350,000 untaxed.
        $this->assertSame(2_990_000, (int) $reservation->estimated_total_minor);
        Http::assertSent(fn ($request) => $request['amount'] === 2_990_000);

        // Nothing reaches the folio before the nights it belongs to.
        $this->assertCount(0, $this->addonEntries($reservation));
    }

    public function test_extras_not_sold_online_here_are_refused_without_booking(): void
    {
        foreach ([$this->surf, $this->beer, $this->elsewhere] as $item) {
            $this->checkout([$this->breakfast->id, $item->id])->assertSessionHasErrors('addons');
        }
        $this->checkout([$this->breakfast->id, $this->breakfast->id])->assertSessionHasErrors();

        $this->assertCount(0, $this->reservations());
        $this->assertSame(0, Guest::withoutGlobalScopes()->where('email', 'made@guest.test')->count());
        $this->assertSame(0, DB::table('reservation_addons')->count());
    }

    public function test_night_audit_posts_each_extra_on_its_night_without_counting_it_twice(): void
    {
        $this->checkout([$this->breakfast->id, $this->pickup->id])->assertSessionHasNoErrors();
        $reservation = $this->reservations()->sole();
        $reservation->update(['status' => 'checked_in']);

        $this->runNightAudit('2026-12-10');
        $first = $this->addonEntries($reservation);
        $this->assertSame(['Airport pickup (2026-12-10)', 'Breakfast × 2 (2026-12-10)'], $first->pluck('description')->sort()->values()->all());
        $this->assertSame(650_000, (int) $first->sum('amount_minor'));
        $this->assertSame(['2026-12-10'], $first->pluck('business_date')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->values()->all());
        $this->assertSame((int) $this->breakfast->id, (int) $first->firstWhere('description', 'Breakfast × 2 (2026-12-10)')->catalog_item_id);
        $this->assertSame(2, (int) $first->firstWhere('description', 'Breakfast × 2 (2026-12-10)')->quantity);
        $this->assertSame(2_990_000, $this->asTenant(fn () => ReservationTotals::for($reservation->fresh())['total_minor']));

        $this->runNightAudit('2026-12-11');
        $all = $this->addonEntries($reservation);
        $this->assertCount(3, $all);
        $this->assertSame('Breakfast × 2 (2026-12-11)', $all->last()->description);
        $this->assertSame(950_000, (int) $all->sum('amount_minor'));
        $this->assertSame(2_990_000, $this->asTenant(fn () => ReservationTotals::for($reservation->fresh())['total_minor']));
    }

    public function test_a_no_show_is_never_billed_for_its_extras(): void
    {
        $this->checkout([$this->breakfast->id, $this->pickup->id])->assertSessionHasNoErrors();
        $reservation = $this->reservations()->sole();
        $this->assertSame(2, DB::table('reservation_addons')->where('reservation_id', $reservation->id)->count());

        $this->runNightAudit('2026-12-10');

        $this->assertSame('no_show', $reservation->fresh()->status);
        $this->assertCount(0, $this->addonEntries($reservation));
    }

    public function test_staff_and_the_guest_see_the_extras_booked(): void
    {
        $this->checkout([$this->breakfast->id, $this->pickup->id])->assertSessionHasNoErrors();
        $reservation = $this->reservations()->sole();

        $owner = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'owner');
        $this->actingAs($owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('addons', 2)
                ->where('addons.0.name', 'Breakfast')
                ->where('addons.0.pricing', 'per_guest_per_night')
                ->where('addons.0.quantity', 4)
                ->where('addons.0.subtotal_minor', 600_000)
                ->where('addons.1.name', 'Airport pickup')
                ->where('addons.1.quantity', 1));

        $this->get("/book/{$this->property->code}/confirmation/{$reservation->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('booking.addons', 2)
                ->where('booking.addons.0.name', 'Breakfast')
                ->where('booking.addons.0.quantity', 4)
                ->where('booking.total_minor', 2_990_000));
    }
}
