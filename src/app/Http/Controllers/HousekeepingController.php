<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\HousekeepingTask;
use App\Models\Property;
use App\Models\Room;
use App\Services\Operations\HousekeepingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HousekeepingController extends Controller
{
    public function index(): Response
    {
        $property = Property::activeOrFail();

        $rooms = Room::query()
            ->with('roomType')
            ->where('property_id', $property->id)
            ->orderBy('room_number')
            ->get()
            ->map(fn (Room $r): array => [
                'id' => $r->id,
                'room_number' => $r->room_number,
                'room_type' => $r->roomType->name,
                'floor' => $r->floor ?? '-',
                'housekeeping_status' => $r->housekeeping_status,
            ]);

        $tasks = HousekeepingTask::query()
            ->with('room')
            ->where('property_id', $property->id)
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (HousekeepingTask $t): array => [
                'id' => $t->id,
                'room_number' => $t->room?->room_number ?? '-',
                'business_date' => $t->business_date->toDateString(),
                'status' => $t->status,
                'notes' => $t->notes,
            ]);

        return Inertia::render('Housekeeping/Index', [
            'rooms' => $rooms,
            'tasks' => $tasks,
        ]);
    }

    public function updateStatus(int $room, Request $request, HousekeepingService $service): RedirectResponse
    {
        $room = Room::query()->where('property_id', Property::activeOrFail()->id)->findOrFail($room);
        $data = $request->validate(['status' => ['required', 'in:dirty,clean,inspected']]);

        $service->updateRoomStatus($room, $data['status'], (int) $request->user()->id);

        return back()->with('success', "Status kamar {$room->room_number} diubah menjadi {$data['status']}.");
    }
}
