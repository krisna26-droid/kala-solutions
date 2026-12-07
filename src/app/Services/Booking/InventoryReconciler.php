<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Single definition of what room_type_daily_inventory *should* contain, derived from the
 * source records (reservation_rooms, room_nights, rooms). Used both to report drift
 * (kala:reconcile-inventory) and to repair it (kala:repair-inventory).
 *
 * Expected values per (room_type_id, stay_date):
 *  - booked_count = active reservation_rooms covering the night
 *  - ooo_rooms    = OOO room_nights of rooms of that type on the night
 *  - total_rooms  = active rooms of that type (checked from the business date onward only;
 *                   historical rows keep the count they were sold against)
 *
 * reservation_rooms with the legacy status 'confirmed' (written by the old OTA ingest) are
 * mapped from their reservation status: cancelled -> cancelled, no_show -> no_show,
 * anything else -> active.
 */
final class InventoryReconciler
{
    private const LEGACY_STATUS = 'confirmed';

    /**
     * @return list<array{room_type_id: int, stay_date: string, field: string, current: int, expected: int}>
     */
    public function findDrift(Property $property): array
    {
        $rows = DB::table('room_type_daily_inventory')
            ->where('property_id', $property->id)
            ->orderBy('room_type_id')
            ->orderBy('stay_date')
            ->get(['id', 'room_type_id', 'stay_date', 'total_rooms', 'ooo_rooms', 'booked_count']);

        return $this->compare($property, $rows);
    }

    /**
     * @return array{legacy_statuses: int, drift: list<array{room_type_id: int, stay_date: string, field: string, current: int, expected: int}>}
     */
    public function repair(Property $property, bool $dryRun = false): array
    {
        if ($dryRun) {
            return [
                'legacy_statuses' => count($this->legacyReservationRooms($property)),
                'drift' => $this->findDrift($property),
            ];
        }

        return ReadCommittedTransaction::run(function () use ($property): array {
            // Lock in the same (room_type_id, stay_date) order the booking paths use.
            $rows = DB::table('room_type_daily_inventory')
                ->where('property_id', $property->id)
                ->orderBy('room_type_id')
                ->orderBy('stay_date')
                ->lockForUpdate()
                ->get(['id', 'room_type_id', 'stay_date', 'total_rooms', 'ooo_rooms', 'booked_count']);

            $legacy = $this->legacyReservationRooms($property);
            foreach ($legacy as $rr) {
                DB::table('reservation_rooms')
                    ->where('id', $rr->id)
                    ->update(['status' => $this->mapLegacyStatus((string) $rr->reservation_status), 'updated_at' => now()]);
            }

            $drift = $this->compare($property, $rows);

            $updatesById = [];
            foreach ($drift as $item) {
                $updatesById[$item['row_id']][$item['field']] = $item['expected'];
            }
            foreach ($updatesById as $rowId => $values) {
                DB::table('room_type_daily_inventory')
                    ->where('id', $rowId)
                    ->update($values + ['updated_at' => now()]);
            }

            return ['legacy_statuses' => count($legacy), 'drift' => $drift];
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return list<array{row_id: int, room_type_id: int, stay_date: string, field: string, current: int, expected: int}>
     */
    private function compare(Property $property, $rows): array
    {
        $booked = $this->expectedBooked($property);
        $ooo = $this->expectedOoo($property);
        $totals = $this->expectedTotals($property);
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();

        $drift = [];
        foreach ($rows as $row) {
            $typeId = (int) $row->room_type_id;
            $date = substr((string) $row->stay_date, 0, 10);

            $expected = [
                'booked_count' => $booked[$typeId][$date] ?? 0,
                'ooo_rooms' => $ooo[$typeId][$date] ?? 0,
            ];
            if ($date >= $businessDate) {
                $expected['total_rooms'] = $totals[$typeId] ?? 0;
            }

            foreach ($expected as $field => $value) {
                if ((int) $row->{$field} !== $value) {
                    $drift[] = [
                        'row_id' => (int) $row->id,
                        'room_type_id' => $typeId,
                        'stay_date' => $date,
                        'field' => $field,
                        'current' => (int) $row->{$field},
                        'expected' => $value,
                    ];
                }
            }
        }

        return $drift;
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function expectedBooked(Property $property): array
    {
        $reservationRooms = DB::table('reservation_rooms as rr')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->where('rr.property_id', $property->id)
            ->whereIn('rr.status', ['active', self::LEGACY_STATUS])
            ->get(['rr.room_type_id', 'rr.check_in_date', 'rr.check_out_date', 'rr.status', 'r.status as reservation_status']);

        $counts = [];
        foreach ($reservationRooms as $rr) {
            $status = $rr->status === self::LEGACY_STATUS
                ? $this->mapLegacyStatus((string) $rr->reservation_status)
                : $rr->status;

            if ($status !== 'active') {
                continue;
            }

            $night = CarbonImmutable::parse($rr->check_in_date)->startOfDay();
            $checkOut = CarbonImmutable::parse($rr->check_out_date)->startOfDay();
            for (; $night->lt($checkOut); $night = $night->addDay()) {
                $date = $night->toDateString();
                $counts[(int) $rr->room_type_id][$date] = ($counts[(int) $rr->room_type_id][$date] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function expectedOoo(Property $property): array
    {
        $rows = DB::table('room_nights')
            ->join('rooms', 'rooms.id', '=', 'room_nights.room_id')
            ->where('room_nights.property_id', $property->id)
            ->where('room_nights.block_type', 'ooo')
            ->groupBy('rooms.room_type_id', 'room_nights.stay_date')
            ->get(['rooms.room_type_id', 'room_nights.stay_date', DB::raw('COUNT(*) as total')]);

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->room_type_id][substr((string) $row->stay_date, 0, 10)] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * @return array<int, int>
     */
    private function expectedTotals(Property $property): array
    {
        return DB::table('rooms')
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->groupBy('room_type_id')
            ->get(['room_type_id', DB::raw('COUNT(*) as total')])
            ->mapWithKeys(fn ($row) => [(int) $row->room_type_id => (int) $row->total])
            ->all();
    }

    /**
     * @return list<object>
     */
    private function legacyReservationRooms(Property $property): array
    {
        return DB::table('reservation_rooms as rr')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->where('rr.property_id', $property->id)
            ->where('rr.status', self::LEGACY_STATUS)
            ->get(['rr.id', 'r.status as reservation_status'])
            ->all();
    }

    private function mapLegacyStatus(string $reservationStatus): string
    {
        return match ($reservationStatus) {
            'cancelled' => 'cancelled',
            'no_show' => 'no_show',
            default => 'active',
        };
    }
}
