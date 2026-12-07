<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\DailyRate;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class InventoryHorizonService
{
    /**
     * Pre-generate room_type_daily_inventory and basic daily_rates rows for N months ahead.
     */
    public function generateHorizonForRoomType(
        RoomType $roomType,
        CarbonInterface $startDate,
        int $months = 18
    ): int {
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = $start->addMonths($months);
        // Explicit tenant/property filter instead of the tenant global scope: without an
        // active TenantContext the scope returns zero rows, which would silently persist
        // total_rooms = 0 for the whole horizon.
        $activeRooms = Room::withoutGlobalScopes()
            ->where('tenant_id', $roomType->tenant_id)
            ->where('property_id', $roomType->property_id)
            ->where('room_type_id', $roomType->id)
            ->where('is_active', true)
            ->count();

        $invRows = [];
        $rateRows = [];
        $now = now();

        for ($d = $start; $d->lt($end); $d = $d->addDay()) {
            $dateStr = $d->toDateString();
            $invRows[] = [
                'tenant_id' => $roomType->tenant_id,
                'property_id' => $roomType->property_id,
                'room_type_id' => $roomType->id,
                'stay_date' => $dateStr,
                'total_rooms' => $activeRooms,
                'ooo_rooms' => 0,
                'booked_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $rateRows[] = [
                'tenant_id' => $roomType->tenant_id,
                'property_id' => $roomType->property_id,
                'room_type_id' => $roomType->id,
                'stay_date' => $dateStr,
                'rate_minor' => $roomType->base_rate_minor,
                'currency_code' => $roomType->currency_code,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $inserted = 0;
        foreach (array_chunk($invRows, 250) as $chunk) {
            $inserted += DB::table('room_type_daily_inventory')->insertOrIgnore($chunk);
        }
        foreach (array_chunk($rateRows, 250) as $chunk) {
            DB::table('daily_rates')->insertOrIgnore($chunk);
        }

        return $inserted;
    }

    /**
     * Adjust total_rooms across the pre-generated horizon when rooms are added/removed,
     * locking rows in ascending stay_date order to stay consistent with booking locks.
     */
    public function syncRoomCountDelta(RoomType $roomType, int $delta, CarbonInterface $fromDate): void
    {
        if ($delta === 0) {
            return;
        }

        $from = CarbonImmutable::parse($fromDate)->toDateString();

        ReadCommittedTransaction::run(function () use ($roomType, $delta, $from): void {
            $rows = RoomTypeDailyInventory::query()
                ->where('property_id', $roomType->property_id)
                ->where('room_type_id', $roomType->id)
                ->where('stay_date', '>=', $from)
                ->orderBy('stay_date', 'asc')
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                $newTotal = $row->total_rooms + $delta;
                if ($newTotal < ($row->booked_count + $row->ooo_rooms)) {
                    throw new BookingConflictException(
                        "Cannot reduce room count on {$row->stay_date->toDateString()} below existing bookings + OOO."
                    );
                }
                $row->total_rooms = $newTotal;
                $row->save();
            }
        });
    }

    /**
     * Block a physical room Out-of-Order (OOO): writes room_nights (block_type='ooo') AND
     * increments room_type_daily_inventory.ooo_rooms atomically so OOO rooms cannot be assigned.
     */
    public function blockRoomOutOfOrder(
        Room $room,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        ?int $maintenanceTicketId = null
    ): void {
        $dates = $this->expandNights($startDate, $endDate);

        ReadCommittedTransaction::run(function () use ($room, $dates, $maintenanceTicketId): void {
            $invRows = RoomTypeDailyInventory::query()
                ->where('property_id', $room->property_id)
                ->where('room_type_id', $room->room_type_id)
                ->whereIn('stay_date', $dates)
                ->orderBy('stay_date', 'asc')
                ->lockForUpdate()
                ->get();

            if ($invRows->count() !== count($dates)) {
                throw new BookingHorizonException('OOO dates exceed the pre-generated 18-month inventory horizon.');
            }

            foreach ($invRows as $inv) {
                if (($inv->booked_count + $inv->ooo_rooms + 1) > $inv->total_rooms) {
                    throw new BookingConflictException(
                        "Cannot mark room {$room->room_number} OOO on {$inv->stay_date->toDateString()}: no spare inventory."
                    );
                }
                $inv->ooo_rooms += 1;
                $inv->save();
            }

            foreach ($dates as $dateStr) {
                RoomNight::create([
                    'tenant_id' => $room->tenant_id,
                    'property_id' => $room->property_id,
                    'room_id' => $room->id,
                    'stay_date' => $dateStr,
                    'block_type' => 'ooo',
                    'reservation_room_id' => null,
                    'maintenance_ticket_id' => $maintenanceTicketId,
                ]);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function expandNights(CarbonInterface $checkIn, CarbonInterface $checkOut): array
    {
        $start = CarbonImmutable::parse($checkIn)->startOfDay();
        $end = CarbonImmutable::parse($checkOut)->startOfDay();

        if ($end->lte($start)) {
            throw new \InvalidArgumentException('check_out_date must be strictly after check_in_date.');
        }

        $dates = [];
        for ($d = $start; $d->lt($end); $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        return $dates;
    }
}
