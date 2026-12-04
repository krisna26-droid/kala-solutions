<?php

namespace App\Services\Operations;

use App\Events\TapeChartUpdated;
use App\Models\Property;
use Carbon\CarbonPeriod;
use DomainException;
use Illuminate\Support\Facades\DB;

class TapeChartService
{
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
                    'g.email as guest_email',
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
                    'guest_email' => $row->guest_email,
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

        return [
            'property_id' => $property->id,
            'start_date' => $startDate,
            'days' => count($dates),
            'dates' => $dates,
            'room_count' => count($rows),
            'rooms' => $rows,
            'reservations' => $reservationMap,
        ];
    }

    public function moveReservationRoom(Property $property, int $reservationRoomId, int $targetRoomId): array
    {
        $result = DB::transaction(function () use ($property, $reservationRoomId, $targetRoomId) {
            $targetRoom = DB::table('rooms')
                ->where('id', $targetRoomId)
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->first();

            if (! $targetRoom) {
                throw new DomainException('Target room not found in this property.');
            }

            $currentNights = DB::table('room_nights')
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->where('reservation_room_id', $reservationRoomId)
                ->lockForUpdate()
                ->get();

            if ($currentNights->isEmpty()) {
                throw new DomainException('No active room nights found for this reservation room.');
            }

            $fromRoomId = (int) $currentNights->first()->room_id;
            $dates = $currentNights->pluck('stay_date')->all();

            if ($fromRoomId === $targetRoomId) {
                return [
                    'moved' => false,
                    'from_room_id' => $fromRoomId,
                    'to_room_id' => $targetRoomId,
                    'dates' => $dates,
                ];
            }

            $conflict = DB::table('room_nights')
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->where('room_id', $targetRoomId)
                ->whereIn('stay_date', $dates)
                ->lockForUpdate()
                ->exists();

            if ($conflict) {
                throw new DomainException('Target room has a conflict (reservation or OOO) on one or more dates.');
            }

            DB::table('room_nights')
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->where('reservation_room_id', $reservationRoomId)
                ->update([
                    'room_id' => $targetRoomId,
                    'updated_at' => now(),
                ]);

            if (DB::getSchemaBuilder()->hasTable('reservation_rooms')) {
                DB::table('reservation_rooms')
                    ->where('id', $reservationRoomId)
                    ->where('tenant_id', $property->tenant_id)
                    ->update([
                        'room_id' => $targetRoomId,
                        'updated_at' => now(),
                    ]);
            }

            return [
                'moved' => true,
                'from_room_id' => $fromRoomId,
                'to_room_id' => $targetRoomId,
                'dates' => $dates,
            ];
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
