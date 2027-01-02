<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mail\FolioReceiptMail;
use App\Models\GuestEmail;
use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\CatalogItem;
use App\Models\TaxRule;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomNight;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Support\FolioInvoiceData;
use App\Services\Operations\FrontDeskService;
use App\Services\Payments\CardHoldService;
use App\Services\Payments\PaymentLinkCanceller;
use App\Services\Operations\TapeChartService;
use App\Services\Guests\GuestMailer;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The front desk's day (C2.1): arrivals, departures and in-house guests for the business date,
 * plus the check-in (C2.2, with an incidentals card hold) and check-out (C2.3) flows.
 */
class FrontDeskController extends Controller
{
    private bool $idRequired = false;

    /** @var list<int> rooms with an open out-of-service ticket, for arrival readiness */
    private array $outOfService = [];

    private string $businessDate = '';

    public function index(): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();

        $base = fn () => Reservation::query()
            ->where('property_id', $property->id)
            ->with(['primaryGuest', 'reservationRooms.room', 'reservationRooms.roomType'])
            ->orderBy('check_in_date')
            ->orderBy('id');

        $arrivals = $base()
            ->where('status', 'confirmed')
            ->whereDate('check_in_date', '<=', $businessDate)
            ->whereDate('check_out_date', '>', $businessDate)
            ->get();

        $inHouse = $base()->where('status', 'checked_in')->get();
        $departures = $inHouse->filter(fn (Reservation $r): bool => $r->check_out_date->toDateString() <= $businessDate)->values();

        $balances = $this->balances($arrivals->merge($inHouse));
        $this->businessDate = $businessDate;
        $this->idRequired = (bool) $property->require_id_at_check_in;
        $this->outOfService = MaintenanceTicket::outOfServiceRoomIds($property->id);

        return Inertia::render('FrontDesk/Index', [
            'business_date' => $businessDate,
            'counts' => [
                'arrivals' => $arrivals->count(),
                'departures' => $departures->count(),
                'in_house' => $inHouse->count(),
            ],
            'arrivals' => $arrivals->map(fn (Reservation $r): array => $this->row($r, $balances, true))->values(),
            'departures' => $departures->map(fn (Reservation $r): array => $this->row($r, $balances, false))->values(),
            'in_house' => $inHouse->map(fn (Reservation $r): array => $this->row($r, $balances, false))->values(),
        ]);
    }

    /**
     * Open balance per reservation across all of its folios, in two queries.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return array<int, int>
     */
    /**
     * Money the guest has paid on the stay's folios, net of refunds and of payments or refunds
     * that were reversed.
     */
    private function moneyReceived(int $reservationId): int
    {
        $folioIds = Folio::query()->where('reservation_id', $reservationId)->pluck('id');
        if ($folioIds->isEmpty()) {
            return 0;
        }

        $money = FolioEntry::query()->whereIn('folio_id', $folioIds)->whereIn('entry_type', FolioEntry::PAYMENT_TYPES);
        $direct = (int) (clone $money)->sum('amount_minor');
        $reversed = (int) FolioEntry::query()
            ->whereIn('folio_id', $folioIds)
            ->where('entry_type', 'reversal')
            ->whereIn('reversed_entry_id', (clone $money)->select('id'))
            ->sum('amount_minor');

        return -($direct + $reversed);
    }

    private function balances(Collection $reservations): array
    {
        $ids = $reservations->pluck('id')->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $folioToReservation = Folio::query()->whereIn('reservation_id', $ids)->pluck('reservation_id', 'id');
        if ($folioToReservation->isEmpty()) {
            return [];
        }

        $sums = FolioEntry::query()
            ->whereIn('folio_id', $folioToReservation->keys())
            ->groupBy('folio_id')
            ->selectRaw('folio_id, SUM(amount_minor) as total')
            ->pluck('total', 'folio_id');

        $balances = [];
        foreach ($sums as $folioId => $total) {
            $reservationId = (int) $folioToReservation[$folioId];
            $balances[$reservationId] = ($balances[$reservationId] ?? 0) + (int) $total;
        }

        return $balances;
    }

    public const DOC_TYPES = ['PASSPORT', 'KTP', 'KITAS'];

    /**
     * Check-in wizard (C2.2): rooms to assign, the guest's identity document and what is still owed.
     * Read-only, like the worklist.
     */
    public function checkInWizard(int $reservation, BookingPolicyService $policies): Response|RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()
            ->where('property_id', $property->id)
            ->with(['primaryGuest', 'reservationRooms.room', 'reservationRooms.roomType'])
            ->findOrFail($reservation);

        if ($model->status !== 'confirmed') {
            return redirect("/reservations/{$model->id}")->withErrors(['status' => __('errors.check_in_confirmed_only')]);
        }

        $rooms = $model->reservationRooms->where('status', 'active')->values();
        $balances = $this->balances(collect([$model]));
        $guest = $model->primaryGuest;
        $holds = $this->cardHolds($model);

        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();

        return Inertia::render('FrontDesk/CheckIn', [
            'business_date' => $businessDate->toDateString(),
            // Check-in opens on the arrival date: before it the wizard says when instead of failing on confirm.
            'opens_on' => $model->check_in_date->startOfDay()->greaterThan($businessDate) ? $model->check_in_date->toDateString() : null,
            'reservation' => [
                'id' => $model->id,
                'confirmation_code' => $model->confirmation_code,
                'group_name' => $model->group_name,
                'check_in_date' => $model->check_in_date->toDateString(),
                'check_out_date' => $model->check_out_date->toDateString(),
                'nights' => (int) $model->check_in_date->diffInDays($model->check_out_date),
                'adults' => (int) $model->adults,
                'children' => (int) $model->children,
                'currency_code' => $model->currency_code,
            ],
            'guest' => [
                'full_name' => trim(($guest->first_name ?? '') . ' ' . ($guest->last_name ?? '')),
                'doc_type' => $guest?->doc_type,
                'issuing_country' => $guest?->issuing_country,
                'has_id_document' => self::hasIdDocument($guest),
                'is_vip' => (bool) $guest?->is_vip,
                'is_blacklisted' => (bool) $guest?->is_blacklisted,
                'blacklist_reason' => $guest?->blacklist_reason,
                'preferences' => $guest?->preferences,
            ],
            'id_required' => (bool) $property->require_id_at_check_in,
            'doc_types' => self::DOC_TYPES,
            'rooms' => $rooms->map(fn (ReservationRoom $rr): array => [
                'id' => $rr->id,
                'room_type' => $rr->roomType?->name,
                'room_number' => $rr->room?->room_number,
                'housekeeping_status' => $rr->room?->housekeeping_status,
                'candidates' => $rr->room_id === null ? $this->assignableRooms($rr) : [],
            ])->values(),
            'payment' => [
                'estimated_total_minor' => (int) $model->estimated_total_minor,
                'balance_minor' => $balances[$model->id] ?? 0,
                'paid_minor' => $paid = $this->moneyReceived($model->id),
                // Nights are posted one at a time, so the folio balance alone reads a deposit as a credit.
                // What is left to pay is measured against the larger of the booked total and what is posted.
                'to_pay_minor' => max(0, max((int) $model->estimated_total_minor, ($balances[$model->id] ?? 0) + $paid) - $paid),
                'deposit_required_minor' => is_array($model->policy_snapshot) ? $policies->depositDueFor($model) : null,
                'folio_ids' => Folio::query()->where('reservation_id', $model->id)->orderBy('id')->pluck('id'),
                'can_open_folios' => (bool) request()->user()?->is_platform_admin || (bool) request()->user()?->can('manage_finance'),
                'card_holds' => $holds->map(fn (PaymentTransaction $tx): array => [
                    'id' => $tx->id,
                    'reference' => $tx->external_reference,
                    'purpose' => $tx->purpose,
                    'status' => $tx->status,
                    'amount_minor' => (int) $tx->amount_minor,
                    'authorized_amount_minor' => (int) $tx->authorized_amount_minor,
                    'currency' => $tx->currency,
                    // The link is only worth handing to the guest while it can still be used.
                    'checkout_url' => self::isOpenHoldLink($tx) ? $tx->checkout_url : null,
                    'link_expires_at' => self::isOpenHoldLink($tx) ? $tx->expires_at?->toIso8601String() : null,
                    'authorization_expires_at' => $tx->authorization_expires_at?->toIso8601String(),
                ])->values(),
                'can_request_hold' => $holds->first(fn (PaymentTransaction $tx): bool => self::blocksNewHold($tx)) === null,
            ],
        ]);
    }

    /**
     * Asks the guest's card to be authorized for incidentals while they check in. The hold lands on
     * the reservation's main folio; only one hold may be open at a time so a double click or a
     * second clerk does not send the guest two links. Capture and release stay with finance.
     */
    public function requestCheckInHold(int $reservation, Request $request, FolioService $folios, CardHoldService $holds): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->with('primaryGuest')->findOrFail($reservation);

        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000000'],
        ]);

        if (! in_array($model->status, ['confirmed', 'checked_in'], true)) {
            return back()->withErrors(['card_hold' => __('errors.card_hold_wrong_status', ['status' => $model->status])]);
        }

        if ($this->cardHolds($model)->contains(fn (PaymentTransaction $tx): bool => self::blocksNewHold($tx))) {
            return back()->withErrors(['card_hold' => __('errors.card_hold_already_open')]);
        }

        $guest = $model->primaryGuest;

        try {
            $hold = $holds->requestHold(
                $folios->getOrCreatePrimaryFolio($model),
                (int) $data['amount_minor'],
                'incidentals',
                array_filter([
                    'name' => trim(($guest?->first_name ?? '') . ' ' . ($guest?->last_name ?? '')),
                    'email' => $guest?->email,
                ]),
                (int) $request->user()->id,
            );
        } catch (\Throwable $e) {
            Log::warning('Check-in card hold failed', ['reservation_id' => $model->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['card_hold' => __('errors.card_hold_not_created', ['reason' => $e->getMessage()])]);
        }

        return back()->with('success', __('flash.card_hold_created', ['ref' => $hold->external_reference]));
    }

    /** @return Collection<int, PaymentTransaction> */
    private function cardHolds(Reservation $reservation): Collection
    {
        $folioIds = Folio::query()->where('reservation_id', $reservation->id)->pluck('id');

        return PaymentTransaction::query()
            ->whereIn('folio_id', $folioIds)
            ->where('capture_method', 'manual')
            ->orderBy('id')
            ->get();
    }

    private static function isOpenHoldLink(PaymentTransaction $tx): bool
    {
        return $tx->status === PaymentTransaction::STATUS_PENDING
            && ($tx->expires_at === null || $tx->expires_at->isFuture());
    }

    /**
     * An unused link that can still be opened, or a card that is still held. An authorization past
     * its expiry no longer holds anything, even when Xendit's expiry webhook has not arrived yet.
     */
    private static function blocksNewHold(PaymentTransaction $tx): bool
    {
        return self::isOpenHoldLink($tx) || $tx->isLiveAuthorization();
    }

    /**
     * Checks a guest in, optionally assigning rooms and recording the identity document first.
     * Everything is validated before anything is written.
     */
    public function checkIn(int $reservation, Request $request, FrontDeskService $frontDesk, TapeChartService $tapeChart): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->with('primaryGuest')->findOrFail($reservation);

        $data = $request->validate([
            'room_assignments' => ['nullable', 'array'],
            'room_assignments.*' => ['integer', 'min:1'],
            'doc_type' => ['nullable', 'required_with:id_number', 'in:' . implode(',', self::DOC_TYPES)],
            'issuing_country' => ['nullable', 'required_with:id_number', 'string', 'size:2'],
            'id_number' => ['nullable', 'string', 'max:64'],
        ]);

        // 0. Status and dates first, so a check-in that cannot happen never assigns rooms or stores an ID.
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();
        if ($model->status !== 'confirmed') {
            return back()->withErrors(['status' => __('errors.check_in_wrong_status', ['status' => $model->status])]);
        }
        if ($model->check_in_date->toDateString() > $businessDate) {
            return back()->withErrors(['status' => __('errors.check_in_not_yet', ['date' => $model->check_in_date->toDateString()])]);
        }

        // 1. Rooms: only active rooms of the booked type that are clean and free for the whole stay.
        $assignments = [];
        foreach (($data['room_assignments'] ?? []) as $stayId => $roomId) {
            /** @var ReservationRoom|null $stay */
            $stay = ReservationRoom::query()->where('reservation_id', $model->id)->where('status', 'active')->find((int) $stayId);
            if ($stay === null || $stay->room_id !== null) {
                return back()->withErrors(['rooms' => __('errors.room_line_not_found')]);
            }
            $candidateIds = array_column($this->assignableRooms($stay), 'id');
            if (! in_array((int) $roomId, $candidateIds, true) || in_array((int) $roomId, $assignments, true)) {
                return back()->withErrors(['rooms' => __('errors.pick_clean_free_room')]);
            }
            $assignments[$stay->id] = (int) $roomId;
        }

        // Rooms already on the booking must not be out of service (C6.2b): move the guest first.
        $outOfService = MaintenanceTicket::outOfServiceRoomIds($property->id);
        $placed = ReservationRoom::query()->with('room:id,room_number')->where('reservation_id', $model->id)->where('status', 'active')
            ->whereNotNull('room_id')->get()
            ->filter(fn (ReservationRoom $rr): bool => in_array((int) $rr->room_id, $outOfService, true));
        if ($placed->isNotEmpty()) {
            $numbers = $placed->map(fn (ReservationRoom $rr) => $rr->room?->room_number)->implode(', ');

            return back()->withErrors(['rooms' => __('errors.room_out_of_service', ['rooms' => $numbers])]);
        }

        // 2. Identity: required when the property says so and nothing is on file yet.
        $idGiven = filled($data['id_number'] ?? null);
        if ($property->require_id_at_check_in && ! $idGiven && ! self::hasIdDocument($model->primaryGuest)) {
            return back()->withErrors(['id_number' => __('errors.id_required')]);
        }

        // 3. Write: assignments, identity, then the check-in itself.
        $assignedNumbers = [];
        try {
            foreach ($assignments as $stayId => $roomId) {
                $tapeChart->moveReservationRoom($property, $stayId, $roomId);
                $assignedNumbers[] = (string) Room::query()->whereKey($roomId)->value('room_number');
            }
        } catch (DomainException $e) {
            return back()->withErrors(['rooms' => $e->getMessage()]);
        }

        if ($idGiven && $model->primaryGuest !== null) {
            $guest = $model->primaryGuest;
            $guest->doc_type = $data['doc_type'];
            $guest->issuing_country = strtoupper((string) $data['issuing_country']);
            $guest->id_number_encrypted = trim((string) $data['id_number']);
            $guest->save();
        }

        try {
            $frontDesk->checkIn($model, (int) $request->user()->id, array_filter([
                'rooms_assigned' => $assignedNumbers ?: null,
                'id_recorded' => $idGiven ?: null,
            ], fn ($v) => $v !== null));
        } catch (\RuntimeException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return redirect("/reservations/{$model->id}")->with('success', __('flash.checked_in', ['code' => $model->confirmation_code]));
    }

    /**
     * Check-out screen (C2.3): every folio with its balance, payment and late-fee actions, and whether
     * this is an early departure.
     */
    public function checkOutPage(int $reservation, Request $request): Response|RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()
            ->where('property_id', $property->id)
            ->with(['primaryGuest', 'reservationRooms.room'])
            ->findOrFail($reservation);

        if ($model->status !== 'checked_in') {
            return redirect("/reservations/{$model->id}")->withErrors(['status' => __('errors.check_out_in_house_only')]);
        }

        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();
        $folios = Folio::query()->where('reservation_id', $model->id)->orderBy('id')->get();
        // Discounts, transfers and reversed charges lower the charges; only payments, refunds and
        // their reversals count as paid.
        $sums = FolioEntry::query()
            ->whereIn('folio_id', $folios->pluck('id'))
            ->get(['id', 'folio_id', 'entry_type', 'amount_minor', 'reversed_entry_id'])
            ->groupBy('folio_id')
            ->map(fn ($entries) => FolioEntry::totals($entries));

        $rows = $folios->map(function (Folio $folio) use ($sums, $model): array {
            $charges = (int) ($sums[$folio->id]['charges'] ?? 0);
            $payments = (int) ($sums[$folio->id]['payments'] ?? 0);

            return [
                'id' => $folio->id,
                'folio_number' => $folio->folio_number,
                'room_number' => $folio->reservation_room_id
                    ? $model->reservationRooms->firstWhere('id', $folio->reservation_room_id)?->room?->room_number
                    : null,
                'status' => $folio->status,
                'charges_minor' => $charges,
                'payments_minor' => $payments,
                'balance_minor' => $charges - $payments,
            ];
        })->values();

        return Inertia::render('FrontDesk/CheckOut', [
            'business_date' => $businessDate,
            'reservation' => [
                'id' => $model->id,
                'confirmation_code' => $model->confirmation_code,
                'group_name' => $model->group_name,
                'check_in_date' => $model->check_in_date->toDateString(),
                'check_out_date' => $model->check_out_date->toDateString(),
                'currency_code' => $model->currency_code,
            ],
            'guest' => [
                'full_name' => trim(($model->primaryGuest->first_name ?? '') . ' ' . ($model->primaryGuest->last_name ?? '')),
                'email' => $model->primaryGuest?->email,
            ],
            'late_check_out' => [
                'check_out_time' => $property->stayRules()['check_out_time'],
                'until' => $property->late_check_out_until,
                'fee_minor' => $property->late_check_out_fee_minor,
            ],
            'early_departure' => $model->check_out_date->toDateString() > $businessDate,
            'arrived_today' => $model->check_in_date->toDateString() >= $businessDate,
            'folios' => $rows,
            'balance_minor' => (int) $rows->sum('balance_minor'),
            'card_holds' => $this->cardHolds($model)
                ->filter(fn (PaymentTransaction $tx): bool => in_array($tx->status, [PaymentTransaction::STATUS_AUTHORIZED, PaymentTransaction::STATUS_PENDING], true))
                ->map(function (PaymentTransaction $tx) use ($rows): array {
                    $live = $tx->isLiveAuthorization();
                    $folioBalance = (int) ($rows->firstWhere('id', $tx->folio_id)['balance_minor'] ?? 0);

                    return [
                        'id' => $tx->id,
                        'reference' => $tx->external_reference,
                        'purpose' => $tx->purpose,
                        'status' => $tx->status,
                        'currency' => $tx->currency,
                        'amount_minor' => (int) $tx->amount_minor,
                        'authorized_amount_minor' => (int) $tx->authorized_amount_minor,
                        'authorization_expires_at' => $tx->authorization_expires_at?->toIso8601String(),
                        'expired' => $tx->status === PaymentTransaction::STATUS_AUTHORIZED && ! $live,
                        'folio_id' => $tx->folio_id,
                        'max_capture_minor' => $live ? max(0, min((int) $tx->authorized_amount_minor, $folioBalance)) : 0,
                        'can_capture' => $live && $folioBalance > 0,
                        'can_release' => $live,
                    ];
                })->values(),
            'cash_shift_open' => CashShift::query()
                ->where('property_id', $property->id)
                ->where('user_id', $request->user()->id)
                ->where('status', 'open')
                ->exists(),
            // Minibar and other extras front desk may sell at the catalog price (C4.1).
            'catalog_items' => CatalogItem::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->orderBy('category')
                ->orderBy('name')
                ->get()
                ->map(fn (CatalogItem $item): array => [
                    'id' => $item->id,
                    'code' => $item->code,
                    'name' => $item->name,
                    'category' => $item->category,
                    'price_minor' => (int) $item->price_minor,
                    'apply_taxes' => (bool) $item->apply_taxes,
                ])
                ->values(),
        ]);
    }

    /**
     * Sells a catalog item (minibar, laundry, ...) onto an open folio of this in-house stay. Front
     * desk only chooses the item and the quantity: the price and taxes come from the catalog.
     */
    public function sellItemAtCheckOut(int $reservation, Request $request, FolioService $folioService): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        $data = $request->validate([
            'folio_id' => ['required', 'integer'],
            'catalog_item_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        if ($model->status !== 'checked_in') {
            return back()->withErrors(['status' => __('errors.item_in_house_only')]);
        }

        $folio = Folio::query()->where('reservation_id', $model->id)->find((int) $data['folio_id']);
        if ($folio === null || $folio->status === 'closed') {
            return back()->withErrors(['folio_id' => __('errors.folio_not_on_stay')]);
        }

        $item = CatalogItem::query()
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->find((int) $data['catalog_item_id']);
        if ($item === null) {
            return back()->withErrors(['catalog_item_id' => __('errors.item_not_in_catalog')]);
        }

        try {
            $line = $folioService->sellCatalogItem(
                $folio,
                $item,
                (int) $data['quantity'],
                CarbonImmutable::parse($property->current_business_date)->toDateString(),
                (int) $request->user()->id,
            )[0];
        } catch (\Throwable $e) {
            return back()->withErrors(['folio_id' => $e->getMessage()]);
        }

        return back()->with('success', __('flash.item_added_to_folio', ['item' => $line->description, 'folio' => $folio->folio_number]));
    }

    /** Takes a payment (cash, EDC, transfer or OTA) on one of this stay's folios, never more than its balance. */
    public function takePayment(int $reservation, Request $request, FolioService $folioService): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        $data = $request->validate([
            'folio_id' => ['required', 'integer'],
            'method' => ['required', Rule::in(FolioEntry::PAYMENT_METHODS)],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:180'],
        ]);

        $folio = Folio::query()->where('reservation_id', $model->id)->where('property_id', $property->id)->findOrFail((int) $data['folio_id']);

        if ((int) $data['amount_minor'] > $folio->balanceMinor()) {
            return back()->withErrors(['amount_minor' => __('errors.amount_over_balance')]);
        }

        $shift = $data['method'] === 'cash'
            ? CashShift::query()->where('property_id', $property->id)->where('user_id', $request->user()->id)->where('status', 'open')->first()
            : null;

        try {
            $folioService->recordPayment(
                $folio,
                $data['method'],
                (int) $data['amount_minor'],
                CarbonImmutable::parse($property->current_business_date)->toDateString(),
                $shift,
                (int) $request->user()->id,
                $data['note'] ?? null,
            );
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->withErrors(['payment' => $data['method'] === 'cash' && $shift === null
                ? __('errors.cash_needs_shift')
                : $e->getMessage()]);
        }

        return back()->with('success', __('flash.payment_recorded'));
    }

    /** Adds a late check-out fee (taxed like other charges) to the master folio. */
    public function lateCheckOutFee(int $reservation, Request $request, FolioService $folioService): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000000']]);

        if ($model->status !== 'checked_in') {
            return back()->withErrors(['status' => __('errors.late_fee_in_house_only')]);
        }

        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();
        $folioService->postAddonCharge(
            $folioService->getOrCreatePrimaryFolio($model),
            "Late check-out ({$businessDate})",
            (int) $data['amount_minor'],
            $businessDate,
            true,
            (int) $request->user()->id,
            category: TaxRule::CATEGORY_ROOM, // room revenue: taxed like the nights, source included
        );

        AuditLog::create([
            'tenant_id' => $model->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'reservation.late_check_out_fee',
            'auditable_type' => Reservation::class,
            'auditable_id' => $model->id,
            'metadata' => ['amount_minor' => (int) $data['amount_minor']],
        ]);

        return back()->with('success', __('flash.late_fee_added'));
    }

    /**
     * Charges the bill to the card held for this stay. Like any payment at the desk it can never
     * exceed what the folio still owes, nor what the card authorized; capturing less releases the
     * rest of the hold back to the guest.
     */
    public function captureHoldAtCheckOut(int $reservation, int $transaction, Request $request, CardHoldService $holds): RedirectResponse
    {
        [$model, $hold] = $this->departingHold($reservation, $transaction);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000000']]);
        $amount = (int) $data['amount_minor'];

        if ($model->status !== 'checked_in') {
            return back()->withErrors(['card_hold' => __('errors.card_hold_capture_in_house_only')]);
        }
        if (! $hold->isLiveAuthorization()) {
            return back()->withErrors(['card_hold' => __('errors.card_hold_not_authorized', ['ref' => $hold->external_reference])]);
        }
        if ($amount > (int) $hold->authorized_amount_minor) {
            return back()->withErrors(['amount_minor' => __('errors.amount_over_authorized', ['amount' => (int) $hold->authorized_amount_minor])]);
        }

        $owed = Folio::query()->whereKey($hold->folio_id)->firstOrFail()->balanceMinor();
        if ($amount > $owed) {
            return back()->withErrors(['amount_minor' => __('errors.capture_over_balance', ['owed' => $owed])]);
        }

        try {
            $holds->capture($hold, $amount, (int) $request->user()->id);
        } catch (DomainException $e) {
            return back()->withErrors(['amount_minor' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::warning('Check-out hold capture failed', ['transaction_id' => $hold->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['card_hold' => __('errors.capture_failed', ['ref' => $hold->external_reference, 'reason' => $e->getMessage()])]);
        }

        return back()->with('success', __('flash.card_hold_captured', ['amount' => $amount, 'ref' => $hold->external_reference]));
    }

    /** Releases the card held for this stay; the blocked funds go back to the guest. */
    public function releaseHoldAtCheckOut(int $reservation, int $transaction, Request $request, CardHoldService $holds): RedirectResponse
    {
        [$model, $hold] = $this->departingHold($reservation, $transaction);

        if ($model->status !== 'checked_in') {
            return back()->withErrors(['card_hold' => __('errors.release_after_check_out')]);
        }

        try {
            $holds->release($hold, (int) $request->user()->id);
        } catch (DomainException $e) {
            return back()->withErrors(['card_hold' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::warning('Check-out hold release failed', ['transaction_id' => $hold->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['card_hold' => __('errors.release_failed', ['ref' => $hold->external_reference, 'reason' => $e->getMessage()])]);
        }

        return back()->with('success', __('flash.card_hold_released', ['ref' => $hold->external_reference]));
    }

    /**
     * The reservation in the active property and one of its own card holds.
     *
     * @return array{0: Reservation, 1: PaymentTransaction}
     */
    private function departingHold(int $reservation, int $transaction): array
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);
        $hold = $this->cardHolds($model)->firstWhere('id', $transaction);
        abort_if($hold === null, 404);

        return [$model, $hold];
    }

    /**
     * Checks the guest out. Before the booked departure date it must be confirmed as an early
     * departure: the unused nights are released first. Every folio must be settled.
     */
    public function checkOut(int $reservation, Request $request, FrontDeskService $frontDesk, ReservationBookingService $booking, PaymentLinkCanceller $paymentLinks): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->with('primaryGuest')->findOrFail($reservation);

        $data = $request->validate([
            'early_departure' => ['sometimes', 'boolean'],
            'email_receipt' => ['sometimes', 'boolean'],
        ]);

        if ($model->status !== 'checked_in') {
            return back()->withErrors(['status' => __('errors.check_out_wrong_status', ['status' => $model->status])]);
        }

        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();
        $bookedOut = $model->check_out_date->toDateString();
        $early = $bookedOut > $businessDate->toDateString();

        // Checked again inside the check-out itself; here so an early departure is not shortened first.
        $liveHold = $this->cardHolds($model)->first(fn (PaymentTransaction $tx): bool => $tx->isLiveAuthorization());
        if ($liveHold !== null) {
            return back()->withErrors(['status' => __('errors.live_hold_blocks_check_out', ['ref' => $liveHold->external_reference])]);
        }

        if ($early) {
            if (! ($data['early_departure'] ?? false)) {
                return back()->withErrors(['status' => __('errors.confirm_early_departure', ['date' => $bookedOut])]);
            }
            if ($model->check_in_date->toDateString() >= $businessDate->toDateString()) {
                return back()->withErrors(['status' => __('errors.early_departure_on_arrival_day')]);
            }

            // Settle what is owed first: never shorten a stay that still has money to collect. A
            // credit is different: it is the unused nights paid ahead, and only once the stay is
            // shortened to today can it be handed back (refunds wait for the stay to end).
            $owing = Folio::query()->where('reservation_id', $model->id)->get()->contains(fn (Folio $f): bool => $f->balanceMinor() > 0);
            if ($owing) {
                return back()->withErrors(['status' => __('errors.settle_before_early_departure')]);
            }

            $booking->changeDates($model, CarbonImmutable::parse($model->check_in_date), $businessDate);
        }

        try {
            $frontDesk->checkOut($model->fresh(), (int) $request->user()->id, $early
                ? ['early_departure' => true, 'booked_check_out_date' => $bookedOut]
                : []);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        $sent = false;
        if (($data['email_receipt'] ?? false) && filled($model->primaryGuest?->email)) {
            // A mail outage must not undo a completed check-out: failures are logged on the reservation.
            $mailer = app(GuestMailer::class);
            $sent = Folio::query()->where('reservation_id', $model->id)->orderBy('id')->get()
                ->map(fn (Folio $folio) => $mailer->send($property, $model, (string) $model->primaryGuest->email, 'receipt', new FolioReceiptMail($folio), (int) $request->user()->id))
                ->every(fn (GuestEmail $email): bool => $email->status !== GuestEmail::STATUS_FAILED);
        }

        $note = '';
        if ($sent) {
            // The log mailer only writes the message to the server log: nothing reaches the guest.
            $note = config('mail.default') === 'log'
                ? ' ' . __('flash.receipt_not_sent')
                : ' ' . __('flash.receipt_sent');
        }

        $note .= PaymentLinkCanceller::openLinksWarning($paymentLinks->pendingReferences($model));

        return redirect("/reservations/{$model->id}")->with('success', __('flash.checked_out', ['code' => $model->confirmation_code]) . $note);
    }

    /** Printable receipt for one folio of this stay, for staff without finance access. */
    public function receipt(int $reservation, int $folio): View
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        return view('invoices.folio', FolioInvoiceData::for(
            Folio::query()->where('reservation_id', $model->id)->findOrFail($folio)
        ));
    }

    /**
     * Rooms a booked room can be given at check-in: same type, active, clean or inspected, and
     * free on every night of the stay.
     *
     * @return list<array{id: int, room_number: string, housekeeping_status: string}>
     */
    private function assignableRooms(ReservationRoom $stay): array
    {
        $nights = app(InventoryHorizonService::class)->expandNights(
            CarbonImmutable::parse($stay->check_in_date),
            CarbonImmutable::parse($stay->check_out_date),
        );

        $busy = RoomNight::query()
            ->where('property_id', $stay->property_id)
            ->whereIn('stay_date', $nights)
            ->pluck('room_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        return Room::query()
            ->where('property_id', $stay->property_id)
            ->where('room_type_id', $stay->room_type_id)
            ->where('is_active', true)
            ->whereIn('housekeeping_status', ['clean', 'inspected'])
            ->whereNotIn('id', array_merge($busy, MaintenanceTicket::outOfServiceRoomIds((int) $stay->property_id)))
            ->orderBy('room_number')
            ->get(['id', 'room_number', 'housekeeping_status'])
            ->map(fn (Room $room): array => [
                'id' => $room->id,
                'room_number' => $room->room_number,
                'housekeeping_status' => $room->housekeeping_status,
            ])
            ->values()
            ->all();
    }

    public static function hasIdDocument(?Guest $guest): bool
    {
        return $guest !== null && (filled($guest->id_number_hash) || filled($guest->getRawOriginal('id_number_encrypted')));
    }

    /** @param  array<int, int>  $balances */
    private function row(Reservation $r, array $balances, bool $isArrival): array
    {
        $rooms = $r->reservationRooms->where('status', 'active')->values();

        $blocker = null;
        if ($isArrival) {
            if ($rooms->contains(fn (ReservationRoom $rr): bool => $rr->room_id === null)) {
                $blocker = 'unassigned';
            } elseif ($rooms->contains(fn (ReservationRoom $rr): bool => in_array((int) $rr->room_id, $this->outOfService, true))) {
                $blocker = 'room_out_of_service';
            } elseif ($rooms->contains(fn (ReservationRoom $rr): bool => ! in_array($rr->room?->housekeeping_status, ['clean', 'inspected'], true))) {
                $blocker = 'room_not_clean';
            } elseif ($this->idRequired && ! self::hasIdDocument($r->primaryGuest)) {
                $blocker = 'missing_id';
            }
        }

        $guest = $r->primaryGuest;
        $notes = trim((string) $r->notes);

        return [
            'id' => $r->id,
            'confirmation_code' => $r->confirmation_code,
            'guest_name' => trim(($guest->first_name ?? '') . ' ' . ($guest->last_name ?? '')),
            'group_name' => $r->group_name,
            'source' => $r->source,
            // What the desk checks before serving the guest, without opening the booking.
            'has_id' => self::hasIdDocument($guest),
            'is_vip' => (bool) $guest?->is_vip,
            'is_blacklisted' => (bool) $guest?->is_blacklisted,
            'notes' => $notes === '' ? null : mb_substr($notes, 0, 300),
            // An arrival due on an earlier day and not checked in yet; a guest past their departure.
            'late' => $isArrival && $r->check_in_date->toDateString() < $this->businessDate,
            'overdue' => ! $isArrival && $r->check_out_date->toDateString() < $this->businessDate,
            'check_in_date' => $r->check_in_date->toDateString(),
            'check_out_date' => $r->check_out_date->toDateString(),
            'nights' => (int) $r->check_in_date->diffInDays($r->check_out_date),
            'adults' => (int) $r->adults,
            'children' => (int) $r->children,
            'currency_code' => $r->currency_code,
            'balance_minor' => $balances[$r->id] ?? 0,
            'rooms' => $rooms->map(fn (ReservationRoom $rr): array => [
                'room_number' => $rr->room?->room_number,
                'room_type' => $rr->roomType?->name,
                'housekeeping_status' => $rr->room?->housekeeping_status,
            ])->values()->all(),
            'ready' => $isArrival ? $blocker === null : null,
            'blocker' => $blocker,
        ];
    }
}
