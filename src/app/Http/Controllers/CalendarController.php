<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Services\Booking\AllotmentHolds;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rooms still for sale per room type and night. The tape chart shows which guest is in which
 * room; this answers how much is left to sell, from the same daily inventory and allotment
 * holds that the rate calendar and the booking engine use.
 */
class CalendarController extends Controller
{
    private const SPANS = [7, 14, 30];

    private const DEFAULT_SPAN = 14;

    public function index(Request $request, AllotmentHolds $holds): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();
        $start = $this->startFrom($request->query('start'), $businessDate);
        $span = in_array((int) $request->query('days'), self::SPANS, true) ? (int) $request->query('days') : self::DEFAULT_SPAN;

        $dates = [];
        $days = [];
        for ($i = 0; $i < $span; $i++) {
            $day = $start->addDays($i);
            $dates[] = $day->toDateString();
            $days[] = ['date' => $day->toDateString(), 'weekday' => $day->dayOfWeekIso];
        }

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
        $held = $holds->heldByTypeAndNight($property, $types->pluck('id')->map(fn ($id): int => (int) $id)->all(), $dates);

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

        return Inertia::render('Calendar/Index', [
            'days' => $days,
            'types' => $rows,
            'totals' => $totals,
            'startDate' => $start->toDateString(),
            'businessDate' => $businessDate->toDateString(),
            'span' => $span,
            'spans' => self::SPANS,
        ]);
    }

    private function startFrom(mixed $value, CarbonImmutable $fallback): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return $fallback;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value) ?: $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }
}
