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

        $rules = TaxRule::query()
            ->where('property_id', $folio->property_id)
            ->where('is_active', true)
            ->orderBy('calculation_order', 'asc')
            ->get();

        $calc = $this->taxCalculator->calculate($rateMinor, $rules);
        $entries = [];

        $entries[] = FolioEntry::create([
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
            throw new \InvalidArgumentException('Payment amount must be positive.');
        }
        ClosedFolioException::unlessOpen($folio);

        if (! in_array($method, ['cash', 'edc'], true)) {
            throw new \InvalidArgumentException("Unsupported Phase 1 payment method: {$method}");
        }

        if ($method === 'cash' && ($cashShift === null || $cashShift->status !== 'open')) {
            throw new \RuntimeException('Cash payment requires an open CashShift.');
        }

        $entry = FolioEntry::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'business_date' => $businessDate,
            'entry_type' => $method === 'cash' ? 'payment_cash' : 'payment_edc',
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

    public function reverseEntry(FolioEntry $entry, string $reason, int $actorId): FolioEntry
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('Reversal reason is mandatory.');
        }

        if ($entry->entry_type === 'reversal') {
            throw new \RuntimeException('Cannot reverse a reversal entry.');
        }

        if (FolioEntry::query()->where('reversed_entry_id', $entry->id)->exists()) {
            throw new \RuntimeException('Entry has already been reversed.');
        }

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
        ?int $quantity = null
    ): array {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('Add-on charge amount must be positive.');
        }
        // A catalog sale records what was sold and how many on the charge line itself.
        $sold = $item === null ? [] : ['catalog_item_id' => $item->id, 'quantity' => $quantity];
        ClosedFolioException::unlessOpen($folio);

        $entries = [];

        if ($applyTaxes) {
            $rules = TaxRule::query()
                ->where('property_id', $folio->property_id)
                ->where('is_active', true)
                ->orderBy('calculation_order', 'asc')
                ->get();

            $calc = $this->taxCalculator->calculate($amountMinor, $rules);

            $entries[] = FolioEntry::create([
                'tenant_id' => $folio->tenant_id,
                'property_id' => $folio->property_id,
                'folio_id' => $folio->id,
                'business_date' => $businessDate,
                'entry_type' => 'addon',
                'description' => $description,
                'amount_minor' => $calc['net_minor'],
                'currency_code' => $folio->currency_code,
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
                    'posted_by_user_id' => $userId,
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
            throw new \InvalidArgumentException('Quantity must be at least 1.');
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
            throw new \RuntimeException("Reservasi {$reservation->confirmation_code} sudah check-out; folionya sudah ditutup dan tidak bisa dipecah lagi.");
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
     * Append-only transfer of a charge from one folio to another folio of the same reservation.
     *
     * @return array{out: FolioEntry, in: FolioEntry}
     */
    public function transferEntry(FolioEntry $entry, Folio $targetFolio, int $actorId): array
    {
        if ($entry->folio_id === $targetFolio->id) {
            throw new \InvalidArgumentException('Target folio must be different from source folio.');
        }

        $sourceFolio = Folio::query()->findOrFail($entry->folio_id);
        if ($sourceFolio->reservation_id !== $targetFolio->reservation_id) {
            throw new \RuntimeException('Can only transfer entries between folios of the same reservation.');
        }
        ClosedFolioException::unlessOpen($sourceFolio);
        ClosedFolioException::unlessOpen($targetFolio);

        $out = FolioEntry::create([
            'tenant_id' => $entry->tenant_id,
            'property_id' => $entry->property_id,
            'folio_id' => $sourceFolio->id,
            'reservation_room_id' => $entry->reservation_room_id,
            'business_date' => $entry->business_date->toDateString(),
            'entry_type' => 'transfer_out',
            'description' => "Transfer to {$targetFolio->folio_number}: {$entry->description}",
            'amount_minor' => -$entry->amount_minor,
            'currency_code' => $entry->currency_code,
            'posted_by_user_id' => $actorId,
        ]);

        $in = FolioEntry::create([
            'tenant_id' => $entry->tenant_id,
            'property_id' => $entry->property_id,
            'folio_id' => $targetFolio->id,
            'reservation_room_id' => $entry->reservation_room_id,
            'business_date' => $entry->business_date->toDateString(),
            'entry_type' => 'transfer_in',
            'description' => "Transfer from {$sourceFolio->folio_number}: {$entry->description}",
            'amount_minor' => $entry->amount_minor,
            'currency_code' => $entry->currency_code,
            'posted_by_user_id' => $actorId,
        ]);

        AuditLog::create([
            'tenant_id' => $entry->tenant_id,
            'actor_id' => $actorId,
            'action' => 'folio.entry_transferred',
            'auditable_type' => FolioEntry::class,
            'auditable_id' => $entry->id,
            'metadata' => [
                'from_folio_id' => $sourceFolio->id,
                'to_folio_id' => $targetFolio->id,
                'amount_minor' => $entry->amount_minor,
            ],
        ]);

        return ['out' => $out, 'in' => $in];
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
            throw new \InvalidArgumentException('Refund amount must be positive.');
        }
        if (! in_array($method, FolioEntry::REFUND_METHODS, true)) {
            throw new \InvalidArgumentException("Unsupported refund method: {$method}");
        }
        if ($method === 'cash' && ($cashShift === null || $cashShift->status !== 'open')) {
            throw new \RuntimeException('Refund tunai membutuhkan shift kas yang terbuka atas nama Anda.');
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
            throw new \InvalidArgumentException('Refund amount must be positive.');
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
