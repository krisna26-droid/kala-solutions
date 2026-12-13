<?php

namespace App\Services\Operations;

use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\MaintenanceTicket;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReadCommittedTransaction;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class MaintenanceService
{
    public function __construct(
        private readonly InventoryHorizonService $inventory,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Create a maintenance ticket. When it blocks the room, the out-of-order nights are
     * written through InventoryHorizonService so room_type_daily_inventory.ooo_rooms
     * stays in sync with room_nights (and a unit already sold cannot be taken out of order).
     */
    public function createTicket(Room $room, array $data): MaintenanceTicket
    {
        $blocksRoom = (bool) ($data['blocks_room'] ?? false);
        $startDate = $data['ooo_start_date'] ?? null;
        $endDate = $data['ooo_end_date'] ?? null;

        $start = null;
        $end = null;
        $dates = [];

        if ($blocksRoom) {
            if (! $startDate || ! $endDate) {
                throw new DomainException('OOO start and end dates are required when blocking a room.');
            }

            $start = CarbonImmutable::parse($startDate)->startOfDay();
            $end = CarbonImmutable::parse($endDate)->startOfDay();
            if ($end->lte($start)) {
                throw new DomainException('End date must be after start date.');
            }

            $dates = $this->inventory->expandNights($start, $end);
        }

        $tenant = Tenant::query()->findOrFail($room->tenant_id);

        return $this->tenantContext->runAs($tenant, fn (): MaintenanceTicket => ReadCommittedTransaction::run(
            function () use ($room, $data, $blocksRoom, $startDate, $endDate, $start, $end, $dates): MaintenanceTicket {
                if ($blocksRoom) {
                    $conflict = DB::table('room_nights')
                        ->where('room_id', $room->id)
                        ->whereIn('stay_date', $dates)
                        ->exists();

                    if ($conflict) {
                        throw new DomainException('Room already has an active reservation or OOO block in the selected date range.');
                    }

                    $this->ensureInventoryHorizon($room, $start, $dates);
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
                    'out_of_service' => ! $blocksRoom && (bool) ($data['out_of_service'] ?? false),
                    'ooo_start_date' => $startDate,
                    'ooo_end_date' => $endDate,
                ]);

                if ($blocksRoom) {
                    try {
                        $this->inventory->blockRoomOutOfOrder($room, $start, $end, $ticket->id);
                    } catch (BookingConflictException|BookingHorizonException $e) {
                        throw new DomainException($e->getMessage(), 0, $e);
                    }
                }

                return $ticket;
            }
        ));
    }

    /**
     * Resolve a ticket and release its OOO nights back to inventory. Idempotent.
     */
    public function resolveTicket(MaintenanceTicket $ticket, ?int $resolvedBy = null, ?string $note = null): MaintenanceTicket
    {
        return ReadCommittedTransaction::run(function () use ($ticket, $resolvedBy, $note): MaintenanceTicket {
            $locked = MaintenanceTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'resolved') {
                return $locked;
            }

            if ($locked->blocks_room) {
                $this->inventory->releaseOutOfOrderBlock($locked->id);
            }

            $locked->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolved_by' => $resolvedBy,
                'resolution_note' => $note,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * @param  list<string>  $dates
     */
    private function ensureInventoryHorizon(Room $room, CarbonImmutable $start, array $dates): void
    {
        $existing = RoomTypeDailyInventory::query()
            ->where('property_id', $room->property_id)
            ->where('room_type_id', $room->room_type_id)
            ->whereIn('stay_date', $dates)
            ->count();

        if ($existing < count($dates)) {
            $roomType = RoomType::withoutGlobalScopes()->findOrFail($room->room_type_id);
            $this->inventory->generateHorizonForRoomType(
                $roomType,
                $start,
                (int) config('kala.inventory_horizon_months', 18)
            );
        }
    }
}
