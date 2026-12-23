<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Models\PromoCode;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * C8.2b: promo codes on the booking engine. Decides whether a code applies to a stay and a plan,
 * takes the discount off the nightly room prices, and uses the code up one time.
 */
final class PromoCodeService
{
    /** Reasons a code applies to no plan of the stay. */
    public const STAY_REASONS = ['not_found', 'inactive', 'scheduled', 'expired', 'used_up', 'stay_dates', 'min_nights'];

    public function find(Property $property, ?string $code): ?PromoCode
    {
        $code = self::normalize($code);
        if ($code === '') {
            return null;
        }

        return PromoCode::query()->where('property_id', $property->id)->where('code', $code)->first();
    }

    public static function normalize(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    /**
     * Why the code cannot be used for this stay on this business date, or null when it can. A plan
     * restriction is checked separately with refusalForPlan().
     */
    public function refusalForStay(?PromoCode $promo, CarbonImmutable $checkIn, int $nights, CarbonImmutable $businessDate): ?string
    {
        if ($promo === null) {
            return 'not_found';
        }

        $status = $promo->statusOn($businessDate);
        if ($status !== 'active') {
            return $status;
        }

        return $this->refusalForChangedStay($promo, $checkIn, $nights);
    }

    /**
     * For a booking that already used the code and moves to other dates: only the rules about the
     * stay itself count. Whether the code is still on sale (active, bookable window, uses left)
     * decided the booking when it was made and does not take the discount away now.
     */
    public function refusalForChangedStay(?PromoCode $promo, CarbonImmutable $checkIn, int $nights): ?string
    {
        if ($promo === null) {
            return 'not_found';
        }

        $arrival = $checkIn->toDateString();
        if (($promo->stay_from !== null && $arrival < $promo->stay_from->toDateString())
            || ($promo->stay_until !== null && $arrival > $promo->stay_until->toDateString())) {
            return 'stay_dates';
        }

        if ($promo->min_nights !== null && $nights < $promo->min_nights) {
            return 'min_nights';
        }

        return null;
    }

    /** 'rate_plan' when the code is limited to other plans (the base rate has no plan id). */
    public function refusalForPlan(PromoCode $promo, ?int $ratePlanId): ?string
    {
        $plans = array_map('intval', $promo->rate_plan_ids ?? []);
        if ($plans === []) {
            return null;
        }

        return $ratePlanId !== null && in_array($ratePlanId, $plans, true) ? null : 'rate_plan';
    }

    /**
     * The nightly room prices with the discount taken off. A percentage comes off each night; a
     * fixed amount is spread over the nights in proportion to their price, the last night taking the
     * rounding, and never takes more than the stay costs.
     *
     * @param array<string, int> $nightlyRates date => room price in minor units
     * @return array{rates: array<string, int>, discount: int}
     */
    public function discount(PromoCode $promo, array $nightlyRates): array
    {
        $subtotal = array_sum($nightlyRates);
        if ($subtotal <= 0 || $nightlyRates === []) {
            return ['rates' => $nightlyRates, 'discount' => 0];
        }

        $rates = [];
        if ($promo->discount_type === 'percent') {
            $percent = min(100, max(0, (int) $promo->discount_value));
            foreach ($nightlyRates as $date => $rate) {
                $rates[$date] = $rate - (int) round($rate * $percent / 100);
            }
        } else {
            $amount = min($subtotal, max(0, (int) $promo->discount_value));
            $left = $amount;
            $dates = array_keys($nightlyRates);
            $last = end($dates);
            foreach ($nightlyRates as $date => $rate) {
                $share = $date === $last ? $left : min($left, intdiv($rate * $amount, $subtotal));
                $share = min($share, $rate);
                $rates[$date] = $rate - $share;
                $left -= $share;
            }
        }

        return ['rates' => $rates, 'discount' => $subtotal - array_sum($rates)];
    }

    /**
     * Counts one use of the code; false when it was used up in the meantime. Call it inside the
     * transaction that creates the booking so a failed booking gives the use back.
     */
    public function redeem(PromoCode $promo): bool
    {
        return DB::table('promo_codes')
            ->where('id', $promo->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('max_uses')->orWhereColumn('times_used', '<', 'max_uses'))
            ->increment('times_used') === 1;
    }

    /** Gives one use of the code back, when a booking no longer has its discount. */
    public function release(int $promoCodeId): void
    {
        DB::table('promo_codes')->where('id', $promoCodeId)->where('times_used', '>', 0)->decrement('times_used');
    }

    /** @return array<string, mixed> what the booking keeps of the code */
    public function snapshot(PromoCode $promo, int $discountMinor): array
    {
        return [
            'code' => $promo->code,
            'name' => $promo->name,
            'discount_type' => $promo->discount_type,
            'discount_value' => (int) $promo->discount_value,
            'discount_minor' => $discountMinor,
        ];
    }
}
