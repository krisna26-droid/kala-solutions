<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\CashShift;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Services\Booking\ReadCommittedTransaction;

final class CashShiftService
{
    public function openShift(Property $property, int $userId, int $openingCashMinor): CashShift
    {
        return ReadCommittedTransaction::run(function () use ($property, $userId, $openingCashMinor): CashShift {
            $existing = CashShift::query()
                ->where('property_id', $property->id)
                ->where('user_id', $userId)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                throw new \RuntimeException('User already has an open cash shift in this property.');
            }

            return CashShift::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'user_id' => $userId,
                'business_date' => $property->current_business_date->toDateString(),
                'status' => 'open',
                'opening_cash_minor' => $openingCashMinor,
                'opened_at' => now(),
            ]);
        });
    }

    public function closeShift(CashShift $shift, int $actualCashMinor, ?string $notes = null): CashShift
    {
        return ReadCommittedTransaction::run(function () use ($shift, $actualCashMinor, $notes): CashShift {
            $locked = CashShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'open') {
                throw new \RuntimeException('Cash shift is already closed.');
            }

            // Cash payments are stored negative and cash refunds positive in folio_entries: negating
            // their sum gives the cash the drawer gained (payments) less what it handed back (refunds).
            $cashCollectedMinor = -1 * (int) FolioEntry::query()
                ->where('cash_shift_id', $locked->id)
                ->whereIn('entry_type', ['payment_cash', 'refund_cash'])
                ->sum('amount_minor');

            $expected = $locked->opening_cash_minor + $cashCollectedMinor;
            $variance = $actualCashMinor - $expected;

            $locked->status = 'closed';
            $locked->expected_cash_minor = $expected;
            $locked->actual_cash_minor = $actualCashMinor;
            $locked->variance_minor = $variance;
            $locked->closed_at = now();
            $locked->notes = $notes;
            $locked->save();

            return $locked->fresh();
        });
    }
}
