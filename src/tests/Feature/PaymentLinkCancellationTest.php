<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Payments\PaymentGatewayService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C2.5: a payment link left open after the stay is closed lets the guest pay a folio that is already
 * settled. Check-out, cancellation and no-show cancel the stay's pending links (at the gateway too),
 * and a payment that still arrives afterwards is recorded on the closed folio and flagged for staff.
 */
class PaymentLinkCancellationTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'link-cancel-token';

    private const WEBHOOK_TOKEN = 'kqa-callback-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    /** @var array<string, Room> */
    private array $rooms = [];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Links Co', 'slug' => 'kala-links-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Seminyak',
            'code' => 'LK' . Str::upper(Str::random(3)),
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
        foreach (['101', '102'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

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

    private function submit(string $uri, array $payload = [], string $locale = 'id')
    {
        return $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function gateway(string $mode): void
    {
        PropertyPaymentGateway::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'provider' => 'xendit',
            'mode' => $mode,
            'base_url' => 'https://api.xendit.co',
            'secret_key_encrypted' => $mode === 'simulated' ? null : 'xnd_development_links_key',
            'webhook_token_encrypted' => self::WEBHOOK_TOKEN,
            'is_active' => true,
        ]);
    }

    private function stay(string $checkIn, string $checkOut, string $status, Room $room): Reservation
    {
        $reservation = $this->asTenant(function () use ($checkIn, $checkOut, $room): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Kadek', 'last_name' => 'Link', 'email' => 'kadek@guest.test']);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]],
            );
            app(FolioService::class)->getOrCreatePrimaryFolio($reservation);

            return $reservation;
        });
        $reservation->forceFill(['status' => $status])->save();

        return $reservation->fresh();
    }

    private function folio(Reservation $reservation): Folio
    {
        return Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->orderBy('id')->firstOrFail();
    }

    private function link(Folio $folio, int $amount = 150_000): PaymentTransaction
    {
        return $this->asTenant(fn (): PaymentTransaction => app(PaymentGatewayService::class)
            ->createInvoice($this->property, 'xendit', $amount, 'IDR', $folio->id, ['name' => 'Kadek Link']));
    }

    private function tx(PaymentTransaction $tx): PaymentTransaction
    {
        return PaymentTransaction::withoutGlobalScopes()->findOrFail($tx->id);
    }

    public function test_check_out_cancels_pending_links_and_leaves_paid_ones(): void
    {
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $pending = $this->link($folio);
        $paid = $this->link($folio, 90_000);
        PaymentTransaction::withoutGlobalScopes()->whereKey($paid->id)->update(['status' => 'paid']);

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();

        $this->assertSame('checked_out', $reservation->fresh()->status);
        $this->assertSame('canceled', $this->tx($pending)->status);
        $this->assertSame('checked_out', $this->tx($pending)->metadata['canceled_reason'] ?? null);
        $this->assertSame('paid', $this->tx($paid)->status);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'payment.link_canceled')->count());
    }

    public function test_cancelling_a_booking_cancels_its_pending_deposit_link(): void
    {
        $reservation = $this->stay('2026-12-20', '2026-12-22', 'confirmed', $this->rooms['101']);
        $deposit = $this->link($this->folio($reservation), 600_000);

        $this->submit("/reservations/{$reservation->id}/cancel", ['reason' => 'Guest changed plans'])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertSame('canceled', $this->tx($deposit)->status);
        $this->assertSame('cancelled', $this->tx($deposit)->metadata['canceled_reason'] ?? null);
    }

    public function test_no_show_cancels_pending_links(): void
    {
        $reservation = $this->stay('2026-12-10', '2026-12-12', 'confirmed', $this->rooms['101']);
        $deposit = $this->link($this->folio($reservation), 600_000);

        $this->submit("/reservations/{$reservation->id}/no-show", ['reason' => 'Did not arrive'])->assertSessionHasNoErrors();

        $this->assertSame('no_show', $reservation->fresh()->status);
        $this->assertSame('canceled', $this->tx($deposit)->status);
    }

    public function test_live_xendit_invoice_is_expired_at_xendit(): void
    {
        $this->gateway('sandbox');
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response(['id' => 'inv_live_123', 'invoice_url' => 'https://checkout.xendit.co/web/inv_live_123', 'expiry_date' => '2026-12-11T10:00:00.000Z', 'status' => 'PENDING'], 200),
            'https://api.xendit.co/invoices/inv_live_123/expire!' => Http::response(['id' => 'inv_live_123', 'status' => 'EXPIRED'], 200),
        ]);
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $link = $this->link($this->folio($reservation));

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.xendit.co/invoices/inv_live_123/expire!'
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('xnd_development_links_key:')));
        $this->assertSame('canceled', $this->tx($link)->status);
    }

    public function test_when_xendit_refuses_the_stay_still_checks_out_and_staff_are_warned(): void
    {
        $this->gateway('sandbox');
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response(['id' => 'inv_live_456', 'invoice_url' => 'https://checkout.xendit.co/web/inv_live_456', 'expiry_date' => '2026-12-11T10:00:00.000Z', 'status' => 'PENDING'], 200),
            'https://api.xendit.co/invoices/inv_live_456/expire!' => Http::response(['error_code' => 'SERVER_ERROR', 'message' => 'Temporary failure'], 500),
        ]);
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $link = $this->link($this->folio($reservation));

        $response = $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();

        $this->assertSame('checked_out', $reservation->fresh()->status);
        $this->assertSame('pending', $this->tx($link)->status);
        $message = (string) $response->getSession()->get('success');
        $this->assertStringContainsString($link->external_reference, $message);
        $this->assertStringContainsString('masih aktif', $message);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'payment.link_cancel_failed')->count());
    }

    public function test_card_holds_are_left_to_the_card_hold_flow(): void
    {
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $hold = PaymentTransaction::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'folio_id' => $folio->id,
            'provider' => 'xendit',
            'external_reference' => 'LK-HOLD-' . Str::upper(Str::random(6)),
            'amount_minor' => 500_000,
            'currency' => 'IDR',
            'status' => 'pending',
            'capture_method' => 'manual',
            'purpose' => 'deposit',
        ]);

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();

        $this->assertSame('pending', $this->tx($hold)->status);
    }

    public function test_a_payment_arriving_after_check_out_is_recorded_on_the_closed_folio_and_flagged(): void
    {
        $this->gateway('simulated');
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $link = $this->link($folio);

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();
        $this->assertSame('closed', $folio->fresh()->status);

        // The guest had the checkout page open and paid anyway.
        $this->postJson("/webhooks/payments/xendit/{$this->property->code}", [
            'id' => $this->tx($link)->provider_payment_id,
            'external_id' => $link->external_reference,
            'status' => 'PAID',
            'paid_amount' => 150_000,
        ], [
            'X-Callback-Token' => self::WEBHOOK_TOKEN,
            'X-Webhook-Event-Id' => 'evt-late-paid-1',
        ])->assertOk();

        $this->assertSame('paid', $this->tx($link)->status);
        $this->assertTrue((bool) ($this->tx($link)->metadata['late_payment'] ?? false));
        $this->assertSame(-150_000, (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'payment_online')->sum('amount_minor'));
        $this->assertSame('closed', $folio->fresh()->status);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'payment.received_after_close')->count());
    }

    private function staffWith(string $role): User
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

    private function cancelLink(Folio $folio, PaymentTransaction $tx, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/folios/{$folio->id}/payment-links/{$tx->id}/cancel", ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_staff_cancel_a_link_left_open_on_a_closed_folio(): void
    {
        // As on production: the stay was checked out before links were closed automatically.
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $link = $this->link($folio);
        $reservation->forceFill(['status' => 'checked_out'])->save();
        $folio->forceFill(['status' => 'closed'])->save();

        $this->cancelLink($folio, $link)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('canceled', $this->tx($link)->status);
        $this->assertSame('staff', $this->tx($link)->metadata['canceled_reason'] ?? null);
        $log = AuditLog::withoutGlobalScopes()->where('action', 'payment.link_canceled')->firstOrFail();
        $this->assertSame($this->owner->id, (int) $log->actor_id);
    }

    public function test_only_open_links_can_be_cancelled(): void
    {
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $paid = $this->link($folio);
        PaymentTransaction::withoutGlobalScopes()->whereKey($paid->id)->update(['status' => 'paid']);

        $this->cancelLink($folio, $paid)->assertSessionHasErrors('payment_link');

        $this->assertSame('paid', $this->tx($paid)->status);
    }

    public function test_card_holds_and_links_of_other_folios_are_not_found(): void
    {
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $hold = PaymentTransaction::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'folio_id' => $folio->id,
            'provider' => 'xendit',
            'external_reference' => 'LK-HOLD-' . Str::upper(Str::random(6)),
            'amount_minor' => 500_000,
            'currency' => 'IDR',
            'status' => 'pending',
            'capture_method' => 'manual',
            'purpose' => 'deposit',
        ]);
        $this->cancelLink($folio, $hold)->assertNotFound();

        // A link addressed through another folio of the same property.
        $other = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['102']);
        $link = $this->link($this->folio($other));
        $this->cancelLink($folio, $link)->assertNotFound();

        // A folio of another property of the same tenant.
        $branch = Property::create(['tenant_id' => $this->tenant->id, 'name' => 'Kala Branch', 'code' => 'LB' . Str::upper(Str::random(3)), 'current_business_date' => '2026-12-10']);
        $foreignFolio = Folio::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $branch->id,
            'reservation_id' => $other->id,
            'folio_number' => 'FOL-BRANCH-' . Str::upper(Str::random(4)),
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);
        $foreignLink = PaymentTransaction::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $branch->id,
            'folio_id' => $foreignFolio->id,
            'provider' => 'xendit',
            'external_reference' => 'LB-LINK-' . Str::upper(Str::random(6)),
            'amount_minor' => 100_000,
            'currency' => 'IDR',
            'status' => 'pending',
        ]);
        $this->cancelLink($foreignFolio, $foreignLink)->assertNotFound();

        $this->assertSame('pending', $this->tx($hold)->status);
        $this->assertSame('pending', $this->tx($link)->status);
        $this->assertSame('pending', $this->tx($foreignLink)->status);
    }

    public function test_a_gateway_refusal_keeps_the_link_open_and_says_so(): void
    {
        $this->gateway('sandbox');
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response(['id' => 'inv_live_789', 'invoice_url' => 'https://checkout.xendit.co/web/inv_live_789', 'expiry_date' => '2026-12-11T10:00:00.000Z', 'status' => 'PENDING'], 200),
            'https://api.xendit.co/invoices/inv_live_789/expire!' => Http::response(['error_code' => 'SERVER_ERROR', 'message' => 'Temporary failure'], 500),
        ]);
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $link = $this->link($folio);

        $this->cancelLink($folio, $link)->assertSessionHasErrors('payment_link');

        $this->assertSame('pending', $this->tx($link)->status);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'payment.link_cancel_failed')->count());
    }

    public function test_staff_without_finance_access_cannot_cancel_links(): void
    {
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $link = $this->link($folio);

        $this->cancelLink($folio, $link, $this->staffWith('housekeeping'))->assertForbidden();

        $this->assertSame('pending', $this->tx($link)->status);
    }

    public function test_folio_page_offers_cancel_only_for_open_links(): void
    {
        $reservation = $this->stay('2026-12-08', '2026-12-10', 'checked_in', $this->rooms['101']);
        $folio = $this->folio($reservation);
        $open = $this->link($folio);
        $paid = $this->link($folio, 90_000);
        PaymentTransaction::withoutGlobalScopes()->whereKey($paid->id)->update(['status' => 'paid']);

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$folio->id}")
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('Folios/Show')
                ->where('paymentLinks.0.id', $paid->id)
                ->where('paymentLinks.0.can_cancel', false)
                ->where('paymentLinks.1.id', $open->id)
                ->where('paymentLinks.1.can_cancel', true));
    }

    public function test_night_audit_no_show_cancels_the_pending_deposit_link(): void
    {
        $missed = $this->stay('2026-12-10', '2026-12-12', 'confirmed', $this->rooms['101']);
        $later = $this->stay('2026-12-20', '2026-12-22', 'confirmed', $this->rooms['102']);
        $missedDeposit = $this->link($this->folio($missed), 600_000);
        $laterDeposit = $this->link($this->folio($later), 600_000);

        $this->submit('/night-audit/run', ['business_date' => '2026-12-10'])->assertSessionHasNoErrors();

        $this->assertSame('no_show', $missed->fresh()->status);
        $this->assertSame('canceled', $this->tx($missedDeposit)->status);
        $this->assertSame('no_show', $this->tx($missedDeposit)->metadata['canceled_reason'] ?? null);
        // A guest still due to arrive keeps the link to pay the deposit.
        $this->assertSame('pending', $this->tx($laterDeposit)->status);
        $this->assertSame(
            $this->owner->id,
            AuditLog::withoutGlobalScopes()->where('action', 'payment.link_canceled')->value('actor_id'),
        );
    }

    public function test_night_audit_completes_when_the_gateway_refuses_and_warns_staff(): void
    {
        $this->gateway('sandbox');
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response(['id' => 'inv_audit_789', 'invoice_url' => 'https://checkout.xendit.co/web/inv_audit_789', 'expiry_date' => '2026-12-11T10:00:00.000Z', 'status' => 'PENDING'], 200),
            'https://api.xendit.co/invoices/inv_audit_789/expire!' => Http::response(['error_code' => 'SERVER_ERROR', 'message' => 'Temporary failure'], 500),
        ]);
        $missed = $this->stay('2026-12-10', '2026-12-12', 'confirmed', $this->rooms['101']);
        $deposit = $this->link($this->folio($missed), 600_000);

        $response = $this->submit('/night-audit/run', ['business_date' => '2026-12-10'])->assertSessionHasNoErrors();

        $this->assertSame('no_show', $missed->fresh()->status);
        $this->assertSame('2026-12-11', $this->property->fresh()->current_business_date->toDateString());
        $this->assertSame('pending', $this->tx($deposit)->status);
        $message = (string) $response->getSession()->get('success');
        $this->assertStringContainsString('Night Audit 2026-12-10 selesai', $message);
        $this->assertStringContainsString($deposit->external_reference, $message);
        $this->assertStringContainsString('masih aktif', $message);
    }

    public function test_night_audit_reports_in_the_language_the_staff_picked(): void
    {
        $response = $this->submit('/night-audit/run', ['business_date' => '2026-12-10'], 'en')->assertSessionHasNoErrors();

        $this->assertStringStartsWith('Night Audit 2026-12-10 completed (', (string) $response->getSession()->get('success'));
    }
}
