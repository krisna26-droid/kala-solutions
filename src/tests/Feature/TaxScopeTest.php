<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CatalogItem;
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
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Where each tax or service charge applies: to room nights and to the item categories the owner
 * picks, and not to the room nights of booking sources the owner excludes (for example a channel
 * that collects the tax itself). Quotes, stay totals and postings follow the same rules.
 */
class TaxScopeTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    private TaxRule $service;

    private TaxRule $pb1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Tax Scope', 'slug' => 'kala-tax-scope-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Scope',
            'code' => 'TS' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['101', '102', '103', '104'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->type->id, 'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));

        // Service charge 10% on the base, then PB1 10% on top of it: the Bali pair.
        $this->service = TaxRule::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'SVC', 'name' => 'Service Charge', 'kind' => 'service_charge',
            'rate_bps' => 1000, 'calculation_order' => 1, 'is_compound' => false,
        ]);
        $this->pb1 = TaxRule::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'PB1', 'name' => 'PB1', 'kind' => 'tax',
            'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true,
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function signedIn(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function book(string $source): Reservation
    {
        return $this->asTenant(fn () => app(ReservationBookingService::class)->createReservation(
            $this->property,
            Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Tamu', 'last_name' => Str::random(5)]),
            CarbonImmutable::parse('2026-12-10'),
            CarbonImmutable::parse('2026-12-11'),
            [['room_type_id' => $this->type->id]],
            $source,
        ));
    }

    private function folio(Reservation $reservation): Folio
    {
        return $this->asTenant(fn () => app(FolioService::class)->getOrCreatePrimaryFolio($reservation));
    }

    /** @return list<array{0: string, 1: int}> */
    private function lines(Folio $folio): array
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->orderBy('id')->get()
            ->map(fn (FolioEntry $entry): array => [$entry->entry_type, (int) $entry->amount_minor])
            ->all();
    }

    private function item(string $category, bool $applyTaxes = true): CatalogItem
    {
        return CatalogItem::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => strtoupper(substr($category, 0, 4)) . Str::upper(Str::random(3)), 'name' => ucfirst($category),
            'category' => $category, 'price_minor' => 100_000, 'apply_taxes' => $applyTaxes, 'is_active' => true,
        ]);
    }

    private function scope(TaxRule $rule, ?array $appliesTo, ?array $excludedSources): void
    {
        $rule->forceFill(['applies_to' => $appliesTo, 'excluded_sources' => $excludedSources])->save();
    }

    public function test_the_owner_sets_where_each_rule_applies(): void
    {
        $fields = ['name' => 'PB1', 'kind' => 'tax', 'rate_percent' => '10', 'calculation_order' => 2, 'is_compound' => true];

        $this->signedIn('owner')->post("/settings/tax-rules/{$this->pb1->id}", $fields + [
            'applies_to' => ['room', 'food_beverage'],
            'excluded_sources' => ['agoda', 'booking_com'],
        ])->assertSessionHasNoErrors();
        $rule = $this->pb1->fresh();
        $this->assertSame(['room', 'food_beverage'], $rule->applies_to);
        // Stored in the order the lists are offered, whatever order the form sent them in.
        $this->assertSame(['booking_com', 'agoda'], $rule->excluded_sources);

        // A form that does not send them leaves them alone.
        $this->signedIn('owner')->post("/settings/tax-rules/{$this->pb1->id}", ['name' => 'PB1 Badung'] + $fields)->assertSessionHasNoErrors();
        $this->assertSame(['room', 'food_beverage'], $this->pb1->fresh()->applies_to);
        $this->assertSame('PB1 Badung', $this->pb1->fresh()->name);

        // Everything again, and no source left out.
        $this->signedIn('owner')->post("/settings/tax-rules/{$this->pb1->id}", $fields + ['applies_to' => ['everything'], 'excluded_sources' => []])
            ->assertSessionHasNoErrors();
        $this->assertNull($this->pb1->fresh()->applies_to);
        $this->assertNull($this->pb1->fresh()->excluded_sources);

        $this->signedIn('owner')->post("/settings/tax-rules/{$this->pb1->id}", $fields + ['applies_to' => ['spaceship']])->assertSessionHasErrors('applies_to.0');
        $this->signedIn('owner')->post("/settings/tax-rules/{$this->pb1->id}", $fields + ['applies_to' => []])->assertSessionHasErrors('applies_to');
        $this->signedIn('owner')->post("/settings/tax-rules/{$this->pb1->id}", $fields + ['excluded_sources' => ['moon']])->assertSessionHasErrors('excluded_sources.0');

        // A new rule can be scoped from the start.
        $this->signedIn('owner')->post('/settings/tax-rules', [
            'code' => 'LUX', 'name' => 'Luxury levy', 'kind' => 'tax', 'rate_percent' => '5', 'calculation_order' => 3,
            'applies_to' => ['spa'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['spa'], TaxRule::withoutGlobalScopes()->where('code', 'LUX')->sole()->applies_to);

        $this->scope($this->pb1, ['room', 'food_beverage'], ['agoda']);
        $this->withoutVite();
        $this->signedIn('owner')->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('taxSettings.rules.1.code', 'PB1')
                ->where('taxSettings.rules.1.applies_to', ['room', 'food_beverage'])
                ->where('taxSettings.rules.1.excluded_sources', ['agoda'])
                ->where('taxSettings.rules.0.applies_to', null)
                ->where('taxSettings.categories', ['room', ...CatalogItem::CATEGORIES])
                ->has('taxSettings.sources'));
    }

    public function test_room_nights_leave_out_rules_excluded_for_the_booking_source(): void
    {
        $this->scope($this->pb1, null, ['agoda']);
        $agoda = $this->book('agoda');
        $direct = $this->book('direct');

        // The stay total the deposit and fees are taken on follows the same rules.
        $this->assertSame(1_100_000, (int) $agoda->fresh()->estimated_total_minor);
        $this->assertSame(1_210_000, (int) $direct->fresh()->estimated_total_minor);

        foreach ([$agoda, $direct] as $reservation) {
            $this->asTenant(function () use ($reservation): void {
                $room = $reservation->reservationRooms()->first();
                app(FolioService::class)->postRoomNightWithTaxes($this->folio($reservation), $room, '2026-12-10', 1_000_000);
            });
        }
        $this->assertSame([['room_charge', 1_000_000], ['service_charge', 100_000]], $this->lines($this->folio($agoda)));
        $this->assertSame([['room_charge', 1_000_000], ['service_charge', 100_000], ['tax', 110_000]], $this->lines($this->folio($direct)));

        // A late check-out fee is room revenue and follows the source too.
        $this->asTenant(fn () => $agoda->forceFill(['status' => 'checked_in'])->save());
        $this->signedIn('front_desk')->post("/reservations/{$agoda->id}/check-out/late-fee", ['amount_minor' => 200_000])
            ->assertSessionHasNoErrors();
        $this->assertSame([['addon', 200_000], ['service_charge', 20_000]], array_slice($this->lines($this->folio($agoda)), 2));
    }

    public function test_items_are_taxed_by_the_rules_that_cover_their_category(): void
    {
        // Service charge only on food and drinks; PB1 everywhere but never on Agoda room nights.
        $this->scope($this->service, ['room', 'food_beverage'], null);
        $this->scope($this->pb1, null, ['agoda']);
        $folio = $this->folio($this->book('agoda'));

        $this->asTenant(function () use ($folio): void {
            $service = app(FolioService::class);
            $service->sellCatalogItem($folio, $this->item('food_beverage'), 1, '2026-12-10');
            $service->sellCatalogItem($folio, $this->item('transport'), 1, '2026-12-10');
            $service->sellCatalogItem($folio, $this->item('laundry', false), 1, '2026-12-10');
        });

        $this->assertSame([
            ['addon', 100_000], ['service_charge', 10_000], ['tax', 11_000],   // food: both, the source does not matter for items
            ['addon', 100_000], ['tax', 10_000],                                // transport: PB1 only
            ['addon', 100_000],                                                 // an item sold without taxes stays untaxed
        ], $this->lines($folio));

        // A charge typed by hand is taxed by the category staff pick; without one it counts as "other".
        $this->signedIn('finance')->post("/folios/{$folio->id}/charges", ['description' => 'Dinner', 'amount_minor' => 100_000, 'category' => 'food_beverage'])
            ->assertSessionHasNoErrors();
        $this->signedIn('finance')->post("/folios/{$folio->id}/charges", ['description' => 'Boat', 'amount_minor' => 100_000])
            ->assertSessionHasNoErrors();
        $this->signedIn('finance')->post("/folios/{$folio->id}/charges", ['description' => 'Odd', 'amount_minor' => 100_000, 'category' => 'room'])
            ->assertSessionHasErrors('category');
        $this->assertSame([
            ['addon', 100_000], ['service_charge', 10_000], ['tax', 11_000],
            ['addon', 100_000], ['tax', 10_000],
        ], array_slice($this->lines($folio), 6));
    }

    public function test_the_booking_engine_quotes_what_will_be_posted(): void
    {
        $this->scope($this->service, null, ['booking_engine']);

        $this->withoutVite();
        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-11&adults=2")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('offers.0.plans.0.subtotal_minor', 1_000_000)
                ->where('offers.0.plans.0.total_minor', 1_100_000)
                ->has('offers.0.plans.0.tax_lines', 1)
                ->where('offers.0.plans.0.tax_lines.0.code', 'PB1'));

        // Staff see the same stay totals for a booking from the engine.
        $this->assertSame(1_100_000, (int) $this->book('booking_engine')->fresh()->estimated_total_minor);
    }
}
