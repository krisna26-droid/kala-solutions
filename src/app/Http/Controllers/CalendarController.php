<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\Room;
use App\Models\RoomNight;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CalendarController extends Controller
{
    public function index(Request $request): Response
    {
        $property = Property::query()->firstOrFail();
        $start = CarbonImmutable::parse($request->query('start', $property->current_business_date->toDateString()))->startOfDay();
        $days = [];
        for ($i = 0; $i < 14; $i++) {
            $days[] = $start->addDays($i)->toDateString();
        }
        $end = $start->addDays(14)->toDateString();

        $rooms = Room::query()
            ->with('roomType')
            ->where('property_id', $property->id)
            ->orderBy('room_number')
            ->get()
            ->map(fn (Room $r): array => [
                'id' => $r->id,
                'room_number' => $r->room_number,
                'room_type' => $r->roomType->name,
                'housekeeping_status' => $r->housekeeping_status,
            ]);

        $nights = RoomNight::query()
            ->with('reservationRoom.reservation.primaryGuest')
            ->where('property_id', $property->id)
            ->where('stay_date', '>=', $start->toDateString())
            ->where('stay_date', '<', $end)
            ->get()
            ->map(fn (RoomNight $n): array => [
                'room_id' => $n->room_id,
                'stay_date' => $n->stay_date->toDateString(),
                'block_type' => $n->block_type,
                'reservation_id' => $n->reservationRoom?->reservation_id,
                'status' => $n->reservationRoom?->reservation?->status ?? 'ooo',
                'label' => $n->block_type === 'ooo'
                    ? 'OOO'
                    : trim(($n->reservationRoom?->reservation?->primaryGuest?->first_name ?? '') . ' ' . ($n->reservationRoom?->reservation?->primaryGuest?->last_name ?? '')),
            ]);

        return Inertia::render('Calendar/Index', [
            'days' => $days,
            'rooms' => $rooms,
            'nights' => $nights,
            'startDate' => $start->toDateString(),
        ]);
    }
}
