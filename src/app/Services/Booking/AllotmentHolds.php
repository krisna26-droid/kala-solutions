<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Rooms that allotments hold back from general sale, worked out when asked so they always follow
 * the business date, cancellations and date changes.
 *
 * On a night inside an active allotment the hold is its rooms minus the rooms already booked for
 * it (pickup), until the night's release date: `release_days` before the night. From the business
 * date that reaches the release date on, the night is released and holds nothing.
 *
 * Bookings that arrive from channels are taken while `ignoring()` runs: the channel has already
 * sold the room, and turning a sold booking away when a room is physically free helps nobody.
 */
final class AllotmentHolds
{
    private bool $ignoring = false;

    /**
     * Runs the callback with holds switched off for booking checks.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function ignoring(callable $callback): mixed
    {
        $previous = $this->ignoring;
        $this->ignoring = true;

        try {
            return $callback();
        } finally {
            $this->ignoring = $previous;
        }
    }

    /**
     * What a booking check must keep free per night: the holds, or nothing while `ignoring()` runs.
     * The holds of `$exceptAllotmentId` do not count: a booking for that contract may use them.
     *
     * @param list<string|CarbonInterface> $dates
     * @return array<string, int>
     */
    public function blockingByNight(Property|int $property, int $roomTypeId, array $dates, ?int $exceptAllotmentId = null): array
    {
        if ($this->ignoring) {
            return array_fill_keys(self::normalise($dates), 0);
        }

        return $this->heldByNight($property, $roomTypeId, $dates, $exceptAllotmentId);
    }

    /**
     * @param list<string|CarbonInterface> $dates
     * @return array<string, int> every requested night, zero where nothing is held
     */
    public function heldByNight(Property|int $property, int $roomTypeId, array $dates, ?int $exceptAllotmentId = null): array
    {
        return $this->heldByTypeAndNight($property, [$roomTypeId], $dates, $exceptAllotmentId)[$roomTypeId];
    }

    /**
     * @param list<int> $roomTypeIds
     * @param list<string|CarbonInterface> $dates
     * @return array<int, array<string, int>> every requested room type and night, zero where nothing is held
     */
    public function heldByTypeAndNight(Property|int $property, array $roomTypeIds, array $dates, ?int $exceptAllotmentId = null): array
    {
        $propertyId = $property instanceof Property ? (int) $property->id : $property;
        $dates = self::normalise($dates);
        $result = [];
        foreach ($roomTypeIds as $typeId) {
            $result[(int) $typeId] = array_fill_keys($dates, 0);
        }
        if ($dates === [] || $result === []) {
            return $result;
        }

        $allotments = DB::table('allotments')
            ->where('property_id', $propertyId)
            ->where('is_active', true)
            ->whereIn('room_type_id', array_keys($result))
            ->where('start_date', '<=', end($dates))
            ->where('end_date', '>=', $dates[0])
            ->when($exceptAllotmentId !== null, fn ($q) => $q->where('id', '!=', $exceptAllotmentId))
            ->get(['id', 'room_type_id', 'start_date', 'end_date', 'rooms', 'release_days']);
        if ($allotments->isEmpty()) {
            return $result;
        }

        $businessDate = self::businessDate($propertyId);
        $pickup = $this->pickup($allotments->pluck('id')->map(fn ($id): int => (int) $id)->all(), $dates[0], end($dates));

        foreach ($allotments as $allotment) {
            $start = self::day($allotment->start_date);
            $end = self::day($allotment->end_date);
            foreach ($dates as $night) {
                if ($night < $start || $night > $end || self::isReleased($night, (int) $allotment->release_days, $businessDate)) {
                    continue;
                }
                $result[(int) $allotment->room_type_id][$night] += max(0, (int) $allotment->rooms - ($pickup[(int) $allotment->id][$night] ?? 0));
            }
        }

        return $result;
    }

    /**
     * Rooms of each allotment's own room type booked for it, per night, by live reservations.
     *
     * @param list<int> $allotmentIds
     * @return array<int, array<string, int>>
     */
    public function pickup(array $allotmentIds, string $first, string $last): array
    {
        if ($allotmentIds === []) {
            return [];
        }

        $rows = DB::table('reservation_rooms as rr')
            ->join('reservations as r', 'r.id', '=', 'rr.reservation_id')
            ->join('allotments as a', 'a.id', '=', 'r.allotment_id')
            ->whereIn('r.allotment_id', $allotmentIds)
            ->whereColumn('rr.room_type_id', 'a.room_type_id')
            ->where('rr.status', 'active')
            ->whereNotIn('r.status', ['cancelled', 'no_show'])
            ->where('rr.check_in_date', '<=', $last)
            ->where('rr.check_out_date', '>', $first)
            ->get(['r.allotment_id', 'rr.check_in_date', 'rr.check_out_date']);

        $pickup = [];
        foreach ($rows as $row) {
            $night = max(self::day($row->check_in_date), $first);
            $out = self::day($row->check_out_date);
            while ($night < $out && $night <= $last) {
                $pickup[(int) $row->allotment_id][$night] = ($pickup[(int) $row->allotment_id][$night] ?? 0) + 1;
                $night = CarbonImmutable::parse($night)->addDay()->toDateString();
            }
        }

        return $pickup;
    }

    /** The business date from which the night no longer holds rooms. */
    public static function releaseDate(string $night, int $releaseDays): string
    {
        return CarbonImmutable::parse($night)->subDays(max(0, $releaseDays))->toDateString();
    }

    public static function isReleased(string $night, int $releaseDays, string $businessDate): bool
    {
        return self::releaseDate($night, $releaseDays) <= $businessDate;
    }

    public static function businessDate(int $propertyId): string
    {
        $value = DB::table('properties')->where('id', $propertyId)->value('current_business_date');

        return $value === null ? CarbonImmutable::now()->toDateString() : self::day($value);
    }

    /**
     * @param list<string|CarbonInterface> $dates
     * @return list<string>
     */
    private static function normalise(array $dates): array
    {
        $days = array_values(array_unique(array_map(fn ($date): string => self::day($date), $dates)));
        sort($days);

        return $days;
    }

    private static function day(mixed $value): string
    {
        return $value instanceof CarbonInterface ? $value->toDateString() : substr((string) $value, 0, 10);
    }
}
