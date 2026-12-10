<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        if ($request->user()?->is_platform_admin && ! $request->session()->has('impersonating_tenant_id')) {
            return redirect('/admin');
        }

        $property = Property::activeOrFail();
        $businessDate = $property->current_business_date->toDateString();

        $rooms = Room::query()
            ->where('property_id', $property->id)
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
                'room_number' => $r->reservationRooms->first()?->room?->room_number ?? 'Unassigned',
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
                'room_number' => $r->reservationRooms->first()?->room?->room_number ?? 'Unassigned',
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

        $occupancyRate = $totalRooms > 0
            ? round(($inHouseCount / $totalRooms) * 100, 1)
            : 0.0;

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
            'housekeeping' => $hkCounts,
            'arrivals' => $arrivals,
            'departures' => $departures,
        ]);
    }
}
