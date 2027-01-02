<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;

/**
 * Rooms still for sale per room type and night: the daily inventory less out-of-order rooms,
 * bookings and allotment holds. The room calendar and the tape chart both read it, so the two
 * pages never disagree about what is free.
 */
class RoomAvailability
{
    public function __construct(private readonly AllotmentHolds $holds) {}

    /**
     * @param  list<string>  $dates  Y-m-d nights, in order
     * @return array{types: list<array<string, mixed>>, totals: list<array<string, mixed>>}
     */
    public function grid(Property $property, array $dates): array
    {
        $types = RoomType::query()->where('property_id', $property->id)->orderBy('code')->get();
        $roomCounts = Room::query()
            ->where('property_id', $property->id)
            ->selectRaw('room_type_id, count(*) as aggregate')
            ->groupBy('room_type_id')
            ->pluck('aggregate', 'room_type_id');
        $inventory = RoomTypeDailyInventory::query()
            ->where('property_id', $property->id)
            ->whereIn('stay_date', $dates)
            ->get()
            ->groupBy('room_type_id')
            ->map(fn ($rows) => $rows->keyBy(fn (RoomTypeDailyInventory $row): string => $row->stay_date->toDateString()));
        $held = $this->holds->heldByTypeAndNight($property, $types->pluck('id')->map(fn ($id): int => (int) $id)->all(), $dates);

        $rows = $types->map(function (RoomType $type) use ($dates, $inventory, $held, $roomCounts): array {
            $nights = array_map(function (string $date) use ($type, $inventory, $held): array {
                $row = $inventory->get($type->id)?->get($date);
                if ($row === null) {
                    return ['date' => $date, 'total' => null, 'ooo' => null, 'booked' => null, 'held' => null, 'free' => null];
                }
                $hold = (int) ($held[$type->id][$date] ?? 0);

                return [
                    'date' => $date,
                    'total' => (int) $row->total_rooms,
                    'ooo' => (int) $row->ooo_rooms,
                    'booked' => (int) $row->booked_count,
                    'held' => $hold,
                    'free' => max(0, $row->total_rooms - $row->ooo_rooms - $row->booked_count - $hold),
                ];
            }, $dates);

            return [
                'id' => $type->id,
                'code' => $type->code,
                'name' => $type->name,
                'is_active' => (bool) $type->is_active,
                'rooms' => (int) ($roomCounts[$type->id] ?? 0),
                'nights' => $nights,
            ];
        })->values();

        $totals = array_map(function (int $index, string $date) use ($rows): array {
            $known = $rows->map(fn (array $type): array => $type['nights'][$index])->filter(fn (array $night): bool => $night['total'] !== null);
            $sellable = (int) $known->sum(fn (array $night): int => $night['total'] - $night['ooo']);
            $booked = (int) $known->sum('booked');

            return [
                'date' => $date,
                'sellable' => $sellable,
                'booked' => $booked,
                'free' => (int) $known->sum('free'),
                // Share of the rooms that could be sold that are sold.
                'occupancy' => $sellable > 0 ? (int) round($booked / $sellable * 100) : 0,
                // False when some room type has no inventory for the night yet.
                'complete' => $known->count() === $rows->count(),
            ];
        }, array_keys($dates), $dates);

        return ['types' => $rows->all(), 'totals' => $totals];
    }

    /** A Y-m-d date from the query string, or the fallback when it is missing or not a real date. */
    public static function dateOr(mixed $value, string $fallback): string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return $fallback;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : $fallback;
    }
}
