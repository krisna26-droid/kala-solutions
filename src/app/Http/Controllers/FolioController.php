<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CashShift;
use App\Models\CatalogItem;
use App\Models\Invoice;
use App\Models\Folio;
use App\Models\HouseAccount;
use App\Support\FolioInvoiceData;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Models\PaymentTransaction;
use App\Services\Finance\ClosedFolioException;
use App\Services\Finance\DiscountNotAllowedException;
use App\Services\Finance\DiscountTooLargeException;
use App\Services\Finance\FolioService;
use App\Services\Finance\RefundExceedsCreditException;
use App\Services\Payments\PaymentGatewayService;
use App\Services\Payments\PaymentLinkCanceller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class FolioController extends Controller
{
    public function show(int $folio, Request $request, FolioService $folioService): Response
    {
        $folio = $this->activeFolio($folio);
        $folio->load(['reservation.primaryGuest', 'houseAccount', 'entries']);
        $reservation = $folio->reservation;
        $reversedIds = $folio->entries->whereNotNull('reversed_entry_id')->pluck('reversed_entry_id')->flip();
        $movedIds = $folio->entries->where('entry_type', 'transfer_out')->whereNotNull('parent_entry_id')
            ->reject(fn (FolioEntry $e): bool => $reversedIds->has($e->id))
            ->pluck('parent_entry_id')->flip();
        $businessDate = Property::query()->whereKey($folio->property_id)->value('current_business_date');
        $openShift = CashShift::query()
            ->where('property_id', $folio->property_id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->first();

        // A house account has one folio and nothing to move entries between.
        $siblingFolios = ($reservation === null ? collect() : Folio::query()
            ->where('reservation_id', $folio->reservation_id)
            ->orderBy('id')
            ->get())
            ->map(fn (Folio $f): array => [
                'id' => $f->id,
                'folio_number' => $f->folio_number,
                'status' => $f->status,
                'balance_minor' => $f->balanceMinor(),
            ])
            ->values();

        return Inertia::render('Folios/Show', [
            'folio' => [
                'id' => $folio->id,
                'reservation_id' => $folio->reservation_id,
                'folio_number' => $folio->folio_number,
                'currency_code' => $folio->currency_code,
                'status' => $folio->status,
                // Closed at check-out: only reversals are taken; the page hides the posting forms.
                'can_post' => $folio->status !== 'closed',
                'balance_minor' => $folio->balanceMinor(),
                // What the guest is owed back (also on a closed folio, e.g. a late online payment).
                'credit_minor' => max(0, -$folio->balanceMinor()),
                // Until every night is posted the balance is not what the stay owes: no refund yet,
                // and an invoice issued now says that nights are still to come.
                // A house account has no nights: what it shows is what it owes.
                'stay_charges_complete' => $reservation?->stayChargesComplete($businessDate) ?? true,
                'nights_to_post' => $reservation?->nightsToPost($businessDate) ?? 0,
                'reservation_code' => $reservation?->confirmation_code,
                'guest_name' => $reservation === null ? null : trim($reservation->primaryGuest->first_name . ' ' . $reservation->primaryGuest->last_name),
                'house_account' => $folio->houseAccount === null ? null : [
                    'id' => $folio->houseAccount->id,
                    'name' => $folio->houseAccount->name,
                    'status' => $folio->houseAccount->status,
                ],
            ],
            'siblingFolios' => $siblingFolios,
            // Open house accounts a guest's charge can be moved to (a drink on the house).
            'houseAccountFolios' => $reservation === null || $folio->status === 'closed' ? [] : Folio::query()
                ->where('folios.property_id', $folio->property_id)
                ->join('house_accounts', 'house_accounts.id', '=', 'folios.house_account_id')
                ->where('house_accounts.status', HouseAccount::STATUS_OPEN)
                ->where('folios.status', '!=', 'closed')
                ->orderBy('house_accounts.name')
                ->get(['folios.id', 'folios.folio_number', 'house_accounts.name'])
                ->map(fn ($row): array => ['id' => (int) $row->id, 'folio_number' => $row->folio_number, 'name' => $row->name])
                ->values(),
            'entries' => $folio->entries->sortBy('id')->values()->map(fn (FolioEntry $e): array => [
                'id' => $e->id,
                'business_date' => $e->business_date->toDateString(),
                'entry_type' => $e->entry_type,
                'description' => $e->description,
                'amount_minor' => $e->amount_minor,
                'reversed_entry_id' => $e->reversed_entry_id,
                'parent_entry_id' => $e->parent_entry_id,
                // A charge already moved to another folio is not moved again.
                'moved' => $movedIds->has($e->id),
                'reason' => $e->reason,
                // What a discount may still take off this line; null when it cannot be discounted.
                'discountable_minor' => $folio->status === 'closed' ? null : $folioService->discountableMinor($e, $folio->entries),
            ]),
            'hasOpenShift' => $openShift !== null,
            // Issued invoices of this folio, newest first (C4.4); a new one only when none is live.
            'invoices' => Invoice::query()
                ->where('folio_id', $folio->id)
                ->orderByDesc('id')
                ->get()
                ->map(fn (Invoice $invoice): array => [
                    'id' => $invoice->id,
                    'number' => $invoice->number,
                    'status' => $invoice->status,
                    'bill_to_name' => $invoice->bill_to_name,
                    'bill_to_type' => $invoice->bill_to_type,
                    'total_minor' => (int) $invoice->total_minor,
                    'balance_minor' => (int) $invoice->balance_minor,
                    'issued_at' => $invoice->issued_at?->toIso8601String(),
                    'void_reason' => $invoice->void_reason,
                ])
                ->values(),
            'can_issue_invoice' => ! Invoice::query()->where('folio_id', $folio->id)->where('status', Invoice::STATUS_ISSUED)->exists(),
            // Finance may not open reservations (manage_operations): the back link then goes to its reports.
            'can_open_reservation' => (bool) request()->user()?->is_platform_admin || (bool) request()->user()?->can('manage_operations'),
            // What can be sold from the catalog onto this folio (C4.1).
            'catalogItems' => CatalogItem::query()
                ->where('property_id', $folio->property_id)
                ->where('is_active', true)
                ->orderBy('group_name')
                ->orderBy('category')
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'category', 'group_name', 'price_minor', 'apply_taxes'])
                ->map(fn (CatalogItem $item): array => [
                    'id' => $item->id,
                    'code' => $item->code,
                    'name' => $item->name,
                    'category' => $item->category,
                    'group_name' => $item->group_name,
                    'price_minor' => (int) $item->price_minor,
                    'apply_taxes' => (bool) $item->apply_taxes,
                ])
                ->values(),
            // A card hold can be asked for while a guest's folio still takes postings.
            'can_request_hold' => $folio->status !== 'closed' && $reservation !== null,
            'paymentLinks' => PaymentTransaction::query()->with('refunds')->where('folio_id', $folio->id)->latest('id')->get()->map(fn (PaymentTransaction $tx): array => [
                'id' => $tx->id,
                'provider' => $tx->provider,
                'external_reference' => $tx->external_reference,
                'amount_minor' => $tx->amount_minor,
                'currency' => $tx->currency,
                'status' => $tx->status,
                'checkout_url' => $tx->checkout_url,
                'can_cancel' => PaymentLinkCanceller::isOpenLink($tx),
            ] + $this->holdAndRefundState($tx))->values(),
        ]);
    }

    public function recordPayment(int $folio, Request $request, FolioService $folioService): RedirectResponse
    {
        $folio = $this->activeFolio($folio);
        $data = $request->validate([
            'method' => ['required', Rule::in(FolioEntry::PAYMENT_METHODS)],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:180'],
        ]);

        $property = Property::query()->findOrFail($folio->property_id);
        $shift = $data['method'] === 'cash'
            ? CashShift::query()->where('property_id', $property->id)->where('user_id', $request->user()->id)->where('status', 'open')->first()
            : null;

        try {
            $folioService->recordPayment(
                $folio,
                $data['method'],
                (int) $data['amount_minor'],
                $property->current_business_date->toDateString(),
                $shift,
                (int) $request->user()->id,
                $data['note'] ?? null
            );

            return back()->with('success', __('flash.payment_recorded'));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function recordRefund(int $folio, Request $request, FolioService $folioService): RedirectResponse
    {
        $folio = $this->activeFolio($folio);
        $data = $request->validate([
            'method' => ['required', Rule::in(FolioEntry::REFUND_METHODS)],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'min:3', 'max:150'],
        ]);

        $property = Property::query()->findOrFail($folio->property_id);
        if ($folio->reservation !== null && ! $folio->reservation->stayChargesComplete($property->current_business_date)) {
            return back()->with('error', __('errors.refund_after_stay'));
        }
        $shift = $data['method'] === 'cash'
            ? CashShift::query()->where('property_id', $property->id)->where('user_id', $request->user()->id)->where('status', 'open')->first()
            : null;

        try {
            $folioService->recordRefund(
                $folio,
                $data['method'],
                (int) $data['amount_minor'],
                $property->current_business_date->toDateString(),
                $shift,
                (int) $request->user()->id,
                $data['note'],
            );
        } catch (RefundExceedsCreditException $e) {
            return back()->withErrors(['amount_minor' => $e->getMessage()]);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('flash.refund_recorded'));
    }

    public function addCharge(int $folio, Request $request, FolioService $folioService): RedirectResponse
    {
        $folio = $this->activeFolio($folio);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:180'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'apply_taxes' => ['nullable', 'boolean'],
            // Which taxes apply follows the kind of charge; without one it counts as "other".
            'category' => ['nullable', 'string', Rule::in(CatalogItem::CATEGORIES)],
        ]);

        $property = Property::query()->findOrFail($folio->property_id);

        try {
            $folioService->postAddonCharge(
                $folio,
                $data['description'],
                (int) $data['amount_minor'],
                $property->current_business_date->toDateString(),
                (bool) ($data['apply_taxes'] ?? true),
                (int) $request->user()->id,
                category: $data['category'] ?? null,
            );

            return back()->with('success', __('flash.charge_added'));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Sells a catalog item onto the folio. Price and tax treatment come from the catalog, never
     * from the request; the line records the item and the quantity.
     */
    public function postItem(int $folio, Request $request, FolioService $folioService): RedirectResponse
    {
        $folio = $this->activeFolio($folio);
        $data = $request->validate([
            'catalog_item_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        $item = CatalogItem::query()
            ->where('property_id', $folio->property_id)
            ->where('is_active', true)
            ->find((int) $data['catalog_item_id']);
        if ($item === null) {
            return back()->withErrors(['catalog_item_id' => __('errors.catalog_item_unavailable')]);
        }

        $property = Property::query()->findOrFail($folio->property_id);

        try {
            $line = $folioService->sellCatalogItem(
                $folio,
                $item,
                (int) $data['quantity'],
                $property->current_business_date->toDateString(),
                (int) $request->user()->id,
            )[0];
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('flash.item_added', ['item' => $line->description]));
    }

    /**
     * C4.2: discounts a charge line by a percentage or an amount, with a mandatory reason. Staff
     * with finance permission only (owner, manager, finance).
     */
    public function discount(int $entry, Request $request, FolioService $folioService): RedirectResponse
    {
        $entry = $this->activeEntry($entry);
        $data = $request->validate([
            'type' => ['required', 'in:percent,amount'],
            'value' => ['required', 'numeric'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ], [
            'reason.required' => __('errors.discount_reason_required'),
        ]);

        $raw = (string) $data['value'];
        if ($data['type'] === 'percent') {
            $percent = (float) $raw;
            if ($percent <= 0 || $percent > 100 || preg_match('/^\d+(\.\d{1,2})?$/', $raw) !== 1) {
                return back()->withErrors(['value' => __('errors.discount_percent_invalid')]);
            }
            $value = (int) round($percent * 100);
        } else {
            if (preg_match('/^\d+$/', $raw) !== 1 || (int) $raw < 1) {
                return back()->withErrors(['value' => __('errors.discount_amount_invalid')]);
            }
            $value = (int) $raw;
        }

        try {
            $folioService->discountEntry($entry, $data['type'], $value, $data['reason'], (int) $request->user()->id);
        } catch (DiscountTooLargeException $e) {
            return back()->withErrors(['value' => $e->getMessage()]);
        } catch (DiscountNotAllowedException|ClosedFolioException $e) {
            return back()->withErrors(['entry' => $e->getMessage()]);
        }

        return back()->with('success', __('flash.discount_recorded'));
    }

    public function split(int $folio, FolioService $folioService): RedirectResponse
    {
        $folio = $this->activeFolio($folio);
        if ($folio->reservation === null) {
            return back()->with('error', __('errors.house_account_no_split'));
        }

        try {
            $newFolio = $folioService->createSplitFolio($folio->reservation);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('folios.show', $newFolio)->with('success', __('flash.folio_split', ['folio' => $newFolio->folio_number]));
    }

    public function transfer(int $entry, Request $request, FolioService $folioService): RedirectResponse
    {
        $entry = $this->activeEntry($entry);
        $data = $request->validate([
            'target_folio_id' => ['required', 'integer'],
        ]);

        $targetFolio = $this->activeFolio((int) $data['target_folio_id']);

        try {
            $folioService->transferEntry($entry, $targetFolio, (int) $request->user()->id);

            return back()->with('success', __('flash.entry_transferred', ['folio' => $targetFolio->folio_number]));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function reverse(int $entry, Request $request, FolioService $folioService): RedirectResponse
    {
        $entry = $this->activeEntry($entry);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        try {
            $folioService->reverseEntry($entry, $data['reason'], (int) $request->user()->id);
            return back()->with('success', __('flash.entry_reversed'));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function invoice(int $folio): View
    {
        return view('invoices.folio', FolioInvoiceData::for($this->activeFolio($folio)));
    }

    public function createPaymentLink(int $folio, Request $request, PaymentGatewayService $gateway): RedirectResponse
    {
        $folioModel = $this->activeFolio($folio)->load('reservation.primaryGuest');

        $data = $request->validate([
            'provider' => ['required', 'in:xendit,flywire'],
            'amount_minor' => ['required', 'integer', 'min:1'],
        ]);

        $property = Property::query()->findOrFail($folioModel->property_id);
        $guest = $folioModel->reservation?->primaryGuest;

        try {
            $tx = $gateway->createInvoice(
                $property,
                $data['provider'],
                (int) $data['amount_minor'],
                $folioModel->currency_code,
                $folioModel->id,
                [
                    'name' => trim(($guest?->first_name ?? '') . ' ' . ($guest?->last_name ?? '')),
                    'email' => $guest?->email,
                ]
            );

            return back()->with('success', __('flash.link_created', ['provider' => $tx->provider, 'ref' => $tx->external_reference]));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Closes one open payment link by hand, e.g. a link left behind on a stay that ended before
     * links were closed automatically. Only links of a folio of the active property qualify;
     * card holds have their own release flow.
     */
    public function cancelPaymentLink(int $folio, int $transaction, Request $request, PaymentLinkCanceller $paymentLinks): RedirectResponse
    {
        $folioModel = $this->activeFolio($folio);
        $tx = PaymentTransaction::query()
            ->where('folio_id', $folioModel->id)
            ->where(fn ($q) => $q->whereNull('capture_method')->orWhere('capture_method', '!=', 'manual'))
            ->findOrFail($transaction);

        if (! PaymentLinkCanceller::isOpenLink($tx)) {
            return back()->withErrors(['payment_link' => __('errors.link_not_pending', ['ref' => $tx->external_reference, 'status' => $tx->status])]);
        }

        $outcome = $paymentLinks->cancelOne($tx->id, 'staff', (int) $request->user()->id);

        return match ($outcome['status']) {
            'canceled' => back()->with('success', __('flash.link_cancelled', ['ref' => $tx->external_reference])),
            'skipped' => back()->withErrors(['payment_link' => __('errors.link_no_longer_pending', ['ref' => $tx->external_reference])]),
            default => back()->withErrors(['payment_link' => __('errors.link_cancel_failed', ['ref' => $tx->external_reference])]),
        };
    }

    /**
     * What the folio page needs to offer capture, release and refund, and to warn about a hold
     * about to expire (holds are never captured automatically).
     *
     * @return array<string, mixed>
     */
    private function holdAndRefundState(PaymentTransaction $tx): array
    {
        $authorized = $tx->status === PaymentTransaction::STATUS_AUTHORIZED;
        $expiresAt = $tx->authorization_expires_at;
        $expired = $expiresAt !== null && $expiresAt->isPast();
        $reserved = (int) $tx->refunds->whereIn('status', ['pending', 'succeeded'])->sum('amount_minor');
        $refundable = in_array($tx->status, [PaymentTransaction::STATUS_PAID, PaymentTransaction::STATUS_CAPTURED, PaymentTransaction::STATUS_PARTIALLY_REFUNDED], true)
            ? max(0, $tx->collectedAmountMinor() - $reserved)
            : 0;

        return [
            'is_hold' => $tx->isManualCapture(),
            'purpose' => $tx->purpose,
            'authorized_amount_minor' => (int) $tx->authorized_amount_minor,
            'captured_amount_minor' => (int) $tx->captured_amount_minor,
            'authorization_expires_at' => $expiresAt?->toIso8601String(),
            'expires_soon' => $authorized && ! $expired && $expiresAt !== null && $expiresAt->lte(now()->addDay()),
            'can_capture' => $tx->isManualCapture() && $authorized && ! $expired,
            'can_release' => $tx->isManualCapture() && $authorized,
            'refundable_minor' => $refundable,
        ];
    }

    /**
     * A folio of the active property. Staff of a multi-property tenant work in one property at a
     * time; another property's folio is not found, whatever its id.
     */
    private function activeFolio(int $id): Folio
    {
        return Folio::query()->where('property_id', Property::activeOrFail()->id)->findOrFail($id);
    }

    private function activeEntry(int $id): FolioEntry
    {
        return FolioEntry::query()->where('property_id', Property::activeOrFail()->id)->findOrFail($id);
    }
}
