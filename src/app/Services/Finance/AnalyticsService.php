<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

final class AnalyticsService
{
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

        // Revenue from folio_entries grouped by business_date
        $revStats = DB::table('folio_entries')
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->whereBetween('business_date', [$startDate, $endDate])
            ->select([
                'business_date',
                DB::raw("SUM(CASE WHEN entry_type = 'room_charge' THEN amount_minor ELSE 0 END) as room_revenue_minor"),
                DB::raw("SUM(CASE WHEN entry_type = 'addon' THEN amount_minor ELSE 0 END) as addon_revenue_minor"),
                DB::raw("SUM(CASE WHEN entry_type IN ('tax', 'service_charge') THEN amount_minor ELSE 0 END) as tax_revenue_minor"),
            ])
            ->groupBy('business_date')
            ->get()
            ->keyBy('business_date');

        $daily = [];
        $sumAvailable = 0;
        $sumOccupied = 0;
        $sumRoomRev = 0;
        $sumAddonRev = 0;
        $sumTaxRev = 0;

        foreach ($dates as $date) {
            $n = $nightStats->get($date);
            $r = $revStats->get($date);

            $occupied = (int) ($n->occupied_nights ?? 0);
            $ooo = (int) ($n->ooo_nights ?? 0);
            $available = max(0, $totalPhysicalRooms - $ooo);

            $roomRev = (int) ($r->room_revenue_minor ?? 0);
            $addonRev = (int) ($r->addon_revenue_minor ?? 0);
            $taxRev = (int) ($r->tax_revenue_minor ?? 0);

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
                'total_revenue_minor' => $roomRev + $addonRev + $taxRev,
                'adr_minor' => $adrMinor,
                'revpar_minor' => $revParMinor,
            ];

            $sumAvailable += $available;
            $sumOccupied += $occupied;
            $sumRoomRev += $roomRev;
            $sumAddonRev += $addonRev;
            $sumTaxRev += $taxRev;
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
                'total_revenue_minor' => $sumRoomRev + $sumAddonRev + $sumTaxRev,
                'adr_minor' => $sumOccupied > 0 ? (int) round($sumRoomRev / $sumOccupied) : 0,
                'revpar_minor' => $sumAvailable > 0 ? (int) round($sumRoomRev / $sumAvailable) : 0,
            ],
            'daily' => $daily,
        ];
    }
}