<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Net revenue and money received from folio entries, shared by the manager's report and analytics
 * so they can never disagree.
 *
 * A reversal counts against the kind of entry it reverses (also when that entry lies outside the
 * period), discounts are kept apart and also credited to what they discount (rooms or add-ons),
 * and transfers between folios are not revenue. Payments are money received per method, refunds
 * deducted; received and refunds give the two sides apart.
 */
final class NetRevenue
{
    public const REVENUE_KINDS = ['room', 'addon', 'discount', 'service_charge', 'tax'];

    public const METHODS = ['cash', 'edc', 'online', 'transfer', 'ota'];

    /**
     * Totals for each business date in [from, to] that has entries.
     *
     * @return array<string, array{revenue: array<string, int>, payments: array<string, int>, received: array<string, int>, refunds: array<string, int>, room_net: int, addon_net: int, write_offs: int}>
     */
    public function byDate(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $entries = DB::table('folio_entries')
            ->where('property_id', $property->id)
            ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
            ->get(['id', 'business_date', 'entry_type', 'amount_minor', 'reversed_entry_id', 'parent_entry_id']);

        $refs = $this->referenced($entries);
        $days = [];

        foreach ($entries as $entry) {
            $date = substr((string) $entry->business_date, 0, 10);
            $days[$date] ??= self::empty();
            [$kind, $detail] = $this->classify($entry, $refs);
            $amount = (int) $entry->amount_minor;

            if ($kind === null) {
                continue;
            }
            if ($kind === 'write_off') {
                // Stored negative like a payment; a reversed write-off counts back.
                $days[$date]['write_offs'] -= $amount;

                continue;
            }
            if (in_array($kind, self::METHODS, true)) {
                // Payments are stored negative and refunds positive: money received is the opposite.
                $days[$date]['payments'][$kind] -= $amount;
                $days[$date]['payments']['total'] -= $amount;
                if ($detail === 'refund') {
                    $days[$date]['refunds'][$kind] += $amount;
                    $days[$date]['refunds']['total'] += $amount;
                } else {
                    $days[$date]['received'][$kind] -= $amount;
                    $days[$date]['received']['total'] -= $amount;
                }

                continue;
            }

            $days[$date]['revenue'][$kind] += $amount;
            $days[$date]['revenue']['total'] += $amount;
            if ($kind === 'room' || ($kind === 'discount' && $detail === 'room_charge')) {
                $days[$date]['room_net'] += $amount;
            }
            if ($kind === 'addon' || ($kind === 'discount' && $detail === 'addon')) {
                $days[$date]['addon_net'] += $amount;
            }
        }

        return $days;
    }

    /** @return array{revenue: array<string, int>, payments: array<string, int>, received: array<string, int>, refunds: array<string, int>, room_net: int, addon_net: int, write_offs: int} */
    public function total(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sum = self::empty();
        foreach ($this->byDate($property, $from, $to) as $day) {
            foreach (['revenue', 'payments', 'received', 'refunds'] as $group) {
                foreach ($day[$group] as $key => $value) {
                    $sum[$group][$key] += $value;
                }
            }
            $sum['room_net'] += $day['room_net'];
            $sum['addon_net'] += $day['addon_net'];
            $sum['write_offs'] += $day['write_offs'];
        }

        return $sum;
    }

    /** @return array{revenue: array<string, int>, payments: array<string, int>, received: array<string, int>, refunds: array<string, int>, room_net: int, addon_net: int, write_offs: int} */
    public static function empty(): array
    {
        return [
            'revenue' => array_fill_keys(self::REVENUE_KINDS, 0) + ['total' => 0],
            'payments' => array_fill_keys(self::METHODS, 0) + ['total' => 0],
            'received' => array_fill_keys(self::METHODS, 0) + ['total' => 0],
            'refunds' => array_fill_keys(self::METHODS, 0) + ['total' => 0],
            'room_net' => 0,
            'addon_net' => 0,
            // House account balances written off (complimentary): neither revenue nor money in.
            'write_offs' => 0,
        ];
    }

    /**
     * @return Collection<int, object> entries referred to by reversals or discounts, keyed by id
     */
    private function referenced(Collection $entries): Collection
    {
        $known = $entries->keyBy('id');
        $missing = $entries->pluck('reversed_entry_id')->merge($entries->pluck('parent_entry_id'))
            ->filter()->unique()->reject(fn ($id) => $known->has($id))->values();

        $fetched = $missing->isEmpty() ? collect() : DB::table('folio_entries')
            ->whereIn('id', $missing)->get(['id', 'entry_type', 'amount_minor', 'reversed_entry_id', 'parent_entry_id'])->keyBy('id');

        // A reversed discount points at its own parent.
        $parents = $fetched->pluck('parent_entry_id')->filter()->unique()
            ->reject(fn ($id) => $known->has($id) || $fetched->has($id))->values();
        if ($parents->isNotEmpty()) {
            $fetched = $fetched->union(DB::table('folio_entries')->whereIn('id', $parents)->get(['id', 'entry_type', 'amount_minor', 'reversed_entry_id', 'parent_entry_id'])->keyBy('id'));
        }

        return $known->union($fetched);
    }

    /**
     * The report line an entry counts on, plus for discounts the kind of entry they discount and for
     * money whether it is a payment or a refund.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function classify(object $entry, Collection $refs): array
    {
        $type = (string) $entry->entry_type;
        if ($type === 'reversal') {
            $reversed = $refs->get($entry->reversed_entry_id);

            return $reversed === null ? [null, null] : $this->classify($reversed, $refs);
        }

        return match ($type) {
            'room_charge' => ['room', null],
            'addon' => ['addon', null],
            'service_charge' => ['service_charge', null],
            'tax' => ['tax', null],
            'discount' => ['discount', $refs->get($entry->parent_entry_id)?->entry_type],
            'payment_cash' => ['cash', 'payment'],
            'payment_edc' => ['edc', 'payment'],
            'payment_online' => ['online', 'payment'],
            'payment_transfer' => ['transfer', 'payment'],
            'write_off' => ['write_off', null],
            'payment_ota' => ['ota', 'payment'],
            'refund_cash' => ['cash', 'refund'],
            'refund_edc' => ['edc', 'refund'],
            'refund_online' => ['online', 'refund'],
            'refund_transfer' => ['transfer', 'refund'],
            default => [null, null], // transfers between folios and anything unknown
        };
    }
}
