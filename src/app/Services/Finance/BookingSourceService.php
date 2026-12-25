<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\MarketSegment;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * C7.3b: production per booking source for the nights of a date range.
 *
 * Stays are the active room stays of live reservations that have at least one night in the range;
 * only the nights inside the range are counted. Room revenue is the sum of the nightly prices locked
 * at booking for those nights, and ADR divides it by the nights that have a locked price. Lead time is
 * the days between the booking (in the property's time zone) and the arrival; length of stay is the
 * whole stay. Cancellations and no-shows are counted for arrivals that fall in the range. The same
 * figures are also split by market segment, with one row for reservations that have none.
 */
final class BookingSourceService
{
    /** Key of the row for reservations without a market segment. */
    private const NO_SEGMENT = 'none';

    /** @return array<string, mixed> */
    public function forRange(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sources = $this->groupedBy($property, $from, $to, 'source', fn (mixed $value): string => self::source($value));
        $segments = $this->groupedBy($property, $from, $to, 'market_segment_id',
            fn (mixed $value): string => $value === null ? self::NO_SEGMENT : (string) (int) $value);

        $totals = self::emptyRow('');
        foreach ($sources as $row) {
            foreach (['reservations', 'room_nights', 'room_revenue_minor', 'priced_nights', 'cancelled', 'no_show', 'lead_days_sum', 'stay_nights_sum'] as $key) {
                $totals[$key] += $row[$key];
            }
        }

        $summary = self::present($totals, $totals['room_nights']);
        unset($summary['source']);

        $names = MarketSegment::query()->where('property_id', $property->id)->get(['id', 'code', 'name'])->keyBy('id');
        $segmentList = array_map(function (array $row) use ($names): array {
            $segment = $row['source'] === self::NO_SEGMENT ? null : $names->get((int) $row['source']);
            unset($row['source']);

            return ['segment' => $segment?->code, 'segment_name' => $segment?->name] + $row;
        }, self::ranked($segments, $totals['room_nights']));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'property_name' => $property->name,
            'currency_code' => $property->currency_code,
            'sources' => self::ranked($sources, $totals['room_nights']),
            'segments' => $segmentList,
            'totals' => $summary,
        ];
    }

    /**
     * Raw counters per value of one reservation column (the booking source or the market segment).
     *
     * @param callable(mixed): string $keyOf
     * @return array<string, array<string, mixed>>
     */
    private function groupedBy(Property $property, CarbonImmutable $from, CarbonImmutable $to, string $column, callable $keyOf): array
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $endExclusive = $to->addDay();
        $zone = $property->timezone ?: 'UTC';
        $groups = [];

        $stays = DB::table('reservation_rooms as rr')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->where('rr.property_id', $property->id)
            ->where('rr.status', 'active')
            ->whereNotIn('r.status', ['cancelled', 'no_show'])
            ->where('rr.check_in_date', '<', $endExclusive->toDateString())
            ->where('rr.check_out_date', '>', $range[0])
            ->get(['rr.check_in_date', 'rr.check_out_date', 'r.id as reservation_id', "r.{$column} as dimension", 'r.created_at',
                'r.check_in_date as arrival', 'r.check_out_date as departure']);

        $seen = [];
        foreach ($stays as $stay) {
            $row = &self::row($groups, $keyOf($stay->dimension));

            $in = CarbonImmutable::parse($stay->check_in_date)->startOfDay();
            $out = CarbonImmutable::parse($stay->check_out_date)->startOfDay();
            $start = $in->max($from);
            $end = $out->min($endExclusive);
            $row['room_nights'] += max(0, (int) $start->diffInDays($end));

            if (! isset($seen[$stay->reservation_id])) {
                $seen[$stay->reservation_id] = true;
                $arrival = CarbonImmutable::parse($stay->arrival)->startOfDay();
                $booked = CarbonImmutable::parse($stay->created_at, 'UTC')->setTimezone($zone)->startOfDay();
                $row['reservations']++;
                $row['lead_days_sum'] += max(0, (int) CarbonImmutable::parse($booked->toDateString())->diffInDays($arrival, false));
                $row['stay_nights_sum'] += max(0, (int) $arrival->diffInDays(CarbonImmutable::parse($stay->departure)->startOfDay()));
            }
            unset($row);
        }

        $revenue = DB::table('reservation_room_rates as rate')
            ->join('reservation_rooms as rr', 'rr.id', '=', 'rate.reservation_room_id')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->where('rate.property_id', $property->id)
            ->where('rr.status', 'active')
            ->whereNotIn('r.status', ['cancelled', 'no_show'])
            ->whereBetween('rate.stay_date', $range)
            ->groupBy("r.{$column}")
            ->get(["r.{$column} as dimension", DB::raw('SUM(rate.rate_minor) as revenue'), DB::raw('COUNT(*) as nights')]);
        foreach ($revenue as $line) {
            $row = &self::row($groups, $keyOf($line->dimension));
            $row['room_revenue_minor'] += (int) $line->revenue;
            $row['priced_nights'] += (int) $line->nights;
            unset($row);
        }

        $lost = DB::table('reservations')
            ->where('property_id', $property->id)
            ->whereIn('status', ['cancelled', 'no_show'])
            ->whereBetween('check_in_date', $range)
            ->groupBy($column, 'status')
            ->get(["{$column} as dimension", 'status', DB::raw('COUNT(*) as total')]);
        foreach ($lost as $line) {
            $row = &self::row($groups, $keyOf($line->dimension));
            $row[$line->status === 'cancelled' ? 'cancelled' : 'no_show'] += (int) $line->total;
            unset($row);
        }

        return $groups;
    }

    /**
     * Presented rows, most room nights first.
     *
     * @param array<string, array<string, mixed>> $groups
     * @return list<array<string, mixed>>
     */
    private static function ranked(array $groups, int $allNights): array
    {
        $list = array_map(fn (array $row): array => self::present($row, $allNights), array_values($groups));
        usort($list, fn (array $a, array $b): int => [$b['room_nights'], $b['reservations'], $a['source']] <=> [$a['room_nights'], $a['reservations'], $b['source']]);

        return $list;
    }

    /**
     * @param array<string, array<string, mixed>> $sources
     * @return array<string, mixed>
     */
    private static function &row(array &$sources, string $source): array
    {
        $sources[$source] ??= self::emptyRow($source);

        return $sources[$source];
    }

    /** @return array<string, mixed> */
    private static function emptyRow(string $source): array
    {
        return ['source' => $source, 'reservations' => 0, 'room_nights' => 0, 'room_revenue_minor' => 0, 'priced_nights' => 0,
            'cancelled' => 0, 'no_show' => 0, 'lead_days_sum' => 0, 'stay_nights_sum' => 0];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row, int $allNights): array
    {
        $stays = $row['reservations'];

        return [
            'source' => $row['source'],
            'reservations' => $stays,
            'room_nights' => $row['room_nights'],
            'room_revenue_minor' => $row['room_revenue_minor'],
            'adr_minor' => $row['priced_nights'] > 0 ? (int) round($row['room_revenue_minor'] / $row['priced_nights']) : 0,
            'share_pct' => $allNights > 0 ? round($row['room_nights'] / $allNights * 100, 2) : 0.0,
            'avg_lead_days' => $stays > 0 ? round($row['lead_days_sum'] / $stays, 1) : 0.0,
            'avg_length_of_stay' => $stays > 0 ? round($row['stay_nights_sum'] / $stays, 1) : 0.0,
            'cancelled' => $row['cancelled'],
            'no_show' => $row['no_show'],
            'unpriced_nights' => max(0, $row['room_nights'] - $row['priced_nights']),
        ];
    }

    private static function source(mixed $value): string
    {
        $source = trim((string) $value);

        return $source === '' ? 'unknown' : $source;
    }
}
