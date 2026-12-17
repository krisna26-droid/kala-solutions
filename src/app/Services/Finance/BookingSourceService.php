<?php

declare(strict_types=1);

namespace App\Services\Finance;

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
 * whole stay. Cancellations and no-shows are counted for arrivals that fall in the range.
 */
final class BookingSourceService
{
    /** @return array<string, mixed> */
    public function forRange(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $endExclusive = $to->addDay();
        $zone = $property->timezone ?: 'UTC';
        $sources = [];

        $stays = DB::table('reservation_rooms as rr')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->where('rr.property_id', $property->id)
            ->where('rr.status', 'active')
            ->whereNotIn('r.status', ['cancelled', 'no_show'])
            ->where('rr.check_in_date', '<', $endExclusive->toDateString())
            ->where('rr.check_out_date', '>', $range[0])
            ->get(['rr.check_in_date', 'rr.check_out_date', 'r.id as reservation_id', 'r.source', 'r.created_at',
                'r.check_in_date as arrival', 'r.check_out_date as departure']);

        $seen = [];
        foreach ($stays as $stay) {
            $source = self::source($stay->source);
            $row = &self::row($sources, $source);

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
            ->groupBy('r.source')
            ->get(['r.source', DB::raw('SUM(rate.rate_minor) as revenue'), DB::raw('COUNT(*) as nights')]);
        foreach ($revenue as $line) {
            $row = &self::row($sources, self::source($line->source));
            $row['room_revenue_minor'] += (int) $line->revenue;
            $row['priced_nights'] += (int) $line->nights;
            unset($row);
        }

        $lost = DB::table('reservations')
            ->where('property_id', $property->id)
            ->whereIn('status', ['cancelled', 'no_show'])
            ->whereBetween('check_in_date', $range)
            ->groupBy('source', 'status')
            ->get(['source', 'status', DB::raw('COUNT(*) as total')]);
        foreach ($lost as $line) {
            $row = &self::row($sources, self::source($line->source));
            $row[$line->status === 'cancelled' ? 'cancelled' : 'no_show'] += (int) $line->total;
            unset($row);
        }

        $totals = self::emptyRow('');
        foreach ($sources as $row) {
            foreach (['reservations', 'room_nights', 'room_revenue_minor', 'priced_nights', 'cancelled', 'no_show', 'lead_days_sum', 'stay_nights_sum'] as $key) {
                $totals[$key] += $row[$key];
            }
        }

        $list = array_map(fn (array $row): array => self::present($row, $totals['room_nights']), array_values($sources));
        usort($list, fn (array $a, array $b): int => [$b['room_nights'], $b['reservations'], $a['source']] <=> [$a['room_nights'], $a['reservations'], $b['source']]);
        $summary = self::present($totals, $totals['room_nights']);
        unset($summary['source']);

        return [
            'from' => $range[0],
            'to' => $range[1],
            'property_name' => $property->name,
            'currency_code' => $property->currency_code,
            'sources' => $list,
            'totals' => $summary,
        ];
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
