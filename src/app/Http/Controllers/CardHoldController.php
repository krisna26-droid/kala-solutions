<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Folio;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Services\Payments\CardHoldService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Card holds and refunds of online payments from the folio page (finance only): ask the guest to
 * authorize a hold, capture part or all of it, release it, or refund a collected payment.
 * Everything is limited to the active property's folio and the transactions on that folio.
 */
class CardHoldController extends Controller
{
    public function store(int $folio, Request $request, CardHoldService $holds): RedirectResponse
    {
        $folioModel = $this->activeFolio($folio)->load('reservation.primaryGuest');
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'purpose' => ['required', Rule::in(CardHoldService::PURPOSES)],
        ]);

        $guest = $folioModel->reservation?->primaryGuest;

        try {
            $hold = $holds->requestHold(
                $folioModel,
                (int) $data['amount_minor'],
                $data['purpose'],
                array_filter([
                    'name' => trim(($guest?->first_name ?? '') . ' ' . ($guest?->last_name ?? '')),
                    'email' => $guest?->email,
                ]),
                (int) $request->user()->id,
            );
        } catch (\Throwable $e) {
            return back()->with('error', __('errors.card_hold_not_created', ['reason' => $e->getMessage()]));
        }

        return back()->with('success', __('flash.card_hold_created_link', ['ref' => $hold->external_reference, 'url' => $hold->checkout_url]));
    }

    public function capture(int $folio, int $transaction, Request $request, CardHoldService $holds): RedirectResponse
    {
        $hold = $this->holdOn($this->activeFolio($folio), $transaction);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1']]);

        if ((int) $data['amount_minor'] > (int) $hold->authorized_amount_minor) {
            return back()->withErrors(['amount_minor' => __('errors.capture_over_authorized', ['amount' => (int) $hold->authorized_amount_minor])]);
        }

        try {
            $holds->capture($hold, (int) $data['amount_minor'], (int) $request->user()->id);
        } catch (DomainException $e) {
            return back()->withErrors(['amount_minor' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return back()->with('error', __('errors.capture_failed', ['ref' => $hold->external_reference, 'reason' => $e->getMessage()]));
        }

        return back()->with('success', __('flash.card_hold_captured_folio', ['ref' => $hold->external_reference]));
    }

    public function release(int $folio, int $transaction, Request $request, CardHoldService $holds): RedirectResponse
    {
        $hold = $this->holdOn($this->activeFolio($folio), $transaction);

        try {
            $holds->release($hold, (int) $request->user()->id);
        } catch (DomainException $e) {
            return back()->withErrors(['card_hold' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return back()->with('error', __('errors.release_failed', ['ref' => $hold->external_reference, 'reason' => $e->getMessage()]));
        }

        return back()->with('success', __('flash.card_hold_released', ['ref' => $hold->external_reference]));
    }

    public function refund(int $folio, int $transaction, Request $request, CardHoldService $holds): RedirectResponse
    {
        $folioModel = $this->activeFolio($folio);
        $payment = PaymentTransaction::query()->where('folio_id', $folioModel->id)->findOrFail($transaction);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:250'],
        ]);

        try {
            $refund = $holds->refund($payment, (int) $data['amount_minor'], $data['reason'], (int) $request->user()->id);
        } catch (DomainException $e) {
            return back()->withErrors(['amount_minor' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return back()->with('error', __('errors.refund_failed', ['ref' => $payment->external_reference, 'reason' => $e->getMessage()]));
        }

        return back()->with('success', $refund->status === 'succeeded'
            ? __('flash.refund_succeeded', ['ref' => $refund->reference_id])
            : __('flash.refund_requested', ['ref' => $refund->reference_id]));
    }

    private function activeFolio(int $id): Folio
    {
        return Folio::query()->where('property_id', Property::activeOrFail()->id)->findOrFail($id);
    }

    private function holdOn(Folio $folio, int $transaction): PaymentTransaction
    {
        return PaymentTransaction::query()
            ->where('folio_id', $folio->id)
            ->where('capture_method', 'manual')
            ->findOrFail($transaction);
    }
}
