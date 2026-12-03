<?php

namespace App\Services\Operations;

use App\Models\MaintenanceTicket;
use App\Models\Room;
use Carbon\CarbonPeriod;
use DomainException;
use Illuminate\Support\Facades\DB;

class MaintenanceService
{
    public function createTicket(Room $room, array $data): MaintenanceTicket
    {
        return DB::transaction(function () use ($room, $data) {
            $blocksRoom = (bool) ($data['blocks_room'] ?? false);
            $startDate = $data['ooo_start_date'] ?? null;
            $endDate = $data['ooo_end_date'] ?? null;
            $dates = [];

            if ($blocksRoom) {
                if (! $startDate || ! $endDate) {
                    throw new DomainException('OOO start and end dates are required when blocking a room.');
                }

                $dates = $this->expandDates($startDate, $endDate);

                $conflict = DB::table('room_nights')
                    ->where('room_id', $room->id)
                    ->whereIn('stay_date', $dates)
                    ->lockForUpdate()
                    ->exists();

                if ($conflict) {
                    throw new DomainException('Room already has an active reservation or OOO block in the selected date range.');
                }
            }

            $ticket = MaintenanceTicket::create([
                'tenant_id' => $room->tenant_id,
                'property_id' => $room->property_id,
                'room_id' => $room->id,
                'reported_by' => $data['reported_by'] ?? null,
                'assigned_to' => $data['assigned_to'] ?? null,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'priority' => $data['priority'] ?? 'medium',
                'status' => 'open',
                'blocks_room' => $blocksRoom,
                'ooo_start_date' => $startDate,
                'ooo_end_date' => $endDate,
            ]);

            if ($blocksRoom) {
                $now = now();
                $rows = [];
                foreach ($dates as $date) {
                    $rows[] = [
                        'tenant_id' => $room->tenant_id,
                        'property_id' => $room->property_id,
                        'room_id' => $room->id,
                        'stay_date' => $date,
                        'block_type' => 'ooo',
                        'reservation_room_id' => null,
                        'maintenance_ticket_id' => $ticket->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('room_nights')->insert($rows);
            }

            return $ticket;
        });
    }

    public function resolveTicket(MaintenanceTicket $ticket): MaintenanceTicket
    {
        return DB::transaction(function () use ($ticket) {
            if ($ticket->blocks_room) {
                DB::table('room_nights')
                    ->where('maintenance_ticket_id', $ticket->id)
                    ->where('block_type', 'ooo')
                    ->delete();
            }

            $ticket->update([
                'status' => 'resolved',
                'resolved_at' => now(),
            ]);

            return $ticket->refresh();
        });
    }

    private function expandDates(string $startDate, string $endDate): array
    {
        $period = CarbonPeriod::create($startDate, '1 day', $endDate)->excludeEndDate();
        $dates = [];
        foreach ($period as $day) {
            $dates[] = $day->toDateString();
        }

        if (empty($dates)) {
            throw new DomainException('End date must be after start date.');
        }

        return $dates;
    }
}