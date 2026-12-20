<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Folio;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Payments\LocalCheckout;
use App\Services\Payments\PaymentGatewayService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Local demos and QA: the page a simulated payment link opens. It exists only while
 * PAYMENTS_LOCAL_CHECKOUT is on outside production, and only for links it made itself.
 */
class LocalCheckoutController extends Controller
{
    public function show(string $reference): Response
    {
        $tx = $this->transaction($reference);
        $property = Property::withoutGlobalScopes()->find($tx->property_id);
        $reservation = $this->reservation($tx);
        $customer = (array) (($tx->metadata ?? [])['customer'] ?? []);

        return Inertia::render('Public/SimulatedPayment', [
            'payment' => [
                'reference' => $tx->external_reference,
                'provider' => $tx->provider,
                'amount_minor' => (int) $tx->amount_minor,
                'currency' => $tx->currency,
                'status' => $tx->status,
                'property_name' => $property?->name,
                'guest_name' => (string) ($customer['name'] ?? ''),
                'confirmation_code' => $reservation?->confirmation_code,
                'return_url' => $this->returnUrl($property, $reservation),
            ],
        ]);
    }

    public function pay(string $reference, PaymentGatewayService $payments): RedirectResponse
    {
        return $this->settle($reference, 'paid', $payments, 'Simulated payment received.');
    }

    public function expire(string $reference, PaymentGatewayService $payments): RedirectResponse
    {
        return $this->settle($reference, 'expired', $payments, 'Simulated payment link expired.');
    }

    private function settle(string $reference, string $status, PaymentGatewayService $payments, string $message): RedirectResponse
    {
        $tx = $this->transaction($reference);
        $payments->simulateStatus($tx, $status);

        $tx->refresh();
        $property = Property::withoutGlobalScopes()->find($tx->property_id);
        $returnUrl = $this->returnUrl($property, $this->reservation($tx));

        return ($status === 'paid' && $returnUrl !== null ? redirect($returnUrl) : back())->with('success', $message);
    }

    private function transaction(string $reference): PaymentTransaction
    {
        abort_unless(LocalCheckout::enabled(), 404);

        $tx = PaymentTransaction::withoutGlobalScopes()->where('external_reference', $reference)->first();
        abort_unless($tx !== null && LocalCheckout::owns($tx), 404);

        return $tx;
    }

    private function reservation(PaymentTransaction $tx): ?Reservation
    {
        if (! $tx->folio_id) {
            return null;
        }
        $reservationId = Folio::withoutGlobalScopes()->whereKey($tx->folio_id)->value('reservation_id');

        return $reservationId ? Reservation::withoutGlobalScopes()->find($reservationId) : null;
    }

    /** Where the guest lands after paying: the booking's confirmation page, for booking engine stays. */
    private function returnUrl(?Property $property, ?Reservation $reservation): ?string
    {
        if (! $property || ! $reservation || ! $reservation->confirmation_code) {
            return null;
        }

        return "/book/{$property->code}/confirmation/{$reservation->confirmation_code}";
    }
}
