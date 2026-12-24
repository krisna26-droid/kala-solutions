<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentTransaction;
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
 * Check-out closes every folio of the stay, but staff could still post charges and payments, move
 * entries, split and send payment links on a closed folio, silently changing an invoice that was
 * final (and leaving it "closed" with a balance). A closed folio now only takes reversals, so a
 * mistake can still be corrected with an audit trail; late online payments stay recorded as credit.
 */
class ClosedFolioTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'closed-folio-token';

    private Tenant $tenant;

    private Property $property;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Closed Co', 'slug' => 'kala-closed-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'CF' . Str::upper(Str::random(3)),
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

    /**
     * A checked-out stay: a closed, fully paid master folio with a minibar charge on it, and a
     * second folio that is still open (only used to try moving entries across).
     *
     * @return array{0: Folio, 1: FolioEntry, 2: Folio, 3: FolioEntry}
     */
    private function checkedOutStay(): array
    {
        return app(TenantContext::class)->runAs($this->tenant, function (): array {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => 'Closed', 'email' => 'wayan@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => $this->property->code . '-' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id,
                'status' => 'checked_in',
                'check_in_date' => '2026-12-08',
                'check_out_date' => '2026-12-10',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 2_000_000,
                'source' => 'direct',
            ]);
            $service = app(FolioService::class);
            $master = $service->getOrCreatePrimaryFolio($reservation);
            $charge = $service->postAddonCharge($master, 'Minibar', 200_000, '2026-12-09', false)[0];
            $service->recordPayment($master, 'edc', 200_000, '2026-12-10');

            $second = $service->createSplitFolio($reservation);
            $secondCharge = $service->postAddonCharge($second, 'Laundry', 50_000, '2026-12-09', false)[0];

            $reservation->forceFill(['status' => 'checked_out'])->save();
            $master->forceFill(['status' => 'closed'])->save();

            return [$master->fresh(), $charge, $second->fresh(), $secondCharge];
        });
    }

    private function submit(string $uri, array $payload = [])
    {
        return $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function entryCount(Folio $folio): int
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->count();
    }

    /** Read outside any tenant context, so it must not go through the fail-closed tenant scope. */
    private function balanceOf(Folio $folio): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->sum('amount_minor');
    }

    public function test_a_closed_folio_takes_no_new_charges_or_payments(): void
    {
        [$closed] = $this->checkedOutStay();
        $before = $this->entryCount($closed);

        $this->submit("/folios/{$closed->id}/charges", ['description' => 'Spa', 'amount_minor' => 300_000])
            ->assertSessionHas('error');
        $this->submit("/folios/{$closed->id}/payments", ['method' => 'edc', 'amount_minor' => 100_000])
            ->assertSessionHas('error');

        $this->assertSame($before, $this->entryCount($closed));
        $this->assertSame(0, $this->balanceOf($closed));
        $this->assertSame('closed', $closed->fresh()->status);
    }

    public function test_a_closed_folio_gets_no_new_payment_link(): void
    {
        [$closed] = $this->checkedOutStay();

        $this->submit("/folios/{$closed->id}/payment-links", ['provider' => 'xendit', 'amount_minor' => 100_000])
            ->assertSessionHas('error');

        $this->assertSame(0, PaymentTransaction::withoutGlobalScopes()->where('folio_id', $closed->id)->count());
    }

    public function test_entries_cannot_be_moved_into_or_out_of_a_closed_folio(): void
    {
        [$closed, $closedCharge, $open, $openCharge] = $this->checkedOutStay();
        $closedBefore = $this->entryCount($closed);
        $openBefore = $this->entryCount($open);

        $this->submit("/folios/entries/{$closedCharge->id}/transfer", ['target_folio_id' => $open->id])
            ->assertSessionHas('error');
        $this->submit("/folios/entries/{$openCharge->id}/transfer", ['target_folio_id' => $closed->id])
            ->assertSessionHas('error');

        $this->assertSame($closedBefore, $this->entryCount($closed));
        $this->assertSame($openBefore, $this->entryCount($open));
    }

    public function test_a_checked_out_stay_cannot_be_split_again(): void
    {
        [$closed] = $this->checkedOutStay();
        $folios = Folio::withoutGlobalScopes()->where('reservation_id', $closed->reservation_id)->count();

        $this->submit("/folios/{$closed->id}/split")->assertSessionHas('error');

        $this->assertSame($folios, Folio::withoutGlobalScopes()->where('reservation_id', $closed->reservation_id)->count());
    }

    public function test_a_closed_folio_can_still_be_corrected_by_reversal(): void
    {
        [$closed, $closedCharge] = $this->checkedOutStay();
        $before = $this->entryCount($closed);

        $this->submit("/folio-entries/{$closedCharge->id}/reverse", ['reason' => 'Minibar charged to the wrong guest'])
            ->assertSessionHas('success');

        $this->assertSame($before + 1, $this->entryCount($closed));
        $this->assertSame(-200_000, $this->balanceOf($closed));
        $this->assertSame('closed', $closed->fresh()->status);
    }

    public function test_folio_page_says_whether_new_postings_are_allowed(): void
    {
        [$closed, , $open] = $this->checkedOutStay();

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$closed->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Folios/Show')
                ->where('folio.can_post', false));

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$open->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('folio.can_post', true));
    }

    public function test_refusals_follow_the_language_the_staff_picked(): void
    {
        [$closed] = $this->checkedOutStay();
        $post = fn (string $locale, string $uri, array $payload) => $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);

        $post('en', "/folios/{$closed->id}/charges", ['description' => 'Spa', 'amount_minor' => 300_000])
            ->assertSessionHas('error', "Folio {$closed->folio_number} was closed at check-out. Corrections only go through a reversal.");
        $post('id', "/folios/{$closed->id}/charges", ['description' => 'Spa', 'amount_minor' => 300_000])
            ->assertSessionHas('error', "Folio {$closed->folio_number} sudah ditutup saat check-out. Koreksi hanya bisa lewat reversal.");
        $post('en', "/folios/{$closed->id}/payment-links", ['provider' => 'xendit', 'amount_minor' => 100_000])
            ->assertSessionHas('error', "Folio {$closed->folio_number} was closed at check-out, so no new payment link can be made.");
    }
}
