<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\HousekeepingTask;
use App\Models\Room;

final class HousekeepingService
{
    public function updateRoomStatus(Room $room, string $status, int $actorId): Room
    {
        if (! in_array($status, ['dirty', 'clean', 'inspected'], true)) {
            throw new \InvalidArgumentException("Invalid housekeeping status: {$status}");
        }

        $previous = $room->housekeeping_status;
        $room->housekeeping_status = $status;
        $room->save();

        if (in_array($status, ['clean', 'inspected'], true)) {
            HousekeepingTask::query()
                ->where('room_id', $room->id)
                ->whereIn('status', ['pending', 'in_progress', 'clean'])
                ->update([
                    'status' => $status,
                    'completed_at' => now(),
                ]);
        }

        AuditLog::create([
            'tenant_id' => $room->tenant_id,
            'actor_id' => $actorId,
            'action' => 'housekeeping.status_updated',
            'auditable_type' => Room::class,
            'auditable_id' => $room->id,
            'metadata' => ['room_number' => $room->room_number, 'from' => $previous, 'to' => $status],
        ]);

        return $room->fresh();
    }
}
