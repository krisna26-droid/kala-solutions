<?php

namespace App\Services\Pricing;

use App\Models\RatePlan;
use App\Models\RateRestriction;
use Carbon\CarbonPeriod;
use DomainException;

class RateRestrictionService
{
    /**
     * Upsert restrictions for a date range [startDate, endDate] inclusive.
     */
    public function upsertRange(RatePlan $ratePlan, string $startDate, string $endDate, array $attributes): void
    {
        $period = CarbonPeriod::create($startDate, '1 day', $endDate);

        foreach ($period as $day) {
            RateRestriction::updateOrCreate(
                [
                    'rate_plan_id' => $ratePlan->id,
                    'stay_date' => $day->toDateString(),
                ],
                [
                    'tenant_id' => $ratePlan->tenant_id,
                    'property_id' => $ratePlan->property_id,
                    'rate_override_minor' => $attributes['rate_override_minor'] ?? null,
                    'min_los' => $attributes['min_los'] ?? 1,
                    'max_los' => $attributes['max_los'] ?? null,
                    'closed_to_arrival' => (bool) ($attributes['closed_to_arrival'] ?? false),
                    'closed_to_departure' => (bool) ($attributes['closed_to_departure'] ?? false),
                    'stop_sell' => (bool) ($attributes['stop_sell'] ?? false),
                ]
            );
        }
    }

    /**
     * Validate CTA/CTD/LOS/Stop-Sell restrictions and calculate stay quote in minor units.
     *
     * @return array<string, mixed>
     */
    public function quoteStay(RatePlan $ratePlan, string $checkIn, string $checkOut, int $adults = 2): array
    {
        if (! $ratePlan->is_active) {
            throw new DomainException('Rate plan is not active.');
        }

        $period = CarbonPeriod::create($checkIn, '1 day', $checkOut)->excludeEndDate();
        $stayDates = [];
        foreach ($period as $day) {
            $stayDates[] = $day->toDateString();
        }

        $nights = count($stayDates);
        if ($nights < 1) {
            throw new DomainException('Check-out date must be after check-in date.');
        }

        $allDatesToFetch = array_merge($stayDates, [$checkOut]);
        $restrictions = RateRestriction::query()
            ->where('rate_plan_id', $ratePlan->id)
            ->whereIn('stay_date', $allDatesToFetch)
            ->get()
            ->keyBy(fn (RateRestriction $r) => $r->stay_date->toDateString());

        // 1. Check Arrival Restrictions (CTA, Min/Max LOS)
        $arrivalRule = $restrictions->get($checkIn);
        if ($arrivalRule) {
            if ($arrivalRule->closed_to_arrival) {
                throw new DomainException("Rate plan is Closed to Arrival (CTA) on {$checkIn}.");
            }
            if ($nights < $arrivalRule->min_los) {
                throw new DomainException("Minimum length of stay is {$arrivalRule->min_los} night(s) for arrival on {$checkIn}.");
            }
            if ($arrivalRule->max_los !== null && $nights > $arrivalRule->max_los) {
                throw new DomainException("Maximum length of stay is {$arrivalRule->max_los} night(s) for arrival on {$checkIn}.");
            }
        }

        // 2. Check Departure Restriction (CTD)
        $departureRule = $restrictions->get($checkOut);
        if ($departureRule && $departureRule->closed_to_departure) {
            throw new DomainException("Rate plan is Closed to Departure (CTD) on {$checkOut}.");
        }

        // 3. Check Stop-Sell & Calculate Nightly Pricing
        $extraPersons = max(0, $adults - $ratePlan->base_occupancy);
        $extraPersonPerNight = $extraPersons * $ratePlan->extra_person_rate_minor;

        $breakdown = [];
        $roomTotalMinor = 0;
        $extraTotalMinor = 0;

        foreach ($stayDates as $date) {
            $rule = $restrictions->get($date);
            if ($rule && $rule->stop_sell) {
                throw new DomainException("Rate plan is Stop-Sell on {$date}.");
            }

            $nightlyRate = ($rule && $rule->rate_override_minor !== null)
                ? $rule->rate_override_minor
                : $ratePlan->base_rate_minor;

            $roomTotalMinor += $nightlyRate;
            $extraTotalMinor += $extraPersonPerNight;

            $breakdown[] = [
                'date' => $date,
                'room_rate_minor' => $nightlyRate,
                'extra_person_minor' => $extraPersonPerNight,
                'subtotal_minor' => $nightlyRate + $extraPersonPerNight,
            ];
        }

        return [
            'rate_plan_code' => $ratePlan->code,
            'meal_plan' => $ratePlan->meal_plan,
            'nights' => $nights,
            'adults' => $adults,
            'room_total_minor' => $roomTotalMinor,
            'extra_person_total_minor' => $extraTotalMinor,
            'total_minor' => $roomTotalMinor + $extraTotalMinor,
            'nightly_breakdown' => $breakdown,
        ];
    }
}
