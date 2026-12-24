<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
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
 * C4.2: discounts. The only way to give a guest money off was to reverse a charge and re-type it
 * lower, losing why and leaving the service charge and tax on the full price. Finance staff can now
 * discount a charge line by a percentage or an amount with a mandatory reason: the discount line
 * and matching reductions of the line's own service charge and tax are posted together, audited,
 * and undone together.
 */
class FolioDiscountTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'folio-discount-token';

    private Tenant $tenant;

    private Property $property;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Discount Co', 'slug' => 'kala-discount-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Lovina',
            'code' => 'DC' . Str::upper(Str::random(3)),
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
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
        $this->manager = $this->staff('manager');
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

    /**
     * An in-house stay whose folio holds a Spa charge of 1,000,000 plus its 100,000 service charge.
     *
     * @return array{0: Folio, 1: FolioEntry, 2: FolioEntry}
     */
    private function folioWithSpa(): array
    {
        return $this->asTenant(function (): array {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Gede', 'last_name' => 'Discount', 'email' => 'gede@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => $this->property->code . '-' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id,
                'status' => 'checked_in',
                'check_in_date' => '2026-12-08',
                'check_out_date' => '2026-12-11',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 3_000_000,
                'source' => 'direct',
            ]);
            $service = app(FolioService::class);
            $folio = $service->getOrCreatePrimaryFolio($reservation);
            [$spa, $svc] = $service->postAddonCharge($folio, 'Spa', 1_000_000, '2026-12-09', true);

            return [$folio, $spa, $svc];
        });
    }

    private function send(string $uri, array $payload = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->manager)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function discount(FolioEntry $entry, string $type, string|int $value, string $reason = 'Loyal returning guest', ?User $as = null)
    {
        return $this->send("/folio-entries/{$entry->id}/discount", ['type' => $type, 'value' => $value, 'reason' => $reason], $as);
    }

    private function balance(Folio $folio): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->sum('amount_minor');
    }

    /** @return \Illuminate\Support\Collection<int, FolioEntry> */
    private function entries(Folio $folio)
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->orderBy('id')->get();
    }

    public function test_service_charge_lines_are_linked_to_the_charge_they_belong_to(): void
    {
        [, $spa, $svc] = $this->folioWithSpa();

        $this->assertSame('service_charge', $svc->entry_type);
        $this->assertSame((int) $spa->id, (int) $svc->fresh()->parent_entry_id);
        $this->assertNull($spa->fresh()->parent_entry_id);
    }

    public function test_a_percentage_discount_also_reduces_the_service_charge(): void
    {
        [$folio, $spa] = $this->folioWithSpa();

        $this->discount($spa, 'percent', '10')->assertSessionHasNoErrors()->assertSessionHas('success');

        $discount = $this->entries($folio)->firstWhere('entry_type', 'discount');
        $this->assertSame(-100_000, (int) $discount->amount_minor);
        $this->assertSame((int) $spa->id, (int) $discount->parent_entry_id);
        $this->assertSame('Loyal returning guest', $discount->reason);
        $this->assertSame((int) $this->manager->id, (int) $discount->posted_by_user_id);

        $svcCut = $this->entries($folio)->where('parent_entry_id', $discount->id)->sole();
        $this->assertSame('service_charge', $svcCut->entry_type);
        $this->assertSame(-10_000, (int) $svcCut->amount_minor);

        $this->assertSame(990_000, $this->balance($folio));

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'folio.discount_posted')->sole();
        $this->assertSame('Loyal returning guest', $audit->metadata['reason']);
        $this->assertSame(-100_000, (int) $audit->metadata['amount_minor']);
    }

    public function test_discounts_never_exceed_what_is_left_of_the_line(): void
    {
        [$folio, $spa] = $this->folioWithSpa();

        $this->discount($spa, 'amount', 250_000)->assertSessionHasNoErrors();
        $this->assertSame(825_000, $this->balance($folio));

        // 750,000 of the line is left: 800,000 or 80% of the original price is too much.
        $this->discount($spa, 'amount', 800_000)->assertSessionHasErrors('value');
        $this->discount($spa, 'percent', '80')->assertSessionHasErrors('value');
        $this->discount($spa, 'amount', 750_000)->assertSessionHasNoErrors();

        $this->assertSame(0, $this->balance($folio));
        $this->discount($spa, 'amount', 1)->assertSessionHasErrors('value');
    }

    public function test_invalid_discounts_are_refused(): void
    {
        [$folio, $spa, $svc] = $this->folioWithSpa();
        $payment = $this->asTenant(fn () => app(FolioService::class)->recordPayment($folio, 'edc', 100_000, '2026-12-10'));

        $this->discount($spa, 'percent', '10', '')->assertSessionHasErrors('reason');
        $this->discount($spa, 'percent', '0')->assertSessionHasErrors('value');
        $this->discount($spa, 'percent', '101')->assertSessionHasErrors('value');
        $this->discount($spa, 'amount', '12.5')->assertSessionHasErrors('value');
        $this->discount($spa, 'bogus', '10')->assertSessionHasErrors('type');

        // Only charges themselves: not their service charge, not a payment.
        $this->discount($svc, 'percent', '10')->assertSessionHasErrors('entry');
        $this->discount($payment, 'percent', '10')->assertSessionHasErrors('entry');

        $folio->forceFill(['status' => 'closed'])->save();
        $this->discount($spa, 'percent', '10')->assertSessionHasErrors('entry');

        $this->assertSame(0, $this->entries($folio)->where('entry_type', 'discount')->count());
    }

    public function test_reversing_a_discount_undoes_it_completely(): void
    {
        [$folio, $spa] = $this->folioWithSpa();
        $this->discount($spa, 'percent', '10')->assertSessionHasNoErrors();
        $discount = $this->entries($folio)->firstWhere('entry_type', 'discount');
        $svcCut = $this->entries($folio)->where('parent_entry_id', $discount->id)->sole();

        // While discounted the line can neither be reversed nor moved, and the cut cannot go alone.
        $this->send("/folio-entries/{$spa->id}/reverse", ['reason' => 'Wrong guest'])->assertSessionHas('error');
        $this->send("/folio-entries/{$svcCut->id}/reverse", ['reason' => 'Oops'])->assertSessionHas('error');

        $this->send("/folio-entries/{$discount->id}/reverse", ['reason' => 'Manager withdrew it'])->assertSessionHas('success');
        $this->assertSame(1_100_000, $this->balance($folio));
        $this->assertTrue(FolioEntry::withoutGlobalScopes()->where('reversed_entry_id', $svcCut->id)->exists());

        // With the discount gone the line can be discounted or reversed again.
        $this->send("/folio-entries/{$spa->id}/reverse", ['reason' => 'Wrong guest'])->assertSessionHas('success');
    }

    public function test_front_desk_cannot_discount(): void
    {
        [$folio, $spa] = $this->folioWithSpa();

        $this->discount($spa, 'percent', '50', 'Friend of mine', $this->staff('front_desk'))->assertForbidden();

        $this->assertSame(1_100_000, $this->balance($folio));
    }

    public function test_pages_show_discounts_as_charges_not_payments(): void
    {
        [$folio, $spa, $svc] = $this->folioWithSpa();
        $this->discount($spa, 'amount', 100_000)->assertSessionHasNoErrors();
        $reservationId = $folio->reservation_id;

        $this->actingAs($this->manager)->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$folio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entries.0.id', $spa->id)
                ->where('entries.0.discountable_minor', 900_000)
                ->where('entries.1.id', $svc->id)
                ->where('entries.1.discountable_minor', null)
                ->where('entries.1.parent_entry_id', $spa->id));

        $this->actingAs($this->manager)->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservationId}/check-out")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('folios.0.charges_minor', 990_000)
                ->where('folios.0.payments_minor', 0)
                ->where('folios.0.balance_minor', 990_000));
    }

    public function test_refusals_follow_the_language_the_staff_picked(): void
    {
        [, $spa] = $this->folioWithSpa();
        $post = fn (string $locale, string $uri, array $payload) => $this->actingAs($this->manager)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);

        $post('en', "/folio-entries/{$spa->id}/discount", ['type' => 'amount', 'value' => 1_200_000, 'reason' => 'Loyal guest'])
            ->assertSessionHasErrors(['value' => 'The discount is more than what is left of this line (1000000).']);
        $post('id', "/folio-entries/{$spa->id}/discount", ['type' => 'amount', 'value' => 1_200_000, 'reason' => 'Loyal guest'])
            ->assertSessionHasErrors(['value' => 'Diskon melebihi sisa baris ini (1000000).']);
        $post('en', "/folio-entries/{$spa->id}/discount", ['type' => 'percent', 'value' => '101', 'reason' => 'Loyal guest'])
            ->assertSessionHasErrors(['value' => 'A percentage discount must be above 0 and at most 100, with up to two decimals.']);

        $post('en', "/folio-entries/{$spa->id}/discount", ['type' => 'percent', 'value' => '10', 'reason' => 'Loyal guest'])
            ->assertSessionHasNoErrors();
        $post('en', "/folio-entries/{$spa->id}/reverse", ['reason' => 'Wrong guest'])
            ->assertSessionHas('error', 'This line still has a discount. Reverse the discount first.');
        $post('id', "/folio-entries/{$spa->id}/reverse", ['reason' => 'Wrong guest'])
            ->assertSessionHas('error', 'Baris ini masih punya diskon. Batalkan (reverse) diskonnya dulu.');
    }
}
