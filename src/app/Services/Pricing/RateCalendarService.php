<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Services\Booking\AllotmentHolds;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * C3.3: the rate calendar. Reads what every plan sells at per night (derived and inherited rules
 * included) and applies bulk changes to chosen fields, plans, dates and weekdays.
 */
class RateCalendarService
{
    /** Fields a bulk update may change, with the value each has when nothing is set. */
    public const DEFAULTS = [
        'rate_override_minor' => null,
        'min_los' => 1,
        'max_los' => null,
        'closed_to_arrival' => false,
        'closed_to_departure' => false,
        'stop_sell' => false,
    ];

    public function __construct(private readonly RateRestrictionService $pricing) {}

    /**
     * @return array{dates: list<array{date: string, weekday: int}>, room_types: list<array<string, mixed>>}
     */
    public function grid(Property $property, CarbonImmutable $start, int $days): array
    {
        $dates = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->addDays($i);
            $dates[] = ['date' => $day->toDateString(), 'weekday' => $day->dayOfWeekIso];
        }
        $dateStrings = array_column($dates, 'date');

        $inventory = RoomTypeDailyInventory::query()
            ->where('property_id', $property->id)
            ->whereIn('stay_date', $dateStrings)
            ->get()
            ->groupBy('room_type_id');

        $plansByType = RatePlan::query()
            ->where('property_id', $property->id)
            ->with('parent:id,code')
            ->orderBy('code')
            ->get()
            ->groupBy('room_type_id');

        $roomTypes = RoomType::query()
            ->where('property_id', $property->id)
            ->orderBy('code')
            ->get()
            ->map(function (RoomType $type) use ($inventory, $plansByType, $dateStrings, $property): array {
                $rows = ($inventory->get($type->id) ?? collect())
                    ->keyBy(fn (RoomTypeDailyInventory $row) => $row->stay_date->toDateString());
                // Rooms held by allotments are not for sale until released.
                $held = app(AllotmentHolds::class)->heldByNight($property, (int) $type->id, $dateStrings);

                return [
                    'id' => $type->id,
                    'code' => $type->code,
                    'name' => $type->name,
                    'is_active' => (bool) $type->is_active,
                    // null where no inventory row exists yet (beyond the generated horizon).
                    'availability' => array_map(function (string $date) use ($rows, $held): ?int {
                        $row = $rows->get($date);

                        return $row === null ? null : max(0, $row->total_rooms - $row->ooo_rooms - $row->booked_count - ($held[$date] ?? 0));
                    }, $dateStrings),
                    'plans' => ($plansByType->get($type->id) ?? collect())
                        ->map(fn (RatePlan $plan): array => $this->planRow($plan, $dateStrings))
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();

        return ['dates' => $dates, 'room_types' => $roomTypes];
    }

    /**
     * Applies $changes (a subset of DEFAULTS' keys; null clears a nullable field, min_los null
     * resets it to 1) to every chosen plan on every date of the range falling on $weekdays.
     * A night that ends up with nothing set loses its row, so a derived plan follows its parent
     * again. All or nothing: a night that would end with max LOS below min LOS refuses the update.
     *
     * @param  Collection<int, RatePlan>  $plans
     * @param  list<int>  $weekdays  ISO weekdays, 1 = Monday
     * @param  array<string, mixed>  $changes
     * @return int number of plan-nights written or cleared
     */
    public function bulkApply(Property $property, Collection $plans, string $startDate, string $endDate, array $weekdays, array $changes, ?int $actorId): int
    {
        $dates = [];
        foreach (CarbonPeriod::create($startDate, $endDate) as $day) {
            if (in_array($day->dayOfWeekIso, $weekdays, true)) {
                $dates[] = $day->toDateString();
            }
        }

        $cells = DB::transaction(function () use ($property, $plans, $dates, $changes): int {
            $cells = 0;

            foreach ($plans as $plan) {
                $existing = RateRestriction::query()
                    ->where('rate_plan_id', $plan->id)
                    ->whereIn('stay_date', $dates)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy(fn (RateRestriction $r) => $r->stay_date->toDateString());

                foreach ($dates as $date) {
                    $row = $existing->get($date);
                    $values = $row === null ? self::DEFAULTS : $row->only(array_keys(self::DEFAULTS));
                    foreach ($changes as $field => $value) {
                        $values[$field] = $field === 'min_los' ? (int) ($value ?? 1) : $value;
                    }
                    $values = $this->normalise($values);

                    if ($values['max_los'] !== null && $values['max_los'] < $values['min_los']) {
                        throw ValidationException::withMessages([
                            'changes.min_los' => "Pada {$date} plan {$plan->code} akan punya min LOS {$values['min_los']} di atas max LOS {$values['max_los']}. Ubah keduanya bersamaan.",
                        ]);
                    }

                    if ($values === self::DEFAULTS) {
                        if ($row !== null) {
                            $row->delete();
                            $cells++;
                        }

                        continue;
                    }

                    if ($row === null) {
                        RateRestriction::create([
                            'tenant_id' => $property->tenant_id,
                            'property_id' => $property->id,
                            'rate_plan_id' => $plan->id,
                            'stay_date' => $date,
                        ] + $values);
                    } else {
                        $row->update($values);
                    }
                    $cells++;
                }
            }

            return $cells;
        });

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => $actorId,
            'action' => 'rates.bulk_updated',
            'auditable_type' => Property::class,
            'auditable_id' => $property->id,
            'metadata' => [
                'plans' => $plans->pluck('code')->values()->all(),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'weekdays' => $weekdays,
                'changes' => $changes,
                'cells' => $cells,
            ],
        ]);

        return $cells;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function normalise(array $values): array
    {
        return [
            'rate_override_minor' => $values['rate_override_minor'] === null ? null : (int) $values['rate_override_minor'],
            'min_los' => max(1, (int) ($values['min_los'] ?? 1)),
            'max_los' => $values['max_los'] === null ? null : (int) $values['max_los'],
            'closed_to_arrival' => (bool) $values['closed_to_arrival'],
            'closed_to_departure' => (bool) $values['closed_to_departure'],
            'stop_sell' => (bool) $values['stop_sell'],
        ];
    }

    /**
     * @param  list<string>  $dates
     * @return array<string, mixed>
     */
    private function planRow(RatePlan $plan, array $dates): array
    {
        $nights = $this->pricing->effectiveNights($plan, $dates);

        return [
            'id' => $plan->id,
            'code' => $plan->code,
            'name' => $plan->name,
            'is_active' => (bool) $plan->is_active,
            'parent_code' => $plan->parent?->code,
            'cells' => array_map(function (string $date) use ($nights, $plan): array {
                $rule = $nights[$date]['rule'];
                $own = $rule !== null && (int) $rule->rate_plan_id === (int) $plan->id;

                return [
                    'date' => $date,
                    'rate_minor' => $nights[$date]['rate_minor'],
                    'own' => $own,
                    'inherited' => $rule !== null && ! $own,
                    'override' => $own && $rule->rate_override_minor !== null,
                    'min_los' => $rule !== null ? (int) $rule->min_los : 1,
                    'max_los' => $rule?->max_los !== null ? (int) $rule->max_los : null,
                    'closed_to_arrival' => (bool) ($rule?->closed_to_arrival ?? false),
                    'closed_to_departure' => (bool) ($rule?->closed_to_departure ?? false),
                    'stop_sell' => (bool) ($rule?->stop_sell ?? false),
                ];
            }, $dates),
        ];
    }
}
