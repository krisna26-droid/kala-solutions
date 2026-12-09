<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The front desk's day (C2.1): arrivals, departures and in-house guests for the business date.
 * Read-only: it never creates folios or changes data.
 */
class FrontDeskController extends Controller
{
    public function index(): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();

        $base = fn () => Reservation::query()
            ->where('property_id', $property->id)
            ->with(['primaryGuest', 'reservationRooms.room', 'reservationRooms.roomType'])
            ->orderBy('check_in_date')
            ->orderBy('id');

        $arrivals = $base()
            ->where('status', 'confirmed')
            ->whereDate('check_in_date', '<=', $businessDate)
            ->whereDate('check_out_date', '>', $businessDate)
            ->get();

        $inHouse = $base()->where('status', 'checked_in')->get();
        $departures = $inHouse->filter(fn (Reservation $r): bool => $r->check_out_date->toDateString() <= $businessDate)->values();

        $balances = $this->balances($arrivals->merge($inHouse));

        return Inertia::render('FrontDesk/Index', [
            'business_date' => $businessDate,
            'counts' => [
                'arrivals' => $arrivals->count(),
                'departures' => $departures->count(),
                'in_house' => $inHouse->count(),
            ],
            'arrivals' => $arrivals->map(fn (Reservation $r): array => $this->row($r, $balances, true))->values(),
            'departures' => $departures->map(fn (Reservation $r): array => $this->row($r, $balances, false))->values(),
            'in_house' => $inHouse->map(fn (Reservation $r): array => $this->row($r, $balances, false))->values(),
        ]);
    }

    /**
     * Open balance per reservation across all of its folios, in two queries.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return array<int, int>
     */
    private function balances(Collection $reservations): array
    {
        $ids = $reservations->pluck('id')->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $folioToReservation = Folio::query()->whereIn('reservation_id', $ids)->pluck('reservation_id', 'id');
        if ($folioToReservation->isEmpty()) {
            return [];
        }

        $sums = FolioEntry::query()
            ->whereIn('folio_id', $folioToReservation->keys())
            ->groupBy('folio_id')
            ->selectRaw('folio_id, SUM(amount_minor) as total')
            ->pluck('total', 'folio_id');

        $balances = [];
        foreach ($sums as $folioId => $total) {
            $reservationId = (int) $folioToReservation[$folioId];
            $balances[$reservationId] = ($balances[$reservationId] ?? 0) + (int) $total;
        }

        return $balances;
    }

    /** @param  array<int, int>  $balances */
    private function row(Reservation $r, array $balances, bool $isArrival): array
    {
        $rooms = $r->reservationRooms->where('status', 'active')->values();

        $blocker = null;
        if ($isArrival) {
            if ($rooms->contains(fn (ReservationRoom $rr): bool => $rr->room_id === null)) {
                $blocker = 'unassigned';
            } elseif ($rooms->contains(fn (ReservationRoom $rr): bool => ! in_array($rr->room?->housekeeping_status, ['clean', 'inspected'], true))) {
                $blocker = 'room_not_clean';
            }
        }

        return [
            'id' => $r->id,
            'confirmation_code' => $r->confirmation_code,
            'guest_name' => trim(($r->primaryGuest->first_name ?? '') . ' ' . ($r->primaryGuest->last_name ?? '')),
            'group_name' => $r->group_name,
            'check_in_date' => $r->check_in_date->toDateString(),
            'check_out_date' => $r->check_out_date->toDateString(),
            'nights' => (int) $r->check_in_date->diffInDays($r->check_out_date),
            'adults' => (int) $r->adults,
            'children' => (int) $r->children,
            'currency_code' => $r->currency_code,
            'balance_minor' => $balances[$r->id] ?? 0,
            'rooms' => $rooms->map(fn (ReservationRoom $rr): array => [
                'room_number' => $rr->room?->room_number,
                'room_type' => $rr->roomType?->name,
                'housekeeping_status' => $rr->room?->housekeeping_status,
            ])->values()->all(),
            'ready' => $isArrival ? $blocker === null : null,
            'blocker' => $blocker,
        ];
    }
}
