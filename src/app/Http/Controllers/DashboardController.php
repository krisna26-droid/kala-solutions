<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Services\Finance\ForecastService;
use App\Services\Finance\ManagerReportService;
use App\Services\Finance\NetRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request, ForecastService $forecast, ManagerReportService $manager, NetRevenue $net): Response|RedirectResponse
    {
        if ($request->user()?->is_platform_admin && ! $request->session()->has('impersonating_tenant_id')) {
            return redirect('/admin');
        }

        $property = Property::activeOrFail();
        $businessDate = $property->current_business_date->toDateString();

        // Only rooms in use count, for the totals and the housekeeping picture alike.
        $rooms = Room::query()
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->get(['id', 'room_number', 'housekeeping_status', 'is_active']);

        $totalRooms = $rooms->where('is_active', true)->count();

        $hkCounts = [
            'clean' => $rooms->where('housekeeping_status', 'clean')->count(),
            'dirty' => $rooms->where('housekeeping_status', 'dirty')->count(),
            'inspected' => $rooms->where('housekeeping_status', 'inspected')->count(),
            'out_of_order' => $rooms->where('housekeeping_status', 'out_of_order')->count(),
        ];

        $inHouseCount = Reservation::query()
            ->where('property_id', $property->id)
            ->where('status', 'checked_in')
            ->count();

        $arrivals = Reservation::query()
            ->where('property_id', $property->id)
            ->whereDate('check_in_date', $businessDate)
            ->whereIn('status', ['confirmed', 'pending', 'checked_in'])
            ->with(['primaryGuest:id,first_name,last_name', 'reservationRooms.room:id,room_number'])
            ->orderBy('id')
            ->limit(10)
            ->get()
            ->map(fn (Reservation $r) => [
                'id' => $r->id,
                'code' => $r->confirmation_code,
                'guest_name' => $r->primaryGuest
                    ? trim($r->primaryGuest->first_name.' '.$r->primaryGuest->last_name)
                    : 'Guest #'.$r->id,
                'room_number' => $r->reservationRooms->first()?->room?->room_number,
                'status' => $r->status,
                'check_out_date' => (string) $r->check_out_date,
            ]);

        $departures = Reservation::query()
            ->where('property_id', $property->id)
            ->whereDate('check_out_date', $businessDate)
            ->whereIn('status', ['checked_in', 'checked_out'])
            ->with(['primaryGuest:id,first_name,last_name', 'reservationRooms.room:id,room_number'])
            ->orderBy('id')
            ->limit(10)
            ->get()
            ->map(fn (Reservation $r) => [
                'id' => $r->id,
                'code' => $r->confirmation_code,
                'guest_name' => $r->primaryGuest
                    ? trim($r->primaryGuest->first_name.' '.$r->primaryGuest->last_name)
                    : 'Guest #'.$r->id,
                'room_number' => $r->reservationRooms->first()?->room?->room_number,
                'status' => $r->status,
            ]);

        // KPI counts cover the whole day; the lists above only show the first ten.
        $arrivalsToday = Reservation::query()
            ->where('property_id', $property->id)
            ->whereDate('check_in_date', $businessDate)
            ->whereIn('status', ['confirmed', 'pending', 'checked_in'])
            ->count();
        $departuresToday = Reservation::query()
            ->where('property_id', $property->id)
            ->whereDate('check_out_date', $businessDate)
            ->whereIn('status', ['checked_in', 'checked_out'])
            ->count();

        // Occupancy is rooms sold tonight (rooms booked by type included) over rooms available,
        // the same count the forecast uses: a group of three rooms is three rooms, not one booking.
        $today = CarbonImmutable::parse($businessDate);
        $outlook = $forecast->forRange($property, $today, $today->addDays(13));
        $tonight = $outlook['days'][0] ?? ['sold_rooms' => 0, 'available_rooms' => 0, 'occupancy_pct' => 0.0, 'left_to_sell' => 0, 'ooo_rooms' => 0];
        $occupancyRate = round((float) $tonight['occupancy_pct'], 1);

        $user = $request->user();
        $seesMoney = (bool) $user?->is_platform_admin || (bool) $user?->can('manage_finance');

        return Inertia::render('Dashboard/Index', [
            'businessDate' => $businessDate,
            'kpis' => [
                'total_rooms' => $totalRooms,
                'in_house' => $inHouseCount,
                'occupancy_rate' => $occupancyRate,
                'arrivals_today' => $arrivalsToday,
                'departures_today' => $departuresToday,
                'ooo_rooms' => $hkCounts['out_of_order'],
            ],
            'tonight' => [
                'sold_rooms' => (int) $tonight['sold_rooms'],
                'available_rooms' => (int) $tonight['available_rooms'],
                'left_to_sell' => (int) $tonight['left_to_sell'],
                'ooo_rooms' => (int) $tonight['ooo_rooms'],
                'occupancy_pct' => (float) $tonight['occupancy_pct'],
            ],
            'outlook' => array_map(fn (array $night): array => [
                'date' => $night['date'],
                'sold_rooms' => (int) $night['sold_rooms'],
                'available_rooms' => (int) $night['available_rooms'],
                'occupancy_pct' => (float) $night['occupancy_pct'],
                'arrivals' => (int) $night['arrivals'],
                'departures' => (int) $night['departures'],
            ], $outlook['days']),
            'attention' => $this->attention($property, $today, $hkCounts['dirty']),
            'performance' => $seesMoney ? $this->performance($property, $today, $manager, $net) : null,
            'currency_code' => $property->currency_code ?: 'IDR',
            'housekeeping' => $hkCounts,
            'arrivals' => $arrivals,
            'departures' => $departures,
        ]);
    }

    /**
     * What the desk should act on today, each a count that links to where it is handled.
     *
     * @return array<string, int>
     */
    private function attention(Property $property, CarbonImmutable $today, int $dirtyRooms): array
    {
        return [
            // Rooms booked by type, arriving within a week, still without a room.
            'unassigned' => DB::table('reservation_rooms as rr')
                ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
                ->where('rr.property_id', $property->id)
                ->whereNull('rr.room_id')
                ->where('rr.status', 'active')
                ->whereIn('r.status', ['confirmed', 'checked_in'])
                ->where('rr.check_in_date', '<=', $today->addDays(7)->toDateString())
                ->where('rr.check_out_date', '>', $today->toDateString())
                ->count(),
            // Guests still in house after the day they were due to leave.
            'overdue_departures' => Reservation::query()
                ->where('property_id', $property->id)
                ->where('status', 'checked_in')
                ->whereDate('check_out_date', '<', $today->toDateString())
                ->count(),
            'dirty_rooms' => $dirtyRooms,
            'open_tickets' => MaintenanceTicket::query()
                ->where('property_id', $property->id)
                ->whereIn('status', MaintenanceTicket::OPEN_STATUSES)
                ->count(),
        ];
    }

    /**
     * The last closed day and the month to date, as the manager's report gives them, and net revenue
     * for each of the last fourteen closed days.
     *
     * @return array<string, mixed>
     */
    private function performance(Property $property, CarbonImmutable $today, ManagerReportService $manager, NetRevenue $net): array
    {
        $lastClosed = $today->subDay();
        $report = $manager->forDate($property, $lastClosed);
        $monthStart = $lastClosed->startOfMonth();
        $pick = fn (array $period, CarbonImmutable $from): array => [
            'occupancy_pct' => (float) $period['occupancy_pct'],
            'adr_minor' => (int) $period['adr_minor'],
            'revpar_minor' => (int) $period['revpar_minor'],
            'room_net_minor' => (int) $net->total($property, $from, $lastClosed)['room_net'],
        ];

        $from = $lastClosed->subDays(13);
        $byDate = $net->byDate($property, $from, $lastClosed);
        $trend = [];
        for ($day = $from; $day->lte($lastClosed); $day = $day->addDay()) {
            $date = $day->toDateString();
            $trend[] = [
                'date' => $date,
                'room_net_minor' => (int) ($byDate[$date]['room_net'] ?? 0),
                'addon_net_minor' => (int) ($byDate[$date]['addon_net'] ?? 0),
            ];
        }

        return [
            'date' => $lastClosed->toDateString(),
            'last_day' => $pick($report['today'], $lastClosed),
            'mtd' => $pick($report['mtd'], $monthStart),
            'trend' => $trend,
        ];
    }
}
