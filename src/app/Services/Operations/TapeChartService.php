<?php

namespace App\Services\Operations;

use App\Events\TapeChartUpdated;
use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\Property;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Tenant;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonPeriod;
use DomainException;
use Illuminate\Support\Facades\DB;

class TapeChartService
{
    public function __construct(
        private readonly ReservationBookingService $bookingService,
        private readonly InventoryHorizonService $inventory,
        private readonly TenantContext $tenantContext,
    ) {}

    public function getMatrix(Property $property, string $startDate, int $days = 30): array
    {
        $days = max(1, min($days, 90));
        $endDate = date('Y-m-d', strtotime("{$startDate} +{$days} days"));

        $period = CarbonPeriod::create($startDate, '1 day', $endDate)->excludeEndDate();
        $dates = [];
        foreach ($period as $day) {
            $dates[] = $day->toDateString();
        }

        $rooms = DB::table('rooms')
            ->join('room_types', 'room_types.id', '=', 'rooms.room_type_id')
            ->where('rooms.tenant_id', $property->tenant_id)
            ->where('rooms.property_id', $property->id)
            ->where('rooms.is_active', true)
            ->orderBy('room_types.code')
            ->orderBy('rooms.room_number')
            ->select([
                'rooms.id',
                'rooms.room_number',
                'rooms.room_type_id',
                'rooms.housekeeping_status',
                'room_types.code as room_type_code',
                'room_types.name as room_type_name',
                'room_types.base_rate_minor',
            ])
            ->get();

        $nights = DB::table('room_nights')
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->where('stay_date', '>=', $startDate)
            ->where('stay_date', '<', $endDate)
            ->select([
                'id',
                'room_id',
                'stay_date',
                'block_type',
                'reservation_room_id',
                'maintenance_ticket_id',
            ])
            ->get();

        $reservationRoomIds = $nights->pluck('reservation_room_id')->filter()->unique()->values()->all();
        $reservationMap = [];

        if (! empty($reservationRoomIds) && DB::getSchemaBuilder()->hasTable('reservation_rooms')) {
            $resRows = DB::table('reservation_rooms as rr')
                ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
                ->leftJoin('guests as g', 'g.id', '=', 'r.primary_guest_id')

                ->whereIn('rr.id', $reservationRoomIds)
                ->select([
                    'rr.id as reservation_room_id',
                    'rr.room_id',
                    'r.id as reservation_id',
                    'r.confirmation_code',
                    'r.status',
                    'r.check_in_date',
                    'r.check_out_date',
                    'r.estimated_total_minor',
                    'g.first_name',
                    'g.last_name',
                    DB::raw('(SELECT MIN(id) FROM folios WHERE folios.reservation_id = r.id) as folio_id'),
                ])
                ->get();

            foreach ($resRows as $row) {
                $reservationMap[(int) $row->reservation_room_id] = [
                    'reservation_room_id' => (int) $row->reservation_room_id,
                    'reservation_id' => (int) $row->reservation_id,
                    'confirmation_code' => $row->confirmation_code,
                    'status' => $row->status,
                    'guest_name' => trim(($row->first_name ?? '').' '.($row->last_name ?? '')) ?: 'Guest',
                    'check_in_date' => substr((string) $row->check_in_date, 0, 10),
                    'check_out_date' => substr((string) $row->check_out_date, 0, 10),
                    'estimated_total_minor' => (int) ($row->estimated_total_minor ?? 0),
                    'folio_id' => $row->folio_id ? (int) $row->folio_id : null,
                ];
            }
        }

        $cellsByRoom = [];
        foreach ($nights as $night) {
            $cellsByRoom[$night->room_id][$night->stay_date] = [
                'id' => $night->id,
                'block_type' => $night->block_type,
                'reservation_room_id' => $night->reservation_room_id,
                'maintenance_ticket_id' => $night->maintenance_ticket_id,
            ];
        }

        $rows = [];
        foreach ($rooms as $room) {
            $rows[] = [
                'room_id' => $room->id,
                'room_number' => $room->room_number,
                'room_type_id' => $room->room_type_id,
                'room_type_code' => $room->room_type_code,
                'room_type_name' => $room->room_type_name,
                'housekeeping_status' => $room->housekeeping_status ?? 'clean',
                'base_rate_minor' => (int) ($room->base_rate_minor ?? 0),
                'cells' => $cellsByRoom[$room->id] ?? [],
            ];
        }

        // Rooms booked by type but not yet given a room, overlapping the window, so the desk can place them.
        $unassigned = DB::table('reservation_rooms as rr')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->join('room_types as rt', 'rt.id', '=', 'rr.room_type_id')
            ->leftJoin('guests as g', 'g.id', '=', 'r.primary_guest_id')
            ->where('rr.tenant_id', $property->tenant_id)
            ->where('rr.property_id', $property->id)
            ->whereNull('rr.room_id')
            ->where('rr.status', 'active')
            ->whereIn('r.status', ['confirmed', 'checked_in'])
            ->where('rr.check_in_date', '<', $endDate)
            ->where('rr.check_out_date', '>', $startDate)
            ->orderBy('rr.check_in_date')
            ->orderBy('rr.id')
            ->select([
                'rr.id as reservation_room_id',
                'r.id as reservation_id',
                'r.confirmation_code',
                'r.status',
                'rr.room_type_id',
                'rt.code as room_type_code',
                'rt.name as room_type_name',
                'rr.check_in_date',
                'rr.check_out_date',
                'g.first_name',
                'g.last_name',
            ])
            ->get()
            ->map(fn ($row): array => [
                'reservation_room_id' => (int) $row->reservation_room_id,
                'reservation_id' => (int) $row->reservation_id,
                'confirmation_code' => $row->confirmation_code,
                'status' => $row->status,
                'guest_name' => trim(($row->first_name ?? '').' '.($row->last_name ?? '')) ?: 'Guest',
                'room_type_id' => (int) $row->room_type_id,
                'room_type_code' => $row->room_type_code,
                'room_type_name' => $row->room_type_name,
                'check_in_date' => substr((string) $row->check_in_date, 0, 10),
                'check_out_date' => substr((string) $row->check_out_date, 0, 10),
            ])
            ->values()
            ->all();

        return [
            'property_id' => $property->id,
            'start_date' => $startDate,
            'days' => count($dates),
            'dates' => $dates,
            'room_count' => count($rows),
            'rooms' => $rows,
            'reservations' => $reservationMap,
            'unassigned' => $unassigned,
        ];
    }

    /**
     * Move a reservation room to another physical room through
     * ReservationBookingService::moveRoom, so room_nights, reservation_rooms
     * (room_id + room_type_id) and room-type inventory move together.
     *
     * @return array{moved: bool, from_room_id: int, to_room_id: int, dates: list<string>}
     */
    public function moveReservationRoom(Property $property, int $reservationRoomId, int $targetRoomId): array
    {
        $tenant = Tenant::query()->findOrFail($property->tenant_id);

        $result = $this->tenantContext->runAs($tenant, function () use ($property, $reservationRoomId, $targetRoomId): array {
            $resRoom = ReservationRoom::query()
                ->where('property_id', $property->id)
                ->find($reservationRoomId);

            if (! $resRoom) {
                throw new DomainException(__('errors.stay_room_not_found'));
            }

            if ($resRoom->status !== 'active') {
                throw new DomainException(__('errors.move_inactive_line'));
            }

            $targetRoom = Room::query()
                ->where('property_id', $property->id)
                ->find($targetRoomId);

            if (! $targetRoom) {
                throw new DomainException(__('errors.target_room_not_found'));
            }

            $dates = $this->inventory->expandNights($resRoom->check_in_date, $resRoom->check_out_date);
            $fromRoomId = $resRoom->room_id !== null ? (int) $resRoom->room_id : $targetRoomId;

            if ($resRoom->room_id !== null && (int) $resRoom->room_id === $targetRoomId) {
                return ['moved' => false, 'from_room_id' => $fromRoomId, 'to_room_id' => $targetRoomId, 'dates' => $dates];
            }

            if (! $targetRoom->is_active) {
                throw new DomainException(__('errors.target_room_inactive', ['room' => $targetRoom->room_number]));
            }

            $conflict = DB::table('room_nights')
                ->where('room_id', $targetRoomId)
                ->whereIn('stay_date', $dates)
                ->where(function ($q) use ($resRoom): void {
                    $q->whereNull('reservation_room_id')->orWhere('reservation_room_id', '!=', $resRoom->id);
                })
                ->exists();

            if ($conflict) {
                throw new DomainException(__('errors.target_room_taken', ['room' => $targetRoom->room_number]));
            }

            try {
                $this->bookingService->moveRoom($resRoom, $targetRoom);
            } catch (BookingConflictException|BookingHorizonException $e) {
                throw new DomainException($e->getMessage(), 0, $e);
            }

            return ['moved' => true, 'from_room_id' => $fromRoomId, 'to_room_id' => $targetRoomId, 'dates' => $dates];
        });

        if ($result['moved']) {
            event(new TapeChartUpdated(
                tenantId: $property->tenant_id,
                propertyId: $property->id,
                action: 'room_moved',
                fromRoomId: $result['from_room_id'],
                toRoomId: $result['to_room_id'],
                reservationRoomId: $reservationRoomId,
                dates: $result['dates'],
            ));
        }

        return $result;
    }
}
