<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * C7.3a: occupancy forecast for a range of future nights.
 *
 * Rooms sold come from the daily room type inventory, so bookings without a room assigned yet count
 * too, and out of order rooms are taken off what is available. Room revenue on the books is the sum
 * of the prices locked per night when each stay was sold (active room stays only); nights sold before
 * prices were locked are counted as unpriced and left out of ADR.
 */
final class ForecastService
{
    /** @return array<string, mixed> */
    public function forRange(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->toDateString(), $to->toDateString()];

        $inventory = DB::table('room_type_daily_inventory as i')
            ->join('room_types as t', 't.id', '=', 'i.room_type_id')
            ->where('i.property_id', $property->id)
            ->whereBetween('i.stay_date', $range)
            ->get(['i.room_type_id', 't.name', 'i.stay_date', 'i.total_rooms', 'i.ooo_rooms', 'i.booked_count']);

        $revenue = DB::table('reservation_room_rates as rate')
            ->join('reservation_rooms as rr', 'rr.id', '=', 'rate.reservation_room_id')
            ->where('rate.property_id', $property->id)
            ->where('rr.status', 'active')
            ->whereBetween('rate.stay_date', $range)
            ->groupBy('rr.room_type_id', 'rate.stay_date')
            ->get(['rr.room_type_id', 'rate.stay_date', DB::raw('SUM(rate.rate_minor) as revenue'), DB::raw('COUNT(*) as nights')]);
        $priced = [];
        foreach ($revenue as $row) {
            $priced[(int) $row->room_type_id][self::day($row->stay_date)] = [(int) $row->revenue, (int) $row->nights];
        }

        $arrivals = $this->movements($property, 'check_in_date', $range);
        $departures = $this->movements($property, 'check_out_date', $range);

        $days = [];
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $days[$day->toDateString()] = self::emptyNight() + ['arrivals' => $arrivals[$day->toDateString()] ?? 0, 'departures' => $departures[$day->toDateString()] ?? 0];
        }

        $types = [];
        foreach ($inventory as $row) {
            $date = self::day($row->stay_date);
            $typeId = (int) $row->room_type_id;
            $available = max(0, (int) $row->total_rooms - (int) $row->ooo_rooms);
            [$money, $nights] = $priced[$typeId][$date] ?? [0, 0];

            if (! isset($days[$date])) {
                continue;
            }
            $days[$date]['available_rooms'] += $available;
            $days[$date]['ooo_rooms'] += (int) $row->ooo_rooms;
            $days[$date]['sold_rooms'] += (int) $row->booked_count;
            $days[$date]['room_revenue_minor'] += $money;
            $days[$date]['priced_nights'] += $nights;

            $types[$typeId] ??= ['room_type_id' => $typeId, 'name' => (string) $row->name, 'available_room_nights' => 0, 'sold_room_nights' => 0, 'room_revenue_minor' => 0];
            $types[$typeId]['available_room_nights'] += $available;
            $types[$typeId]['sold_room_nights'] += (int) $row->booked_count;
            $types[$typeId]['room_revenue_minor'] += $money;
        }

        $list = [];
        $totals = ['available_room_nights' => 0, 'ooo_room_nights' => 0, 'sold_room_nights' => 0, 'left_to_sell' => 0,
            'arrivals' => 0, 'departures' => 0, 'room_revenue_minor' => 0, 'priced_nights' => 0];
        foreach ($days as $date => $night) {
            $left = max(0, $night['available_rooms'] - $night['sold_rooms']);
            $list[] = [
                'date' => $date,
                'available_rooms' => $night['available_rooms'],
                'ooo_rooms' => $night['ooo_rooms'],
                'sold_rooms' => $night['sold_rooms'],
                'left_to_sell' => $left,
                'occupancy_pct' => self::pct($night['sold_rooms'], $night['available_rooms']),
                'arrivals' => $night['arrivals'],
                'departures' => $night['departures'],
                'room_revenue_minor' => $night['room_revenue_minor'],
                'adr_minor' => self::average($night['room_revenue_minor'], $night['priced_nights']),
            ];
            $totals['available_room_nights'] += $night['available_rooms'];
            $totals['ooo_room_nights'] += $night['ooo_rooms'];
            $totals['sold_room_nights'] += $night['sold_rooms'];
            $totals['left_to_sell'] += $left;
            $totals['arrivals'] += $night['arrivals'];
            $totals['departures'] += $night['departures'];
            $totals['room_revenue_minor'] += $night['room_revenue_minor'];
            $totals['priced_nights'] += $night['priced_nights'];
        }

        $totals['occupancy_pct'] = self::pct($totals['sold_room_nights'], $totals['available_room_nights']);
        $totals['adr_minor'] = self::average($totals['room_revenue_minor'], $totals['priced_nights']);
        $totals['unpriced_nights'] = max(0, $totals['sold_room_nights'] - $totals['priced_nights']);
        unset($totals['priced_nights']);

        $byType = array_values(array_map(fn (array $type): array => $type + [
            'occupancy_pct' => self::pct($type['sold_room_nights'], $type['available_room_nights']),
        ], $types));
        usort($byType, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return [
            'from' => $range[0],
            'to' => $range[1],
            'property_name' => $property->name,
            'currency_code' => $property->currency_code,
            'days' => $list,
            'totals' => $totals,
            'by_room_type' => $byType,
        ];
    }

    /**
     * Rooms arriving or leaving per date (active room stays of live reservations).
     *
     * @param array{0: string, 1: string} $range
     * @return array<string, int>
     */
    private function movements(Property $property, string $column, array $range): array
    {
        return DB::table('reservation_rooms as rr')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->where('rr.property_id', $property->id)
            ->where('rr.status', 'active')
            ->whereNotIn('r.status', ['cancelled', 'no_show'])
            ->whereBetween("rr.{$column}", $range)
            ->groupBy("rr.{$column}")
            ->get([DB::raw("rr.{$column} as day"), DB::raw('COUNT(*) as total')])
            ->mapWithKeys(fn ($row) => [self::day($row->day) => (int) $row->total])
            ->all();
    }

    /** @return array<string, int> */
    private static function emptyNight(): array
    {
        return ['available_rooms' => 0, 'ooo_rooms' => 0, 'sold_rooms' => 0, 'room_revenue_minor' => 0, 'priced_nights' => 0];
    }

    private static function day(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }

    private static function pct(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 2) : 0.0;
    }

    private static function average(int $sum, int $count): int
    {
        return $count > 0 ? (int) round($sum / $count) : 0;
    }
}
