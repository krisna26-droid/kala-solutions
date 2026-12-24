<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\HousekeepingTask;
use App\Models\Property;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * C6.2: the cleaning list a business day starts with. Every room whose guest stays on (arrived
 * before the day, leaves after it) gets a stayover task and is marked dirty so it is serviced.
 * Rooms that already have an open task, or were already serviced that day, are left as they are,
 * so building the list again never duplicates it. Turnovers are opened at check-out.
 */
final class DailyHousekeepingPlanner
{
    public function __construct(private readonly TenantContext $tenants) {}

    /** @return int the number of stayover tasks opened */
    public function plan(Property $property, ?string $businessDate = null): int
    {
        $tenant = Tenant::query()->findOrFail($property->tenant_id);

        return $this->tenants->runAs($tenant, function () use ($property, $businessDate): int {
            $day = CarbonImmutable::parse($businessDate ?? Property::query()->findOrFail($property->id)->current_business_date)->toDateString();

            $roomIds = ReservationRoom::query()
                ->where('property_id', $property->id)
                ->where('status', 'active')
                ->whereNotNull('room_id')
                ->whereDate('check_in_date', '<', $day)
                ->whereDate('check_out_date', '>', $day)
                ->whereHas('reservation', fn ($q) => $q->where('status', 'checked_in'))
                ->orderBy('room_id')
                ->pluck('room_id')
                ->unique();

            $opened = 0;
            foreach ($roomIds as $roomId) {
                $opened += DB::transaction(function () use ($property, $roomId, $day): int {
                    $room = Room::query()->where('property_id', $property->id)->whereKey($roomId)->lockForUpdate()->first();
                    if ($room === null) {
                        return 0;
                    }

                    $alreadyListed = HousekeepingTask::query()
                        ->where('room_id', $room->id)
                        ->where(fn ($q) => $q->whereIn('status', HousekeepingTask::OPEN_STATUSES)
                            ->orWhere(fn ($q) => $q->whereDate('business_date', $day)->where('task_type', HousekeepingTask::TYPE_STAYOVER)))
                        ->exists();
                    if ($alreadyListed) {
                        return 0;
                    }

                    HousekeepingTask::create([
                        'tenant_id' => $property->tenant_id,
                        'property_id' => $property->id,
                        'room_id' => $room->id,
                        'task_type' => HousekeepingTask::TYPE_STAYOVER,
                        'business_date' => $day,
                        'status' => 'pending',
                    ]);

                    if (in_array($room->housekeeping_status, ['clean', 'inspected'], true)) {
                        $room->forceFill(['housekeeping_status' => 'dirty'])->save();
                    }

                    return 1;
                });
            }

            return $opened;
        });
    }
}
