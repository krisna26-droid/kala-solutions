<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\TaxRule;
use App\Services\Booking\ReadCommittedTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FolioService
{
    public function __construct(private readonly TaxCalculatorService $taxCalculator) {}

    /**
     * The reservation's master folio: the oldest folio not dedicated to a single room.
     * Shared charges (add-ons, fees, deposits) go here.
     */
    public function getOrCreatePrimaryFolio(Reservation $reservation): Folio
    {
        return Folio::query()->orderBy('id')->firstOrCreate(
            [
                'property_id' => $reservation->property_id,
                'reservation_id' => $reservation->id,
                'reservation_room_id' => null,
            ],
            [
                'tenant_id' => $reservation->tenant_id,
                'folio_number' => 'FOL-' . $reservation->confirmation_code,
                'currency_code' => $reservation->currency_code,
                'status' => 'open',
            ]
        );
    }

    /** Where a room's nightly charges go: its own folio when the group is billed per room, else the master. */
    public function folioForRoom(Reservation $reservation, ReservationRoom $roomStay): Folio
    {
        return Folio::query()
            ->where('reservation_id', $reservation->id)
            ->where('reservation_room_id', $roomStay->id)
            ->orderBy('id')
            ->first()
            ?? $this->getOrCreatePrimaryFolio($reservation);
    }

    public function isBilledPerRoom(Reservation $reservation): bool
    {
        return Folio::query()
            ->where('reservation_id', $reservation->id)
            ->whereNotNull('reservation_room_id')
            ->exists();
    }

    /**
     * Gives every active room of the reservation its own folio (idempotent). The master folio is
     * created first if needed and keeps everything already posted.
     *
     * @return list<Folio> the folios created by this call
     */
    public function createRoomFolios(Reservation $reservation): array
    {
        $this->getOrCreatePrimaryFolio($reservation);

        $created = [];
        $rooms = ReservationRoom::query()
            ->where('reservation_id', $reservation->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        foreach ($rooms as $roomStay) {
            $folio = Folio::query()->firstOrCreate(
                [
                    'property_id' => $reservation->property_id,
                    'reservation_id' => $reservation->id,
                    'reservation_room_id' => $roomStay->id,
                ],
                [
                    'tenant_id' => $reservation->tenant_id,
                    'folio_number' => "FOL-{$reservation->confirmation_code}-RM{$roomStay->id}",
                    'currency_code' => $reservation->currency_code,
                    'status' => 'open',
                ]
            );

            if ($folio->wasRecentlyCreated) {
                $created[] = $folio;
            }
        }

        return $created;
    }

    /**
     * Post a single night room charge + configured property taxes idempotently.
     * A night is posted once per reservation, whichever of its folios holds it.
     *
     * @return list<FolioEntry>
     */
    public function postRoomNightWithTaxes(
        Folio $folio,
        ReservationRoom $resRoom,
        string $businessDate,
        int $rateMinor,
        ?int $userId = null
    ): array {
        $baseKey = "night:{$resRoom->id}:{$businessDate}:room";

        $reservationFolios = Folio::query()->where('reservation_id', $folio->reservation_id)->select('id');
        if (FolioEntry::query()->whereIn('folio_id', $reservationFolios)->where('idempotency_key', $baseKey)->exists()) {
            return [];
        }

        // Rules left out for the booking's source (for example a channel that collects the tax) are not charged.
        $source = Reservation::withoutGlobalScopes()->whereKey($resRoom->reservation_id)->value('source');
        $rules = TaxRule::forCharge((int) $folio->property_id, TaxRule::CATEGORY_ROOM, $source === null ? null : (string) $source);

        $calc = $this->taxCalculator->calculate($rateMinor, $rules);
        $entries = [];

        $entries[] = $roomCharge = FolioEntry::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'reservation_room_id' => $resRoom->id,
            'business_date' => $businessDate,
            'entry_type' => 'room_charge',
            'description' => "Room Charge ({$businessDate})",
            'amount_minor' => $calc['net_minor'],
            'currency_code' => $folio->currency_code,
            'idempotency_key' => $baseKey,
            'posted_by_user_id' => $userId,
        ]);

        foreach ($calc['lines'] as $line) {
            if ($line['amount_minor'] === 0) {
                continue;
            }
            $entries[] = FolioEntry::create([
                'tenant_id' => $folio->tenant_id,
                'property_id' => $folio->property_id,
                'folio_id' => $folio->id,
                'reservation_room_id' => $resRoom->id,
                'business_date' => $businessDate,
                'entry_type' => $line['entry_type'],
                'description' => "{$line['name']} ({$businessDate})",
                'amount_minor' => $line['amount_minor'],
                'currency_code' => $folio->currency_code,
                'idempotency_key' => "night:{$resRoom->id}:{$businessDate}:tax:{$line['code']}",
                'posted_by_user_id' => $userId,
                'parent_entry_id' => $roomCharge->id,
            ]);
        }

        // A stay paid ahead (deposit or full prepayment) is settled while in credit; it owes again
        // once its nights outgrow what was paid.
        if ($folio->status === 'settled' && $folio->balanceMinor() > 0) {
            $folio->status = 'open';
            $folio->save();
        }

        return $entries;
    }

    public function recordPayment(
        Folio $folio,
        string $method,
        int $amountMinor,
        string $businessDate,
        ?CashShift $cashShift = null,
        ?int $userId = null,
        ?string $note = null
    ): FolioEntry {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException(__('errors.amount_positive'));
        }
        ClosedFolioException::unlessOpen($folio);

        if (! in_array($method, FolioEntry::PAYMENT_METHODS, true)) {
            throw new \InvalidArgumentException(__('errors.payment_method_unsupported', ['method' => $method]));
        }
        $note = $note === null ? null : trim($note);
        if (in_array($method, FolioEntry::REFERENCED_PAYMENT_METHODS, true) && mb_strlen((string) $note) < 3) {
            throw new \InvalidArgumentException(__('errors.payment_reference_required'));
        }

        if ($method === 'cash' && ($cashShift === null || $cashShift->status !== 'open')) {
            throw new \RuntimeException(__('errors.cash_needs_shift'));
        }

        $entry = FolioEntry::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'business_date' => $businessDate,
            'entry_type' => 'payment_' . $method,
            'description' => $note ?: ('Payment via ' . strtoupper($method)),
            'amount_minor' => -$amountMinor,
            'currency_code' => $folio->currency_code,
            'cash_shift_id' => $method === 'cash' ? $cashShift?->id : null,
            'posted_by_user_id' => $userId,
        ]);

        if ($folio->balanceMinor() <= 0) {
            $folio->status = 'settled';
            $folio->save();
        }

        return $entry;
    }

    /**
     * Money the guest paid before go-live in the system the booking was imported from. It lowers
     * what is left to pay here, but no till or account of this property received it.
     */
    public function recordPriorPayment(Folio $folio, int $amountMinor, string $businessDate, ?int $userId, string $description): FolioEntry
    {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException(__('errors.amount_positive'));
        }
        ClosedFolioException::unlessOpen($folio);

        $entry = FolioEntry::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'business_date' => $businessDate,
            'entry_type' => FolioEntry::PRIOR_PAYMENT,
            'description' => mb_substr($description, 0, 200),
            'amount_minor' => -$amountMinor,
            'currency_code' => $folio->currency_code,
            'posted_by_user_id' => $userId,
        ]);

        if ($folio->balanceMinor() <= 0) {
            $folio->status = 'settled';
            $folio->save();
        }

        return $entry;
    }

    public function reverseEntry(FolioEntry $entry, string $reason, int $actorId): FolioEntry
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException(__('errors.reversal_reason_required'));
        }

        if ($entry->entry_type === 'reversal') {
            throw new \RuntimeException(__('errors.reverse_a_reversal'));
        }

        if (FolioEntry::query()->where('reversed_entry_id', $entry->id)->exists()) {
            throw new \RuntimeException(__('errors.already_reversed'));
        }

        if ($this->activeDiscounts($entry)->isNotEmpty()) {
            throw new \RuntimeException(__('errors.reverse_discount_first'));
        }
        // A moved line is billed on the folio it went to: undo the move instead.
        if ($entry->entry_type !== 'transfer_out' && $this->isMoved($entry)) {
            throw new \RuntimeException(__('errors.reverse_moved_line'));
        }
        if ($entry->entry_type === 'transfer_in' && $entry->parent_entry_id !== null) {
            throw new \RuntimeException(__('errors.reverse_transfer_in'));
        }
        if ($entry->entry_type === 'transfer_out') {
            return $this->reverseMove($entry, $reason, $actorId);
        }

        $parent = $entry->parent_entry_id !== null ? FolioEntry::query()->find($entry->parent_entry_id) : null;
        if ($parent !== null && $parent->entry_type === 'discount') {
            throw new \RuntimeException(__('errors.tax_cut_part_of_discount'));
        }
        // A service charge or tax line of a discounted charge stays until the discount is undone.
        // (A discount's own parent is the charge it reduces: that is the discount being undone.)
        if ($parent !== null && $entry->entry_type !== 'discount' && $this->activeDiscounts($parent)->isNotEmpty()) {
            throw new \RuntimeException(__('errors.parent_has_discount'));
        }

        if ($entry->entry_type === 'discount') {
            // The discount and its service charge and tax cuts are undone together.
            return DB::transaction(function () use ($entry, $reason, $actorId): FolioEntry {
                foreach (FolioEntry::query()->where('parent_entry_id', $entry->id)->orderBy('id')->get() as $cut) {
                    $this->postReversal($cut, $reason, $actorId);
                }

                return $this->postReversal($entry, $reason, $actorId);
            });
        }

        return $this->postReversal($entry, $reason, $actorId);
    }

    /**
     * Undoes a move: the transfer out on the folio the line left and the transfer in on the folio it
     * went to are reversed together, so the line is billed on its own folio again. Moves recorded
     * before the two were linked are reversed on this folio alone, as before.
     */
    private function reverseMove(FolioEntry $out, string $reason, int $actorId): FolioEntry
    {
        $in = FolioEntry::query()->where('entry_type', 'transfer_in')->where('parent_entry_id', $out->id)->first();
        if ($in === null) {
            return $this->postReversal($out, $reason, $actorId);
        }
        if (FolioEntry::query()->where('reversed_entry_id', $in->id)->exists()) {
            throw new \RuntimeException(__('errors.already_reversed'));
        }
        if ($this->isMoved($in)) {
            throw new \RuntimeException(__('errors.reverse_moved_line'));
        }

        return DB::transaction(function () use ($out, $in, $reason, $actorId): FolioEntry {
            $this->postReversal($in, $reason, $actorId);

            return $this->postReversal($out, $reason, $actorId);
        });
    }

    private function postReversal(FolioEntry $entry, string $reason, int $actorId): FolioEntry
    {
        $reversal = FolioEntry::create([
            'tenant_id' => $entry->tenant_id,
            'property_id' => $entry->property_id,
            'folio_id' => $entry->folio_id,
            'reservation_room_id' => $entry->reservation_room_id,
            'business_date' => $entry->business_date->toDateString(),
            'entry_type' => 'reversal',
            'description' => 'Reversal: ' . $entry->description,
            'amount_minor' => -$entry->amount_minor,
            'currency_code' => $entry->currency_code,
            'reversed_entry_id' => $entry->id,
            'posted_by_user_id' => $actorId,
            'reason' => $reason,
        ]);

        AuditLog::create([
            'tenant_id' => $entry->tenant_id,
            'actor_id' => $actorId,
            'action' => 'folio.entry_reversed',
            'auditable_type' => FolioEntry::class,
            'auditable_id' => $entry->id,
            'metadata' => [
                'reversal_entry_id' => $reversal->id,
                'amount_minor' => $reversal->amount_minor,
                'reason' => $reason,
            ],
        ]);

        return $reversal;
    }

    /**
     * Post an incidental / add-on charge (e.g. Airport Pickup, Spa, Minibar) with optional property taxes.
     *
     * @return list<FolioEntry>
     */
    public function postAddonCharge(
        Folio $folio,
        string $description,
        int $amountMinor,
        string $businessDate,
        bool $applyTaxes = true,
        ?int $userId = null,
        ?CatalogItem $item = null,
        ?int $quantity = null,
        ?string $idempotencyKey = null,
        ?string $category = null
    ): array {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException(__('errors.amount_positive'));
        }
        // A keyed posting (an extra booked with the stay, C8.2c) is made at most once per reservation.
        if ($idempotencyKey !== null) {
            $reservationFolios = Folio::query()->where('reservation_id', $folio->reservation_id)->select('id');
            if (FolioEntry::query()->whereIn('folio_id', $reservationFolios)->where('idempotency_key', $idempotencyKey)->exists()) {
                return [];
            }
        }
        // A catalog sale records what was sold and how many on the charge line itself.
        $sold = $item === null ? [] : ['catalog_item_id' => $item->id, 'quantity' => $quantity];
        ClosedFolioException::unlessOpen($folio);

        $entries = [];

        if ($applyTaxes) {
            // Taxed by the rules that cover the charge's kind: the item's category, or what staff
            // picked, else "other". Room revenue (a late check-out fee) also follows the booking source.
            $category ??= $item?->category ?? 'other';
            $source = $category === TaxRule::CATEGORY_ROOM && $folio->reservation_id !== null
                ? Reservation::withoutGlobalScopes()->whereKey($folio->reservation_id)->value('source')
                : null;
            $rules = TaxRule::forCharge((int) $folio->property_id, $category, $source === null ? null : (string) $source);

            $calc = $this->taxCalculator->calculate($amountMinor, $rules);

            $entries[] = $charge = FolioEntry::create([
                'tenant_id' => $folio->tenant_id,
                'property_id' => $folio->property_id,
                'folio_id' => $folio->id,
                'business_date' => $businessDate,
                'entry_type' => 'addon',
                'description' => $description,
                'amount_minor' => $calc['net_minor'],
                'currency_code' => $folio->currency_code,
                'idempotency_key' => $idempotencyKey,
                'posted_by_user_id' => $userId,
            ] + $sold);

            foreach ($calc['lines'] as $line) {
                if ($line['amount_minor'] === 0) {
                    continue;
                }
                $entries[] = FolioEntry::create([
                    'tenant_id' => $folio->tenant_id,
                    'property_id' => $folio->property_id,
                    'folio_id' => $folio->id,
                    'business_date' => $businessDate,
                    'entry_type' => $line['entry_type'],
                    'description' => "{$line['name']} - {$description}",
                    'amount_minor' => $line['amount_minor'],
                    'currency_code' => $folio->currency_code,
                    'idempotency_key' => $idempotencyKey !== null ? "{$idempotencyKey}:tax:{$line['code']}" : null,
                    'posted_by_user_id' => $userId,
                    'parent_entry_id' => $charge->id,
                ]);
            }
        } else {
            $entries[] = FolioEntry::create([
                'tenant_id' => $folio->tenant_id,
                'property_id' => $folio->property_id,
                'folio_id' => $folio->id,
                'business_date' => $businessDate,
                'entry_type' => 'addon',
                'description' => $description,
                'amount_minor' => $amountMinor,
                'currency_code' => $folio->currency_code,
                'idempotency_key' => $idempotencyKey,
                'posted_by_user_id' => $userId,
            ] + $sold);
        }

        if ($folio->status === 'settled' && $folio->balanceMinor() > 0) {
            $folio->status = 'open';
            $folio->save();
        }

        return $entries;
    }

    /**
     * Sells a catalog item (C4.1): the catalog's price times the quantity, taxed as the item says,
     * recorded with the item and the quantity. Callers check the item is active and belongs to the
     * folio's property.
     *
     * @return list<FolioEntry>
     */
    public function sellCatalogItem(Folio $folio, CatalogItem $item, int $quantity, string $businessDate, ?int $userId = null): array
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException(__('errors.quantity_min'));
        }

        return $this->postAddonCharge(
            $folio,
            $quantity > 1 ? "{$item->name} × {$quantity}" : $item->name,
            (int) $item->price_minor * $quantity,
            $businessDate,
            (bool) $item->apply_taxes,
            $userId,
            $item,
            $quantity,
        );
    }

    /**
     * Post a cancellation or no-show fee. Untaxed room revenue, posted at most once per reservation and type.
     */
    public function postPenaltyFee(
        Folio $folio,
        string $entryType,
        int $amountMinor,
        string $businessDate,
        string $description,
        ?int $userId = null
    ): ?FolioEntry {
        if (! in_array($entryType, ['cancellation_fee', 'no_show_fee'], true)) {
            throw new \InvalidArgumentException("Unsupported penalty entry type: {$entryType}");
        }

        if ($amountMinor <= 0) {
            return null;
        }

        $key = "penalty:{$folio->reservation_id}:{$entryType}";
        if (FolioEntry::query()->where('folio_id', $folio->id)->where('idempotency_key', $key)->exists()) {
            return null;
        }

        $entry = FolioEntry::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'business_date' => $businessDate,
            'entry_type' => $entryType,
            'description' => $description,
            'amount_minor' => $amountMinor,
            'currency_code' => $folio->currency_code,
            'idempotency_key' => $key,
            'posted_by_user_id' => $userId,
        ]);

        if ($folio->status === 'settled' && $folio->balanceMinor() > 0) {
            $folio->status = 'open';
            $folio->save();
        }

        return $entry;
    }

    /**
     * Create an additional split folio (e.g. Company / Extras) under the same reservation.
     */
    public function createSplitFolio(Reservation $reservation): Folio
    {
        if ($reservation->status === 'checked_out') {
            throw new \RuntimeException(__('errors.split_after_check_out', ['code' => $reservation->confirmation_code]));
        }

        $count = Folio::query()
            ->where('property_id', $reservation->property_id)
            ->where('reservation_id', $reservation->id)
            ->count();

        $seq = $count + 1;

        return Folio::create([
            'tenant_id' => $reservation->tenant_id,
            'property_id' => $reservation->property_id,
            'reservation_id' => $reservation->id,
            'folio_number' => "FOL-{$reservation->confirmation_code}-{$seq}",
            'currency_code' => $reservation->currency_code,
            'status' => 'open',
        ]);
    }

    /**
     * C4.2: what is still left of a charge line to discount (its amount minus discounts that were
     * not reversed); null for lines that cannot be discounted at all.
     */
    public function discountableMinor(FolioEntry $entry, ?Collection $folioEntries = null): ?int
    {
        if (! in_array($entry->entry_type, FolioEntry::DISCOUNTABLE_TYPES, true) || (int) $entry->amount_minor <= 0) {
            return null;
        }

        // The folio's entries when the caller already has them (one query per page, not per line).
        $all = $folioEntries ?? FolioEntry::query()->where('folio_id', $entry->folio_id)->get();
        $reversed = $all->whereNotNull('reversed_entry_id')->pluck('reversed_entry_id')->map(fn ($id) => (int) $id)->all();
        if (in_array((int) $entry->id, $reversed, true)) {
            return null;
        }
        // A charge moved to another folio is billed there; it is not discounted where it left.
        $moved = $all->where('entry_type', 'transfer_out')->where('parent_entry_id', $entry->id)
            ->reject(fn (FolioEntry $out): bool => in_array((int) $out->id, $reversed, true));
        if ($moved->isNotEmpty()) {
            return null;
        }

        $discounted = (int) $all
            ->where('parent_entry_id', $entry->id)
            ->where('entry_type', 'discount')
            ->reject(fn (FolioEntry $d): bool => in_array((int) $d->id, $reversed, true))
            ->sum('amount_minor');

        return max(0, (int) $entry->amount_minor + $discounted);
    }

    /**
     * Discounts a charge line by a percentage of its price or by an amount, never beyond what is
     * left of it. The service charge and tax lines posted with the charge are cut in the same
     * proportion, so the guest is not taxed on money they did not pay. Lines posted before charges
     * and their taxes were linked get the discount on the charge alone.
     *
     * @param  'percent'|'amount'  $type
     * @param  int  $value  basis points for percent (1000 = 10%), minor units for amount
     */
    public function discountEntry(FolioEntry $entry, string $type, int $value, string $reason, int $actorId): FolioEntry
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException(__('errors.discount_reason_required'));
        }

        return DB::transaction(function () use ($entry, $type, $value, $reason, $actorId): FolioEntry {
            $folio = Folio::query()->whereKey($entry->folio_id)->lockForUpdate()->firstOrFail();
            ClosedFolioException::unlessOpen($folio);

            $remaining = $this->discountableMinor($entry);
            if ($remaining === null) {
                throw new DiscountNotAllowedException(__('errors.discount_not_allowed'));
            }

            $base = (int) $entry->amount_minor;
            $amount = $type === 'percent' ? (int) round($base * $value / 10000) : $value;
            if ($amount < 1) {
                throw new DiscountTooLargeException(__('errors.discount_too_small'));
            }
            if ($amount > $remaining) {
                throw new DiscountTooLargeException(__('errors.discount_over_remaining', ['remaining' => $remaining]));
            }

            $discount = FolioEntry::create([
                'tenant_id' => $entry->tenant_id,
                'property_id' => $entry->property_id,
                'folio_id' => $entry->folio_id,
                'reservation_room_id' => $entry->reservation_room_id,
                'business_date' => $entry->business_date->toDateString(),
                'entry_type' => 'discount',
                'description' => ($type === 'percent'
                    ? 'Diskon ' . rtrim(rtrim(number_format($value / 100, 2, '.', ''), '0'), '.') . '%: '
                    : 'Diskon: ') . $entry->description,
                'amount_minor' => -$amount,
                'currency_code' => $entry->currency_code,
                'posted_by_user_id' => $actorId,
                'reason' => $reason,
                'parent_entry_id' => $entry->id,
            ]);

            $cuts = [];
            $children = FolioEntry::query()
                ->where('parent_entry_id', $entry->id)
                ->where('entry_type', '!=', 'discount')
                ->where('amount_minor', '>', 0)
                ->orderBy('id')
                ->get();
            foreach ($children as $child) {
                if (FolioEntry::query()->where('reversed_entry_id', $child->id)->exists()) {
                    continue;
                }
                $cut = (int) round((int) $child->amount_minor * $amount / $base);
                if ($cut < 1) {
                    continue;
                }
                $cuts[] = FolioEntry::create([
                    'tenant_id' => $child->tenant_id,
                    'property_id' => $child->property_id,
                    'folio_id' => $child->folio_id,
                    'reservation_room_id' => $child->reservation_room_id,
                    'business_date' => $child->business_date->toDateString(),
                    'entry_type' => $child->entry_type,
                    'description' => 'Diskon: ' . $child->description,
                    'amount_minor' => -$cut,
                    'currency_code' => $child->currency_code,
                    'posted_by_user_id' => $actorId,
                    'reason' => $reason,
                    'parent_entry_id' => $discount->id,
                ]);
            }

            AuditLog::create([
                'tenant_id' => $entry->tenant_id,
                'actor_id' => $actorId,
                'action' => 'folio.discount_posted',
                'auditable_type' => FolioEntry::class,
                'auditable_id' => $entry->id,
                'metadata' => [
                    'discount_entry_id' => $discount->id,
                    'type' => $type,
                    'value' => $value,
                    'amount_minor' => -$amount,
                    'tax_cuts_minor' => array_sum(array_map(fn (FolioEntry $c): int => (int) $c->amount_minor, $cuts)),
                    'reason' => $reason,
                ],
            ]);

            return $discount;
        });
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, FolioEntry> */
    private function activeDiscounts(FolioEntry $entry)
    {
        return FolioEntry::query()
            ->where('parent_entry_id', $entry->id)
            ->where('entry_type', 'discount')
            ->whereNotIn('id', FolioEntry::query()->where('folio_id', $entry->folio_id)->whereNotNull('reversed_entry_id')->select('reversed_entry_id'))
            ->get();
    }

    /**
     * Append-only transfer of a charge from one folio to another folio of the same reservation, or
     * from a guest's folio onto an open house account (a drink on the house). The charge moves with
     * the service charge and tax posted for it, so nobody is left paying tax on what they no longer
     * owe. Each moved line gets a transfer_out pointing at it, so it cannot be moved twice.
     *
     * @return array{out: FolioEntry, in: FolioEntry}  the pair of the charge itself
     */
    public function transferEntry(FolioEntry $entry, Folio $targetFolio, int $actorId): array
    {
        if ($entry->folio_id === $targetFolio->id) {
            throw new \InvalidArgumentException(__('errors.transfer_same_folio'));
        }

        $sourceFolio = Folio::query()->findOrFail($entry->folio_id);
        if ($sourceFolio->isHouseAccount()) {
            throw new \RuntimeException(__('errors.transfer_from_house_account'));
        }
        if ($targetFolio->isHouseAccount()) {
            if (! $targetFolio->houseAccount?->isOpen()) {
                throw new \RuntimeException(__('errors.house_account_closed'));
            }
        } elseif ($sourceFolio->reservation_id !== $targetFolio->reservation_id) {
            throw new \RuntimeException(__('errors.transfer_other_reservation'));
        }
        ClosedFolioException::unlessOpen($sourceFolio);
        ClosedFolioException::unlessOpen($targetFolio);

        if (in_array($entry->entry_type, ['service_charge', 'tax'], true) && $entry->parent_entry_id !== null) {
            throw new \RuntimeException(__('errors.transfer_with_charge'));
        }
        if ($entry->entry_type === 'reversal' || $entry->amount_minor <= 0) {
            throw new \RuntimeException(__('errors.transfer_charges_only'));
        }
        if ($this->isReversed($entry)) {
            throw new \RuntimeException(__('errors.already_reversed'));
        }
        if ($this->isMoved($entry)) {
            throw new \RuntimeException(__('errors.transfer_already_moved'));
        }
        if ($this->activeDiscounts($entry)->isNotEmpty()) {
            throw new \RuntimeException(__('errors.transfer_discounted'));
        }

        // The service charge and tax posted for this charge, still standing on the source folio.
        $lines = collect([$entry])->merge(
            FolioEntry::query()
                ->where('folio_id', $sourceFolio->id)
                ->where('parent_entry_id', $entry->id)
                ->whereIn('entry_type', ['service_charge', 'tax'])
                ->orderBy('id')
                ->get()
                ->reject(fn (FolioEntry $line): bool => $this->isReversed($line) || $this->isMoved($line))
        );

        return DB::transaction(function () use ($entry, $lines, $sourceFolio, $targetFolio, $actorId): array {
            $pairs = [];
            foreach ($lines as $line) {
                $out = FolioEntry::create([
                    'tenant_id' => $line->tenant_id,
                    'property_id' => $line->property_id,
                    'folio_id' => $sourceFolio->id,
                    'reservation_room_id' => $line->reservation_room_id,
                    'business_date' => $line->business_date->toDateString(),
                    'entry_type' => 'transfer_out',
                    'description' => mb_substr("Transfer to {$targetFolio->folio_number}: {$line->description}", 0, 200),
                    'amount_minor' => -$line->amount_minor,
                    'currency_code' => $line->currency_code,
                    'parent_entry_id' => $line->id,
                    'posted_by_user_id' => $actorId,
                ]);

                $in = FolioEntry::create([
                    'tenant_id' => $line->tenant_id,
                    'property_id' => $line->property_id,
                    'folio_id' => $targetFolio->id,
                    'reservation_room_id' => $targetFolio->isHouseAccount() ? null : $line->reservation_room_id,
                    'business_date' => $line->business_date->toDateString(),
                    'entry_type' => 'transfer_in',
                    'description' => mb_substr("Transfer from {$sourceFolio->folio_number}: {$line->description}", 0, 200),
                    'amount_minor' => $line->amount_minor,
                    'currency_code' => $line->currency_code,
                    // Links the pair, so undoing the move reverses both lines.
                    'parent_entry_id' => $out->id,
                    'posted_by_user_id' => $actorId,
                ]);
                $pairs[$line->id] = ['out' => $out, 'in' => $in];
            }

            if ($targetFolio->status === 'settled' && $targetFolio->balanceMinor() > 0) {
                $targetFolio->forceFill(['status' => 'open'])->save();
            }

            AuditLog::create([
                'tenant_id' => $entry->tenant_id,
                'actor_id' => $actorId,
                'action' => 'folio.entry_transferred',
                'auditable_type' => FolioEntry::class,
                'auditable_id' => $entry->id,
                'metadata' => [
                    'from_folio_id' => $sourceFolio->id,
                    'to_folio_id' => $targetFolio->id,
                    'amount_minor' => (int) $lines->sum('amount_minor'),
                    'lines' => $lines->count(),
                ],
            ]);

            return $pairs[$entry->id];
        });
    }

    /** Whether a reversal of this line stands on its folio. */
    private function isReversed(FolioEntry $entry): bool
    {
        return FolioEntry::query()->where('reversed_entry_id', $entry->id)->exists();
    }

    /** Whether this line was already moved to another folio (and that move was not reversed). */
    private function isMoved(FolioEntry $entry): bool
    {
        return FolioEntry::query()
            ->where('parent_entry_id', $entry->id)
            ->where('entry_type', 'transfer_out')
            ->whereNotIn('id', FolioEntry::query()->where('folio_id', $entry->folio_id)->whereNotNull('reversed_entry_id')->select('reversed_entry_id'))
            ->exists();
    }

    /**
     * Writes off what a house account owes (complimentary items, staff meals): no money is taken,
     * so finance gives a reason and the report shows it apart from revenue and payments. Only a
     * house account is written off; a guest's charge is discounted or moved instead.
     */
    public function writeOff(Folio $folio, int $amountMinor, string $reason, string $businessDate, int $userId): FolioEntry
    {
        $reason = trim($reason);
        if (! $folio->isHouseAccount()) {
            throw new \RuntimeException(__('errors.write_off_house_account_only'));
        }
        if (mb_strlen($reason) < 3) {
            throw new \InvalidArgumentException(__('errors.write_off_reason_required'));
        }
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException(__('errors.amount_positive'));
        }
        ClosedFolioException::unlessOpen($folio);
        if ($amountMinor > $folio->balanceMinor()) {
            throw new \InvalidArgumentException(__('errors.amount_over_balance'));
        }

        return DB::transaction(function () use ($folio, $amountMinor, $reason, $businessDate, $userId): FolioEntry {
            $entry = FolioEntry::create([
                'tenant_id' => $folio->tenant_id,
                'property_id' => $folio->property_id,
                'folio_id' => $folio->id,
                'business_date' => $businessDate,
                'entry_type' => FolioEntry::WRITE_OFF,
                'description' => mb_substr($reason, 0, 200),
                'amount_minor' => -$amountMinor,
                'currency_code' => $folio->currency_code,
                'posted_by_user_id' => $userId,
                'reason' => $reason,
            ]);

            if ($folio->balanceMinor() <= 0) {
                $folio->forceFill(['status' => 'settled'])->save();
            }

            AuditLog::create([
                'tenant_id' => $folio->tenant_id,
                'actor_id' => $userId,
                'action' => 'folio.written_off',
                'auditable_type' => Folio::class,
                'auditable_id' => $folio->id,
                'metadata' => ['amount_minor' => $amountMinor, 'reason' => $reason],
            ]);

            return $entry;
        });
    }

    /**
     * Money handed back to the guest at the property (cash from the user's own drawer, EDC or bank
     * transfer), never more than the folio's credit. A closed folio still takes it: a late online
     * payment after check-out is a credit that has to go back to the guest.
     */
    public function recordRefund(
        Folio $folio,
        string $method,
        int $amountMinor,
        string $businessDate,
        ?CashShift $cashShift,
        int $userId,
        string $note
    ): FolioEntry {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException(__('errors.amount_positive'));
        }
        if (! in_array($method, FolioEntry::REFUND_METHODS, true)) {
            throw new \InvalidArgumentException(__('errors.payment_method_unsupported', ['method' => $method]));
        }
        if ($method === 'cash' && ($cashShift === null || $cashShift->status !== 'open')) {
            throw new \RuntimeException(__('errors.cash_refund_needs_shift'));
        }

        return ReadCommittedTransaction::run(function () use ($folio, $method, $amountMinor, $businessDate, $cashShift, $userId, $note): FolioEntry {
            $locked = Folio::query()->whereKey($folio->id)->lockForUpdate()->firstOrFail();
            $creditMinor = max(0, -$locked->balanceMinor());
            if ($amountMinor > $creditMinor) {
                throw new RefundExceedsCreditException($creditMinor);
            }

            return FolioEntry::create([
                'tenant_id' => $locked->tenant_id,
                'property_id' => $locked->property_id,
                'folio_id' => $locked->id,
                'business_date' => $businessDate,
                'entry_type' => 'refund_' . $method,
                'description' => 'Refund ' . strtoupper($method) . ': ' . $note,
                'amount_minor' => $amountMinor,
                'currency_code' => $locked->currency_code,
                'cash_shift_id' => $method === 'cash' ? $cashShift?->id : null,
                'posted_by_user_id' => $userId,
            ]);
        });
    }

    /**
     * Money returned to the guest through the payment provider (append-only, idempotent per refund).
     * A refund raises the folio balance again, so a settled folio is reopened when it owes money.
     */
    public function recordOnlineRefund(
        Folio $folio,
        string $provider,
        string $refundReference,
        int $amountMinor,
        string $businessDate,
        int $refundId,
        ?int $userId = null
    ): FolioEntry {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException(__('errors.amount_positive'));
        }

        $idempotencyKey = "payment_refund:{$refundId}";

        $existing = FolioEntry::withoutGlobalScopes()
            ->where('folio_id', $folio->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $existing;
        }

        $entry = FolioEntry::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'business_date' => $businessDate,
            'entry_type' => 'refund_online',
            'description' => 'Online Refund (' . strtoupper($provider) . ' - ' . $refundReference . ')',
            'amount_minor' => $amountMinor,
            'currency_code' => $folio->currency_code,
            'idempotency_key' => $idempotencyKey,
            'posted_by_user_id' => $userId,
        ]);

        $balance = (int) FolioEntry::withoutGlobalScopes()
            ->where('folio_id', $folio->id)
            ->sum('amount_minor');

        if ($balance > 0 && $folio->status === 'settled') {
            Folio::withoutGlobalScopes()
                ->where('id', $folio->id)
                ->update(['status' => 'open', 'updated_at' => now()]);
        }

        return $entry;
    }

    public function recordOnlinePayment(
        Folio $folio,
        string $provider,
        string $externalReference,
        int $amountMinor,
        string $businessDate,
        int $transactionId
    ): FolioEntry {
        $idempotencyKey = "payment_tx:{$transactionId}";

        $existing = FolioEntry::withoutGlobalScopes()
            ->where('folio_id', $folio->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $existing;
        }

        $entry = FolioEntry::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'business_date' => $businessDate,
            'entry_type' => 'payment_online',
            'description' => 'Online Payment (' . strtoupper($provider) . ' - ' . $externalReference . ')',
            'amount_minor' => -$amountMinor,
            'currency_code' => $folio->currency_code,
            'idempotency_key' => $idempotencyKey,
        ]);

        $balance = (int) FolioEntry::withoutGlobalScopes()
            ->where('folio_id', $folio->id)
            ->sum('amount_minor');

        // A closed folio stays closed: a late payment shows as a credit for staff to refund.
        if ($balance <= 0 && ! in_array($folio->status, ['settled', 'closed'], true)) {
            Folio::withoutGlobalScopes()
                ->where('id', $folio->id)
                ->update([
                    'status' => 'settled',
                    'updated_at' => now(),
                ]);
        }

        return $entry;
    }
}
