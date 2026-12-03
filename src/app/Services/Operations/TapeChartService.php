<?php

namespace App\Services\Operations;

use App\Events\TapeChartUpdated;
use App\Models\Property;
use Carbon\CarbonPeriod;
use DomainException;
use Illuminate\Support\Facades\DB;

class TapeChartService
{
    /**
     * Build a lightweight, flat Tape Chart matrix for up to 100+ rooms x 90 days
     * using direct query builder reads (zero Eloquent hydration overhead).
     *
     * @return array<string, mixed>
     */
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
                'room_types.code as room_type_code',
                'room_types.name as room_type_name',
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
        ];
    }

    /**
     * Atomically move a reservation_room's nights to another room within the same property
     * and broadcast a real-time TapeChartUpdated event for Laravel Reverb.
     *
     * @return array<string, mixed>
     */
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

            // Lock and check target room availability for all dates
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
