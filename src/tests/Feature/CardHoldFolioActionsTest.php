<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\CardHoldService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Card holds (Xendit manual capture) were complete in the service layer but staff had no way to
 * use them: no page asked for a hold, captured it at check-out, released it, or refunded a
 * collected payment. Finance can now do all four from the folio page, which also says when a
 * hold is about to expire (holds are only warned about, never captured automatically).
 */
class CardHoldFolioActionsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'card-hold-token';

    private Tenant $tenant;

    private Property $property;

    private Folio $folio;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Hold Desk', 'slug' => 'kala-hold-desk-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Seminyak',
            'code' => 'CH' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        // Simulated Xendit: the whole hold flow runs without calling the network.
        PropertyPaymentGateway::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'provider' => 'xendit',
            'mode' => 'simulated',
            'is_active' => true,
        ]);
        $this->folio = $this->stayFolio($this->property);
        $this->finance = $this->staffWithRole('finance');
    }

    private function staffWithRole(string $role): User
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

    /** An in-house stay owing 2,000,000. */
    private function stayFolio(Property $property): Folio
    {
        $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ayu', 'last_name' => 'Hold', 'email' => 'ayu.hold@guest.test']);
        $code = $property->code . '-' . Str::upper(Str::random(8));
        $reservation = Reservation::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'confirmation_code' => $code,
            'primary_guest_id' => $guest->id,
            'status' => 'checked_in',
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-12',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 2_000_000,
            'source' => 'direct',
        ]);
        $folio = Folio::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'reservation_id' => $reservation->id,
            'folio_number' => 'FOL-' . $code,
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);
        FolioEntry::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'folio_id' => $folio->id,
            'business_date' => '2026-12-10',
            'entry_type' => 'room_charge',
            'description' => 'Room Charge',
            'amount_minor' => 2_000_000,
            'currency_code' => 'IDR',
        ]);

        return $folio;
    }

    /** A hold the guest has already authorized on their card. */
    private function authorizedHold(int $amountMinor = 1_000_000, ?Folio $folio = null): PaymentTransaction
    {
        return app(TenantContext::class)->runAs($this->tenant, function () use ($amountMinor, $folio): PaymentTransaction {
            $holds = app(CardHoldService::class);
            $tx = $holds->requestHold($folio ?? $this->folio, $amountMinor, 'deposit', ['name' => 'Ayu Hold']);

            return $holds->markAuthorized($tx, 'py-' . Str::random(12), 'pr-' . Str::random(12), $amountMinor);
        });
    }

    private function asStaff(User $user, string $uri, array $payload = [])
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function balance(): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $this->folio->id)->sum('amount_minor');
    }

    private function tx(PaymentTransaction $tx): PaymentTransaction
    {
        return PaymentTransaction::withoutGlobalScopes()->findOrFail($tx->id);
    }

    public function test_finance_asks_the_guest_for_a_card_hold(): void
    {
        $response = $this->asStaff($this->finance, "/folios/{$this->folio->id}/card-holds", ['amount_minor' => 1_500_000, 'purpose' => 'deposit'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $hold = PaymentTransaction::withoutGlobalScopes()->where('folio_id', $this->folio->id)->where('capture_method', 'manual')->firstOrFail();
        $this->assertSame('pending', $hold->status);
        $this->assertSame(1_500_000, (int) $hold->amount_minor);
        $this->assertSame('deposit', $hold->purpose);
        $this->assertNotEmpty($hold->checkout_url);
        // Staff get the link to send to the guest.
        $this->assertStringContainsString((string) $hold->checkout_url, (string) $response->getSession()->get('success'));
        // Asking for a hold charges nothing yet.
        $this->assertSame(2_000_000, $this->balance());
    }

    public function test_finance_captures_part_of_an_authorized_hold(): void
    {
        $hold = $this->authorizedHold(1_000_000);

        $this->asStaff($this->finance, "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 400_000])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('captured', $this->tx($hold)->status);
        $this->assertSame(400_000, (int) $this->tx($hold)->captured_amount_minor);
        $this->assertSame(1_600_000, $this->balance());
    }

    public function test_a_capture_above_the_authorized_amount_changes_nothing(): void
    {
        $hold = $this->authorizedHold(1_000_000);

        $this->asStaff($this->finance, "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 1_000_001])
            ->assertSessionHasErrors('amount_minor');

        $this->assertSame('authorized', $this->tx($hold)->status);
        $this->assertSame(2_000_000, $this->balance());
    }

    public function test_finance_releases_a_hold_back_to_the_guest(): void
    {
        $hold = $this->authorizedHold();

        $this->asStaff($this->finance, "/folios/{$this->folio->id}/card-holds/{$hold->id}/release")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('canceled', $this->tx($hold)->status);
        $this->assertSame(2_000_000, $this->balance());
    }

    public function test_finance_refunds_part_of_a_captured_payment(): void
    {
        $hold = $this->authorizedHold(1_000_000);
        $this->asStaff($this->finance, "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 1_000_000]);

        $this->asStaff($this->finance, "/folios/{$this->folio->id}/online-payments/{$hold->id}/refund", ['amount_minor' => 250_000, 'reason' => 'Minibar charge disputed'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $refund = PaymentRefund::withoutGlobalScopes()->where('payment_transaction_id', $hold->id)->firstOrFail();
        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->status);
        $this->assertSame('partially_refunded', $this->tx($hold)->status);
        $this->assertSame(2_000_000 - 1_000_000 + 250_000, $this->balance());

        // Never more than what is left to refund.
        $this->asStaff($this->finance, "/folios/{$this->folio->id}/online-payments/{$hold->id}/refund", ['amount_minor' => 750_001, 'reason' => 'Too much'])
            ->assertSessionHasErrors('amount_minor');
    }

    public function test_front_desk_cannot_touch_card_holds(): void
    {
        $hold = $this->authorizedHold();
        $frontDesk = $this->staffWithRole('front_desk');

        $this->asStaff($frontDesk, "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 100_000])->assertForbidden();
        $this->asStaff($frontDesk, "/folios/{$this->folio->id}/card-holds/{$hold->id}/release")->assertForbidden();

        $this->assertSame('authorized', $this->tx($hold)->status);
    }

    public function test_a_hold_of_another_folio_is_not_found(): void
    {
        $other = $this->stayFolio($this->property);
        $hold = $this->authorizedHold(1_000_000, $other);

        $this->asStaff($this->finance, "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 100_000])->assertNotFound();
        $this->asStaff($this->finance, "/folios/{$this->folio->id}/card-holds/{$hold->id}/release")->assertNotFound();

        $this->assertSame('authorized', $this->tx($hold)->status);
    }

    public function test_folio_page_warns_about_a_hold_about_to_expire(): void
    {
        $soon = $this->authorizedHold(1_000_000);
        PaymentTransaction::withoutGlobalScopes()->whereKey($soon->id)->update(['authorization_expires_at' => now()->addHours(6)]);
        $later = $this->authorizedHold(500_000);

        $this->actingAs($this->finance)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$this->folio->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('paymentLinks', fn ($links) => collect($links)->firstWhere('id', $soon->id)['expires_soon'] === true
                    && collect($links)->firstWhere('id', $soon->id)['can_capture'] === true
                    && collect($links)->firstWhere('id', $later->id)['expires_soon'] === false
                    && collect($links)->firstWhere('id', $later->id)['is_hold'] === true)
                ->where('can_request_hold', true));
    }

    public function test_refusals_and_results_follow_the_language_the_staff_picked(): void
    {
        $hold = $this->authorizedHold(1_000_000);
        $post = fn (string $locale, string $uri, array $payload = []) => $this->actingAs($this->finance)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);

        $post('en', "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 1_000_001])
            ->assertSessionHasErrors(['amount_minor' => 'The capture is more than the authorized amount (1000000).']);
        $post('id', "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 1_000_001])
            ->assertSessionHasErrors(['amount_minor' => 'Jumlah capture melebihi jumlah yang diotorisasi (1000000).']);

        $post('en', "/folios/{$this->folio->id}/card-holds/{$hold->id}/capture", ['amount_minor' => 400_000])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Card hold {$hold->external_reference} charged and recorded on the folio.");
        $post('en', "/folios/{$this->folio->id}/card-holds/{$hold->id}/release")
            ->assertSessionHasErrors(['card_hold' => 'Only an authorized card hold can be released.']);
        $post('id', "/folios/{$this->folio->id}/card-holds/{$hold->id}/release")
            ->assertSessionHasErrors(['card_hold' => 'Hanya card hold yang terotorisasi yang bisa dilepas.']);
    }
}
