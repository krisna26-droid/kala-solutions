<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C4.4a: owners and managers set up the property's taxes and service charges in Settings,
 * choose whether prices already include them (nett) or not (++), and see a worked example.
 */
class TaxRuleSettingsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'tax-settings-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private ?Room $room = null;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Tax Co', 'slug' => 'kala-tax-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'TX' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        // Each taxed charge books its own one-night stay, so keep enough rooms for several per test.
        foreach (['101', '102', '103'] as $number) {
            $room = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $number,
            ]);
            $this->room ??= $room;
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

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

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function submit(string $uri, array $payload = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function rules(): \Illuminate\Support\Collection
    {
        return TaxRule::withoutGlobalScopes()->where('property_id', $this->property->id)->orderBy('calculation_order')->get();
    }

    /** Posts a taxed add-on of the given amount to a fresh folio and returns its entries by type. */
    private function postTaxedCharge(int $amount): array
    {
        return $this->asTenant(function () use ($amount): array {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => 'Tax']);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-11'),
                [['room_type_id' => $this->deluxe->id]],
            );
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            app(FolioService::class)->postAddonCharge($folio, 'Dinner', $amount, '2026-12-10', true);

            return FolioEntry::query()->where('folio_id', $folio->id)->orderBy('id')->get()
                ->map(fn (FolioEntry $e): array => [$e->entry_type, (int) $e->amount_minor])
                ->all();
        });
    }

    private function balinese(): void
    {
        $this->submit('/settings/tax-rules', [
            'code' => 'svc', 'name' => 'Service Charge', 'kind' => 'service_charge',
            'rate_percent' => '10', 'calculation_order' => 1, 'is_compound' => false,
        ])->assertSessionHasNoErrors();
        $this->submit('/settings/tax-rules', [
            'code' => 'PB1', 'name' => 'PB1', 'kind' => 'tax',
            'rate_percent' => '10', 'calculation_order' => 2, 'is_compound' => true,
        ])->assertSessionHasNoErrors();
    }

    public function test_owner_adds_service_charge_and_compound_pb1_and_new_charges_use_them(): void
    {
        $this->balinese();

        $rules = $this->rules();
        $this->assertSame(['SVC', 'PB1'], $rules->pluck('code')->all());
        $this->assertSame([1000, 1000], $rules->pluck('rate_bps')->all());
        $this->assertSame(['service_charge', 'tax'], $rules->pluck('kind')->all());
        $this->assertSame([false, true], $rules->pluck('is_compound')->all());

        // ++ pricing: 1,000,000 + 10% service (100,000) + 10% PB1 on 1,100,000 (110,000).
        $this->assertSame(
            [['addon', 1_000_000], ['service_charge', 100_000], ['tax', 110_000]],
            $this->postTaxedCharge(1_000_000),
        );

        $this->assertSame(2, AuditLog::withoutGlobalScopes()->where('action', 'settings.tax_rule_created')->count());
    }

    public function test_line_type_follows_the_kind_not_the_code(): void
    {
        $this->submit('/settings/tax-rules', [
            'code' => 'SERVICE', 'name' => 'Service', 'kind' => 'service_charge',
            'rate_percent' => '5', 'calculation_order' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame([['addon', 200_000], ['service_charge', 10_000]], $this->postTaxedCharge(200_000));
    }

    public function test_fractional_rates_are_stored_in_basis_points(): void
    {
        $this->submit('/settings/tax-rules', [
            'code' => 'SVC', 'name' => 'Service', 'kind' => 'service_charge',
            'rate_percent' => '10.5', 'calculation_order' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1050, $this->rules()->first()->rate_bps);
    }

    public function test_bali_preset_creates_the_standard_pair_once(): void
    {
        $this->submit('/settings/tax-rules/bali-preset')->assertSessionHasNoErrors();

        $rules = $this->rules();
        $this->assertSame(['SVC', 'PB1'], $rules->pluck('code')->all());
        $this->assertSame([false, true], $rules->pluck('is_compound')->all());

        $this->submit('/settings/tax-rules/bali-preset')->assertSessionHasErrors('preset');
        $this->assertCount(2, $this->rules());
    }

    public function test_nett_pricing_makes_every_rule_inclusive_including_later_ones(): void
    {
        $this->submit('/settings/tax-rules', [
            'code' => 'SVC', 'name' => 'Service', 'kind' => 'service_charge', 'rate_percent' => '10', 'calculation_order' => 1,
        ]);

        $this->submit('/settings/tax-mode', ['prices_include_tax' => true])->assertSessionHasNoErrors();
        $this->assertTrue((bool) Property::withoutGlobalScopes()->find($this->property->id)->prices_include_tax);

        $this->submit('/settings/tax-rules', [
            'code' => 'PB1', 'name' => 'PB1', 'kind' => 'tax', 'rate_percent' => '10', 'calculation_order' => 2, 'is_compound' => true,
        ]);

        $this->assertSame([true, true], $this->rules()->pluck('is_inclusive')->all());

        // Nett: the 1,210,000 the guest pays already contains 100,000 service and 110,000 PB1.
        $this->assertSame(
            [['addon', 1_000_000], ['service_charge', 100_000], ['tax', 110_000]],
            $this->postTaxedCharge(1_210_000),
        );

        $this->submit('/settings/tax-mode', ['prices_include_tax' => false])->assertSessionHasNoErrors();
        $this->assertSame([false, false], $this->rules()->pluck('is_inclusive')->all());
    }

    public function test_editing_and_deactivating_only_affect_new_charges(): void
    {
        $this->balinese();
        $before = $this->postTaxedCharge(1_000_000);

        $pb1 = $this->rules()->firstWhere('code', 'PB1');
        $this->submit("/settings/tax-rules/{$pb1->id}", [
            'name' => 'PB1 Badung', 'kind' => 'tax', 'rate_percent' => '11', 'calculation_order' => 2, 'is_compound' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1100, $pb1->fresh()->rate_bps);
        $this->assertSame('PB1', $pb1->fresh()->code);

        $svc = $this->rules()->firstWhere('code', 'SVC');
        $this->submit("/settings/tax-rules/{$svc->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse($svc->fresh()->is_active);

        // Only PB1 at 11% applies now; the earlier folio is untouched.
        $this->assertSame([['addon', 1_000_000], ['tax', 110_000]], $this->postTaxedCharge(1_000_000));
        $this->assertSame([['addon', 1_000_000], ['service_charge', 100_000], ['tax', 110_000]], $before);
        $this->assertSame(3, FolioEntry::withoutGlobalScopes()->where('entry_type', '!=', 'addon')->count());

        $this->submit("/settings/tax-rules/{$svc->id}/toggle")->assertSessionHasNoErrors();
        $this->assertTrue($svc->fresh()->is_active);
    }

    public function test_invalid_rules_are_rejected(): void
    {
        $this->balinese();

        $this->submit('/settings/tax-rules', ['code' => 'pb1', 'name' => 'Dup', 'kind' => 'tax', 'rate_percent' => '5', 'calculation_order' => 3])
            ->assertSessionHasErrors('code');
        $this->submit('/settings/tax-rules', ['code' => 'BIG', 'name' => 'Too big', 'kind' => 'tax', 'rate_percent' => '120', 'calculation_order' => 3])
            ->assertSessionHasErrors('rate_percent');
        $this->submit('/settings/tax-rules', ['code' => 'ZERO', 'name' => 'Zero', 'kind' => 'tax', 'rate_percent' => '0', 'calculation_order' => 3])
            ->assertSessionHasErrors('rate_percent');
        $this->submit('/settings/tax-rules', ['code' => 'ODD', 'name' => 'Odd', 'kind' => 'vat', 'rate_percent' => '5', 'calculation_order' => 3])
            ->assertSessionHasErrors('kind');

        $this->assertCount(2, $this->rules());
    }

    public function test_front_desk_cannot_change_taxes(): void
    {
        $frontDesk = $this->staff('front_desk');

        $this->submit('/settings/tax-rules', ['code' => 'SVC', 'name' => 'S', 'kind' => 'service_charge', 'rate_percent' => '10', 'calculation_order' => 1], $frontDesk)
            ->assertForbidden();
        $this->submit('/settings/tax-mode', ['prices_include_tax' => true], $frontDesk)->assertForbidden();

        $this->assertCount(0, $this->rules());
    }

    public function test_rules_of_another_property_cannot_be_changed(): void
    {
        $other = Property::create(['tenant_id' => $this->tenant->id, 'name' => 'Kala Canggu', 'code' => 'TY' . Str::upper(Str::random(3)), 'current_business_date' => '2026-12-10']);
        $foreign = TaxRule::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $other->id, 'code' => 'PB1', 'name' => 'PB1', 'rate_bps' => 1000,
        ]);

        $this->submit("/settings/tax-rules/{$foreign->id}", ['name' => 'Hijack', 'kind' => 'tax', 'rate_percent' => '50', 'calculation_order' => 1])
            ->assertNotFound();
        $this->submit("/settings/tax-rules/{$foreign->id}/toggle")->assertNotFound();

        $this->assertSame(1000, $foreign->fresh()->rate_bps);
        $this->assertTrue($foreign->fresh()->is_active);
    }

    public function test_settings_page_lists_the_rules_with_a_worked_example(): void
    {
        $this->balinese();

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Settings/Index')
                ->where('taxSettings.prices_include_tax', false)
                ->has('taxSettings.rules', 2)
                ->where('taxSettings.rules.0.code', 'SVC')
                ->where('taxSettings.rules.0.rate_percent', 10)
                ->where('taxSettings.rules.1.is_compound', true)
                ->where('taxSettings.example.base_minor', 1_000_000)
                ->where('taxSettings.example.net_minor', 1_000_000)
                ->where('taxSettings.example.total_minor', 1_210_000)
                ->has('taxSettings.example.lines', 2));
    }

    public function test_rules_created_before_this_feature_keep_their_service_charge_line(): void
    {
        // Seeded or older rules have no kind; the SVC code convention still maps to a service charge.
        TaxRule::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'code' => 'SVC', 'name' => 'Service', 'rate_bps' => 1000,
        ]);

        $this->assertSame('service_charge', $this->rules()->first()->kind);
        $this->assertSame([['addon', 100_000], ['service_charge', 10_000]], $this->postTaxedCharge(100_000));
    }
}
