<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C7.1: the manager's report for one business date, with month to date and the same day last week.
 *
 * Revenue is net: a reversal counts against the kind of entry it reverses, discounts are shown apart
 * (and reduce room revenue for ADR and RevPAR when they discount a room night), and transfers between
 * folios are not revenue. Payments are money received per method, refunds deducted.
 */
final class ManagerReportService
{
    private const REVENUE_KINDS = ['room', 'addon', 'discount', 'service_charge', 'tax'];

    private const METHODS = ['cash', 'edc', 'online', 'transfer'];

    /** @return array<string, mixed> */
    public function forDate(Property $property, CarbonImmutable $date): array
    {
        $monthStart = $date->startOfMonth();
        $lastWeek = $date->subDays(7);

        return [
            'date' => $date->toDateString(),
            'property_name' => $property->name,
            'currency_code' => $property->currency_code ?: 'IDR',
            'today' => $this->period($property, $date, $date),
            'mtd' => $this->period($property, $monthStart, $date) + ['from' => $monthStart->toDateString()],
            'last_week' => $this->period($property, $lastWeek, $lastWeek) + ['date' => $lastWeek->toDateString()],
            'movements' => $this->movements($property, $date),
        ];
    }

    /** @return array<string, mixed> */
    private function period(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = (int) $from->diffInDays($to) + 1;
        $rooms = (int) DB::table('rooms')->where('property_id', $property->id)->where('is_active', true)->count();

        $nights = DB::table('room_nights')
            ->where('property_id', $property->id)
            ->whereBetween('stay_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("SUM(CASE WHEN block_type = 'reservation' THEN 1 ELSE 0 END) AS occupied, SUM(CASE WHEN block_type = 'ooo' THEN 1 ELSE 0 END) AS ooo")
            ->first();
        $occupied = (int) ($nights->occupied ?? 0);
        $ooo = (int) ($nights->ooo ?? 0);
        $available = max(0, $rooms * $days - $ooo);

        [$revenue, $payments, $roomNet] = $this->money($property, $from, $to);

        return [
            'available_rooms' => $available,
            'occupied_rooms' => $occupied,
            'ooo_rooms' => $ooo,
            'occupancy_pct' => $available > 0 ? round($occupied / $available * 100, 2) : 0.0,
            'adr_minor' => $occupied > 0 ? (int) round($roomNet / $occupied) : 0,
            'revpar_minor' => $available > 0 ? (int) round($roomNet / $available) : 0,
            'revenue' => $revenue,
            'payments' => $payments,
        ];
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, int>, 2: int}
     */
    private function money(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $entries = DB::table('folio_entries')
            ->where('property_id', $property->id)
            ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
            ->get(['id', 'entry_type', 'amount_minor', 'reversed_entry_id', 'parent_entry_id']);

        // Entries referred to by reversals and discounts may lie outside the period.
        $refs = $this->referenced($entries);

        $revenue = array_fill_keys(self::REVENUE_KINDS, 0);
        $payments = array_fill_keys(self::METHODS, 0);
        $roomNet = 0;

        foreach ($entries as $entry) {
            [$kind, $discounted] = $this->classify($entry, $refs);
            $amount = (int) $entry->amount_minor;

            if ($kind === null) {
                continue;
            }
            if (in_array($kind, self::METHODS, true)) {
                // Payments are stored negative and refunds positive: money received is the opposite.
                $payments[$kind] -= $amount;

                continue;
            }

            $revenue[$kind] += $amount;
            if ($kind === 'room' || ($kind === 'discount' && $discounted === 'room_charge')) {
                $roomNet += $amount;
            }
        }

        $revenue['total'] = array_sum($revenue);
        $payments['total'] = array_sum($payments);

        return [$revenue, $payments, $roomNet];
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
     * The report line an entry counts on, and for discounts the kind of entry they discount.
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
            'payment_cash', 'refund_cash' => ['cash', null],
            'payment_edc', 'refund_edc' => ['edc', null],
            'payment_online', 'refund_online' => ['online', null],
            'refund_transfer' => ['transfer', null],
            default => [null, null], // transfers between folios and anything unknown
        };
    }

    /** @return array<string, int> */
    private function movements(Property $property, CarbonImmutable $date): array
    {
        $day = $date->toDateString();
        $base = fn () => DB::table('reservations')->where('property_id', $property->id);

        return [
            'arrivals' => $base()->where('check_in_date', $day)->whereIn('status', ['confirmed', 'checked_in', 'checked_out'])->count(),
            'departures' => $base()->where('check_out_date', $day)->whereIn('status', ['confirmed', 'checked_in', 'checked_out'])->count(),
            'in_house' => $base()->where('check_in_date', '<=', $day)->where('check_out_date', '>', $day)->whereIn('status', ['checked_in', 'checked_out'])->count(),
            'no_show' => $base()->where('check_in_date', $day)->where('status', 'no_show')->count(),
            'cancelled_arrivals' => $base()->where('check_in_date', $day)->where('status', 'cancelled')->count(),
        ];
    }
}
