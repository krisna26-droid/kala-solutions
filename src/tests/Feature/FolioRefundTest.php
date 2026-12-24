<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CashShift;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\CashShiftService;
use App\Services\Finance\FolioService;
use App\Services\Operations\FrontDeskService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * A folio in credit (a deposit larger than the stay after an early departure or a shortened stay,
 * or a late online payment on a closed folio) could not be settled: check-out refused it as an
 * "unpaid balance" and staff had no way to record money handed back. Finance can now refund a
 * credit by cash (out of their own drawer), EDC or bank transfer, never more than the credit,
 * and check-out names a credit for what it is.
 */
class FolioRefundTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'folio-refund-token';

    private Tenant $tenant;

    private Property $property;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Refund Co', 'slug' => 'kala-refund-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Lovina',
            'code' => 'RF' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);

        $this->owner = new User;
        $this->owner->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->owner, 'owner');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** An in-house stay whose folio holds a 1,000,000 charge and a 1,500,000 EDC deposit: 500,000 in credit. */
    private function stayInCredit(string $status = 'checked_in'): Folio
    {
        return $this->asTenant(function () use ($status): Folio {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Kadek', 'last_name' => 'Credit', 'email' => 'kadek@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => $this->property->code . '-' . Str::upper(Str::random(8)),
                'primary_guest_id' => $guest->id,
                'status' => $status,
                'check_in_date' => '2026-12-09',
                'check_out_date' => '2026-12-10',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 1_000_000,
                'source' => 'direct',
            ]);
            $folios = app(FolioService::class);
            $folio = $folios->getOrCreatePrimaryFolio($reservation);
            $folios->postAddonCharge($folio, 'Room 9 Dec', 1_000_000, '2026-12-09', false);
            $folios->recordPayment($folio, 'edc', 1_500_000, '2026-12-09');

            return $folio->fresh();
        });
    }

    private function openShift(int $openingCash = 2_000_000): CashShift
    {
        return $this->asTenant(fn () => app(CashShiftService::class)->openShift($this->property, $this->owner->id, $openingCash));
    }

    private function refund(Folio $folio, array $payload)
    {
        return $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/folios/{$folio->id}/refunds", ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function balanceOf(Folio $folio): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->sum('amount_minor');
    }

    private function entryCount(Folio $folio): int
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->count();
    }

    public function test_a_credit_is_refunded_in_cash_out_of_the_drawer(): void
    {
        $folio = $this->stayInCredit();
        $shift = $this->openShift();

        $this->refund($folio, ['method' => 'cash', 'amount_minor' => 500_000, 'note' => 'Deposit returned at the desk'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(0, $this->balanceOf($folio));
        $entry = FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'refund_cash')->firstOrFail();
        $this->assertSame(500_000, (int) $entry->amount_minor);
        $this->assertSame($shift->id, (int) $entry->cash_shift_id);
        $this->assertSame($this->owner->id, (int) $entry->posted_by_user_id);

        // The drawer now expects the cash that left it.
        $closed = $this->asTenant(fn () => app(CashShiftService::class)->closeShift($shift, 1_500_000));
        $this->assertSame(1_500_000, (int) $closed->expected_cash_minor);
        $this->assertSame(0, (int) $closed->variance_minor);

        // What the guest paid is net of the money handed back.
        $reservation = Reservation::withoutGlobalScopes()->findOrFail($folio->reservation_id);
        $this->assertSame(1_000_000, $this->asTenant(fn () => ReservationTotals::for($reservation))['paid_minor']);
    }

    public function test_a_refund_never_exceeds_the_credit(): void
    {
        $folio = $this->stayInCredit();
        $before = $this->entryCount($folio);

        $this->refund($folio, ['method' => 'edc', 'amount_minor' => 600_000, 'note' => 'Too much'])
            ->assertSessionHasErrors('amount_minor');

        $this->assertSame($before, $this->entryCount($folio));
        $this->assertSame(-500_000, $this->balanceOf($folio));
    }

    public function test_a_folio_that_owes_nothing_back_takes_no_refund(): void
    {
        $folio = $this->stayInCredit();
        $this->asTenant(fn () => app(FolioService::class)->postAddonCharge($folio, 'Dinner', 500_000, '2026-12-09', false));

        $this->refund($folio, ['method' => 'edc', 'amount_minor' => 1, 'note' => 'Nothing to return'])
            ->assertSessionHasErrors('amount_minor');

        $this->assertSame(0, $this->balanceOf($folio));
    }

    public function test_a_cash_refund_needs_an_open_drawer(): void
    {
        $folio = $this->stayInCredit();
        $before = $this->entryCount($folio);

        $this->refund($folio, ['method' => 'cash', 'amount_minor' => 500_000, 'note' => 'No drawer open'])
            ->assertSessionHas('error');

        $this->assertSame($before, $this->entryCount($folio));
    }

    public function test_a_credit_on_a_closed_folio_can_still_be_refunded(): void
    {
        $folio = $this->stayInCredit('checked_out');
        Folio::withoutGlobalScopes()->whereKey($folio->id)->update(['status' => 'closed']);

        $this->refund($folio, ['method' => 'transfer', 'amount_minor' => 500_000, 'note' => 'Late payment sent back by bank transfer'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(0, $this->balanceOf($folio));
        $this->assertSame('closed', Folio::withoutGlobalScopes()->whereKey($folio->id)->value('status'));
        $this->assertSame(1, FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'refund_transfer')->count());
    }

    public function test_check_out_names_the_credit_and_goes_through_once_it_is_refunded(): void
    {
        $folio = $this->stayInCredit();
        $reservation = Reservation::withoutGlobalScopes()->findOrFail($folio->reservation_id);

        try {
            $this->asTenant(fn () => app(FrontDeskService::class)->checkOut($reservation, $this->owner->id));
            $this->fail('Check-out should not go through while the guest is owed money.');
        } catch (\RuntimeException $e) {
            // The service answers in the app's default language (English) outside a staff request.
            $this->assertStringContainsString('credit', $e->getMessage());
            $this->assertStringContainsString('500000', $e->getMessage());
        }

        $this->refund($folio, ['method' => 'edc', 'amount_minor' => 500_000, 'note' => 'Returned to the card'])->assertSessionHasNoErrors();

        $this->asTenant(fn () => app(FrontDeskService::class)->checkOut($reservation->fresh(), $this->owner->id));
        $this->assertSame('checked_out', Reservation::withoutGlobalScopes()->whereKey($reservation->id)->value('status'));
    }

    public function test_folio_page_offers_a_refund_only_for_a_credit(): void
    {
        $inCredit = $this->stayInCredit();
        $settled = $this->stayInCredit();
        $this->asTenant(fn () => app(FolioService::class)->postAddonCharge($settled, 'Dinner', 500_000, '2026-12-09', false));

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$inCredit->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('folio.credit_minor', 500_000));

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$settled->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('folio.credit_minor', 0));
    }
}
