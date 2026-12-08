<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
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
    /** One place for a reservation: guest, stay, folios, payments and history. Read-only. */
    public function show(int $reservation): Response
    {
        $property = Property::activeOrFail();

        /** @var Reservation $model */
        $model = Reservation::query()
            ->where('property_id', $property->id)
            ->with(['primaryGuest', 'reservationRooms.room', 'reservationRooms.roomType', 'reservationGuests.guest'])
            ->findOrFail($reservation);

        $nights = (int) $model->check_in_date->diffInDays($model->check_out_date);
        $guest = $model->primaryGuest;

        // Existing folios only: viewing a reservation must never create one.
        $folios = Folio::query()
            ->where('reservation_id', $model->id)
            ->where('property_id', $property->id)
            ->orderBy('id')
            ->get();

        $payments = $folios->isEmpty() ? collect() : PaymentTransaction::query()
            ->where('property_id', $property->id)
            ->whereIn('folio_id', $folios->pluck('id'))
            ->latest('id')
            ->get();

        $audit = AuditLog::query()
            ->where('auditable_type', Reservation::class)
            ->where('auditable_id', $model->id)
            ->orderBy('id')
            ->get();
        $actorNames = User::query()
            ->whereIn('id', $audit->pluck('actor_id')->filter()->unique())
            ->pluck('name', 'id');

        $history = collect([[
            'action' => 'reservation.created',
            'actor_name' => null,
            'at' => $model->created_at?->toIso8601String(),
            'details' => ['source' => $model->source],
        ]])->concat($audit->map(fn (AuditLog $log): array => [
            'action' => $log->action,
            'actor_name' => $log->actor_id ? ($actorNames[$log->actor_id] ?? null) : null,
            'at' => $log->created_at?->toIso8601String(),
            'details' => array_intersect_key((array) $log->metadata, array_flip(['reason'])),
        ]));

        return Inertia::render('Reservations/Show', [
            'reservation' => [
                'id' => $model->id,
                'confirmation_code' => $model->confirmation_code,
                'status' => $model->status,
                'source' => $model->source,
                'notes' => $model->notes,
                'check_in_date' => $model->check_in_date->toDateString(),
                'check_out_date' => $model->check_out_date->toDateString(),
                'nights' => $nights,
                'currency_code' => $model->currency_code,
                'estimated_total_minor' => (int) $model->estimated_total_minor,
                'created_at' => $model->created_at?->toIso8601String(),
            ],
            'guest' => $guest === null ? null : [
                'id' => $guest->id,
                'full_name' => trim($guest->first_name . ' ' . $guest->last_name),
                'email' => $guest->email,
                'phone' => $guest->phone,
                'doc_type' => $guest->doc_type,
                'issuing_country' => $guest->issuing_country,
                'has_id_document' => filled($guest->id_number_hash) || filled($guest->getRawOriginal('id_number_encrypted')),
            ],
            'additional_guests' => $model->reservationGuests
                ->reject(fn ($rg) => (bool) $rg->is_primary || $rg->guest === null)
                ->map(fn ($rg): array => ['id' => $rg->guest->id, 'full_name' => trim($rg->guest->first_name . ' ' . $rg->guest->last_name)])
                ->values(),
            'rooms' => $model->reservationRooms->map(fn ($rr): array => [
                'id' => $rr->id,
                'room_type' => $rr->roomType?->name,
                'room_number' => $rr->room?->room_number,
                'status' => $rr->status,
                'check_in_date' => $rr->check_in_date?->toDateString(),
                'check_out_date' => $rr->check_out_date?->toDateString(),
                'nights' => $rr->check_in_date && $rr->check_out_date ? (int) $rr->check_in_date->diffInDays($rr->check_out_date) : 0,
            ])->values(),
            'folios' => $folios->map(fn (Folio $folio): array => [
                'id' => $folio->id,
                'folio_number' => $folio->folio_number,
                'status' => $folio->status,
                'currency_code' => $folio->currency_code,
                'balance_minor' => $folio->balanceMinor(),
            ])->values(),
            'payments' => $payments->map(fn (PaymentTransaction $tx): array => [
                'id' => $tx->id,
                'external_reference' => $tx->external_reference,
                'provider' => $tx->provider,
                'status' => $tx->status,
                'purpose' => $tx->purpose,
                'capture_method' => $tx->capture_method,
                'currency' => $tx->currency,
                'amount_minor' => (int) $tx->amount_minor,
                'authorized_amount_minor' => (int) $tx->authorized_amount_minor,
                'captured_amount_minor' => (int) $tx->captured_amount_minor,
                'refunded_amount_minor' => (int) $tx->refunded_amount_minor,
                'authorization_expires_at' => $tx->authorization_expires_at?->toIso8601String(),
                'created_at' => $tx->created_at?->toIso8601String(),
            ])->values(),
            'history' => $history->values(),
            'actions' => [
                'can_check_in' => $model->status === 'confirmed',
                'can_check_out' => $model->status === 'checked_in',
                'can_cancel' => $model->status === 'confirmed',
                'can_no_show' => $model->status === 'confirmed',
            ],
        ]);
    }

    public function index(): Response
    {
        $property = Property::activeOrFail();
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
            'room_id' => ['nullable', 'integer', 'required_without:room_ids'],
            'room_ids' => ['nullable', 'array', 'min:1'],
            'room_ids.*' => ['integer'],
            'check_in_date' => ['required', 'date'],
            'check_out_date' => ['required', 'date', 'after:check_in_date'],
        ]);

        $property = Property::activeOrFail();
        $targetRoomIds = ! empty($data['room_ids']) ? $data['room_ids'] : [(int) $data['room_id']];
        $rooms = Room::query()->where('property_id', $property->id)->whereIn('id', $targetRoomIds)->get();
        abort_if($rooms->isEmpty(), 422, 'No valid rooms selected.');
        $roomRequests = $rooms->map(fn (Room $r): array => ['room_type_id' => $r->room_type_id, 'room_id' => $r->id])->values()->all();

        $guest = Guest::create([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'email' => $data['email'] ?? null,
            'doc_type' => ($data['doc_type'] ?? null) ?: null,
            'issuing_country' => ($data['issuing_country'] ?? null) ?: null,
            'id_number_encrypted' => ($data['id_number'] ?? null) ?: null,
        ]);

        try {
            $res = $booking->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse($data['check_in_date']),
                CarbonImmutable::parse($data['check_out_date']),
                $roomRequests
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

    public function cancel(int $reservation, Request $request, FrontDeskService $frontDesk): RedirectResponse
    {
        $reservation = Reservation::query()->findOrFail($reservation);
        try {
            $frontDesk->cancel($reservation, (int) $request->user()->id, (string) $request->input('reason', 'Staff cancelled'));
            return back()->with('success', "Reservasi {$reservation->confirmation_code} dibatalkan dan inventaris kamar dilepas.");
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function noShow(int $reservation, Request $request, FrontDeskService $frontDesk): RedirectResponse
    {
        $reservation = Reservation::query()->findOrFail($reservation);
        try {
            $frontDesk->markNoShow($reservation, (int) $request->user()->id, (string) $request->input('reason', 'Guest no-show'));
            return back()->with('success', "Reservasi {$reservation->confirmation_code} ditandai No-Show dan inventaris dilepas.");
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
