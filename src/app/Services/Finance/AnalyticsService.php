<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

final class AnalyticsService
{
    public function __construct(private readonly NetRevenue $net) {}

    /**
     * Compute Occupancy %, ADR, RevPAR, and daily revenue breakdown for [startDate, endDate].
     *
     * @return array<string, mixed>
     */
    public function getPerformanceReport(Property $property, string $startDate, string $endDate): array
    {
        $period = CarbonPeriod::create($startDate, '1 day', $endDate);
        $dates = [];
        foreach ($period as $day) {
            $dates[] = $day->toDateString();
        }

        if (empty($dates)) {
            $dates = [$startDate];
        }

        $totalPhysicalRooms = (int) DB::table('rooms')
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->count();

        // Occupied & OOO room nights grouped by stay_date
        $nightStats = DB::table('room_nights')
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->whereBetween('stay_date', [$startDate, $endDate])
            ->select([
                'stay_date',
                DB::raw("SUM(CASE WHEN block_type = 'reservation' THEN 1 ELSE 0 END) as occupied_nights"),
                DB::raw("SUM(CASE WHEN block_type = 'ooo' THEN 1 ELSE 0 END) as ooo_nights"),
            ])
            ->groupBy('stay_date')
            ->get()
            ->keyBy('stay_date');

        // Net revenue per business date, the same rules as the manager's report.
        $revStats = $this->net->byDate($property, CarbonImmutable::parse($startDate), CarbonImmutable::parse($endDate));

        $daily = [];
        $sumAvailable = 0;
        $sumOccupied = 0;
        $sumRoomRev = 0;
        $sumAddonRev = 0;
        $sumTaxRev = 0;
        $sumTotalRev = 0;

        foreach ($dates as $date) {
            $n = $nightStats->get($date);
            $r = $revStats[$date] ?? NetRevenue::empty();

            $occupied = (int) ($n->occupied_nights ?? 0);
            $ooo = (int) ($n->ooo_nights ?? 0);
            $available = max(0, $totalPhysicalRooms - $ooo);

            $roomRev = $r['room_net'];
            $addonRev = $r['addon_net'];
            $taxRev = $r['revenue']['tax'] + $r['revenue']['service_charge'];

            $occPct = $available > 0 ? round(($occupied / $available) * 100, 2) : 0.0;
            $adrMinor = $occupied > 0 ? (int) round($roomRev / $occupied) : 0;
            $revParMinor = $available > 0 ? (int) round($roomRev / $available) : 0;

            $daily[] = [
                'date' => $date,
                'available_rooms' => $available,
                'occupied_rooms' => $occupied,
                'ooo_rooms' => $ooo,
                'occupancy_pct' => $occPct,
                'room_revenue_minor' => $roomRev,
                'addon_revenue_minor' => $addonRev,
                'tax_revenue_minor' => $taxRev,
                'total_revenue_minor' => $r['revenue']['total'],
                'adr_minor' => $adrMinor,
                'revpar_minor' => $revParMinor,
            ];

            $sumAvailable += $available;
            $sumOccupied += $occupied;
            $sumRoomRev += $roomRev;
            $sumAddonRev += $addonRev;
            $sumTaxRev += $taxRev;
            $sumTotalRev += $r['revenue']['total'];
        }

        return [
            'property_name' => $property->name,
            'currency_code' => $property->currency_code,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'summary' => [
                'total_physical_rooms' => $totalPhysicalRooms,
                'available_room_nights' => $sumAvailable,
                'occupied_room_nights' => $sumOccupied,
                'occupancy_pct' => $sumAvailable > 0 ? round(($sumOccupied / $sumAvailable) * 100, 2) : 0.0,
                'room_revenue_minor' => $sumRoomRev,
                'addon_revenue_minor' => $sumAddonRev,
                'tax_revenue_minor' => $sumTaxRev,
                'total_revenue_minor' => $sumTotalRev,
                'adr_minor' => $sumOccupied > 0 ? (int) round($sumRoomRev / $sumOccupied) : 0,
                'revpar_minor' => $sumAvailable > 0 ? (int) round($sumRoomRev / $sumAvailable) : 0,
            ],
            'daily' => $daily,
        ];
    }
}