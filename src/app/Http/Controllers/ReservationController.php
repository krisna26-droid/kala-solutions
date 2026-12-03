<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Operations\FrontDeskService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReservationController extends Controller
{
    public function index(): Response
    {
        $property = Property::query()->firstOrFail();
        $folioService = app(FolioService::class);

        $reservations = Reservation::query()
            ->with(['primaryGuest', 'reservationRooms.room', 'reservationRooms.roomType'])
            ->where('property_id', $property->id)
            ->latest('id')
            ->get()
            ->map(function (Reservation $r) use ($folioService): array {
                $folio = $folioService->getOrCreatePrimaryFolio($r);
                $rr = $r->reservationRooms->first();

                return [
                    'id' => $r->id,
                    'confirmation_code' => $r->confirmation_code,
                    'guest_name' => trim($r->primaryGuest->first_name . ' ' . $r->primaryGuest->last_name),
                    'status' => $r->status,
                    'check_in_date' => $r->check_in_date->toDateString(),
                    'check_out_date' => $r->check_out_date->toDateString(),
                    'room_number' => $rr?->room?->room_number ?? 'Unassigned',
                    'room_type' => $rr?->roomType?->name ?? '-',
                    'estimated_total_minor' => $r->estimated_total_minor,
                    'folio_id' => $folio->id,
                    'balance_minor' => $folio->balanceMinor(),
                ];
            });

        $rooms = Room::query()
            ->with('roomType')
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->orderBy('room_number')
            ->get()
            ->map(fn (Room $r): array => [
                'id' => $r->id,
                'room_type_id' => $r->room_type_id,
                'label' => "{$r->room_number} — {$r->roomType->name}",
            ]);

        return Inertia::render('Reservations/Index', [
            'reservations' => $reservations,
            'rooms' => $rooms,
            'roomTypes' => RoomType::query()->where('property_id', $property->id)->get(['id', 'name', 'base_rate_minor']),
        ]);
    }

    public function store(Request $request, ReservationBookingService $booking): RedirectResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email'],
            'doc_type' => ['nullable', 'string', 'max:32'],
            'issuing_country' => ['nullable', 'string', 'size:2'],
            'id_number' => ['nullable', 'string', 'max:64'],
            'room_id' => ['required', 'integer'],
            'check_in_date' => ['required', 'date'],
            'check_out_date' => ['required', 'date', 'after:check_in_date'],
        ]);

        $property = Property::query()->firstOrFail();
        $room = Room::query()->where('property_id', $property->id)->findOrFail($data['room_id']);

        $guest = Guest::create([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'email' => $data['email'] ?? null,
            'doc_type' => $data['doc_type'] ?: null,
            'issuing_country' => $data['issuing_country'] ?: null,
            'id_number_encrypted' => $data['id_number'] ?: null,
        ]);

        try {
            $res = $booking->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse($data['check_in_date']),
                CarbonImmutable::parse($data['check_out_date']),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]]
            );

            return redirect()->route('reservations.index')->with('success', "Reservasi {$res->confirmation_code} berhasil dibuat.");
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function checkIn(Reservation $reservation, Request $request, FrontDeskService $frontDesk): RedirectResponse
    {
        try {
            $frontDesk->checkIn($reservation, (int) $request->user()->id);
            return back()->with('success', "Check-in {$reservation->confirmation_code} berhasil.");
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function checkOut(Reservation $reservation, Request $request, FrontDeskService $frontDesk): RedirectResponse
    {
        try {
            $frontDesk->checkOut($reservation, (int) $request->user()->id);
            return back()->with('success', "Check-out {$reservation->confirmation_code} selesai. Kamar otomatis ditandai Dirty.");
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
