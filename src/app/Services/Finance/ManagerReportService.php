<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * C7.1: the manager's report for one business date, with month to date and the same day last week.
 * Money comes from NetRevenue (net of reversals, discounts apart, transfers ignored).
 */
final class ManagerReportService
{
    public function __construct(private readonly NetRevenue $net) {}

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

        $money = $this->net->total($property, $from, $to);
        $roomNet = $money['room_net'];

        return [
            'available_rooms' => $available,
            'occupied_rooms' => $occupied,
            'ooo_rooms' => $ooo,
            'occupancy_pct' => $available > 0 ? round($occupied / $available * 100, 2) : 0.0,
            'adr_minor' => $occupied > 0 ? (int) round($roomNet / $occupied) : 0,
            'revpar_minor' => $available > 0 ? (int) round($roomNet / $available) : 0,
            'revenue' => $money['revenue'],
            'payments' => $money['payments'],
        ];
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
