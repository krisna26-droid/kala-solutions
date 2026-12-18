<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Services\Finance\TaxCalculatorService;
use Illuminate\Support\Collection;

/**
 * C8.2c: one rule for counting and pricing an extra booked with a stay, shared by the booking
 * engine quote, the stay's projected total and Night Audit, so the three can never disagree.
 *
 * A per-night extra is sold on every night; a per-stay or per-guest extra once, on the first night.
 * Each night's amount is taxed on its own, exactly as Night Audit posts it.
 */
final class AddonPricing
{
    public function __construct(private readonly TaxCalculatorService $taxCalculator)
    {
    }

    public static function quantityOn(string $pricing, int $guests, bool $firstNight): int
    {
        $guests = max(1, $guests);

        return match ($pricing) {
            'per_night' => 1,
            'per_guest_per_night' => $guests,
            'per_guest' => $firstNight ? $guests : 0,
            default => $firstNight ? 1 : 0,
        };
    }

    /**
     * @param  list<string>  $stayDates  nights of the stay, in order
     * @return array<string, int> quantity sold on each night that has one
     */
    public static function schedule(string $pricing, int $guests, array $stayDates): array
    {
        $schedule = [];
        foreach (array_values($stayDates) as $index => $date) {
            $quantity = self::quantityOn($pricing, $guests, $index === 0);
            if ($quantity > 0) {
                $schedule[$date] = $quantity;
            }
        }

        return $schedule;
    }

    /**
     * Net and taxes of one posting, as FolioService::postAddonCharge books it.
     *
     * @return array{net_minor: int, taxes_minor: int}
     */
    public function charge(int $amountMinor, bool $applyTaxes, Collection $rules): array
    {
        if (! $applyTaxes || $amountMinor <= 0) {
            return ['net_minor' => max(0, $amountMinor), 'taxes_minor' => 0];
        }

        $calc = $this->taxCalculator->calculate($amountMinor, $rules);

        return ['net_minor' => (int) $calc['net_minor'], 'taxes_minor' => (int) $calc['total_minor'] - (int) $calc['net_minor']];
    }

    /**
     * @param  array<string, int>  $schedule
     * @return array{quantity: int, subtotal_minor: int, net_minor: int, taxes_minor: int, total_minor: int}
     */
    public function quote(int $unitMinor, bool $applyTaxes, array $schedule, Collection $rules): array
    {
        $net = 0;
        $taxes = 0;
        foreach ($schedule as $quantity) {
            $charge = $this->charge($unitMinor * $quantity, $applyTaxes, $rules);
            $net += $charge['net_minor'];
            $taxes += $charge['taxes_minor'];
        }
        $quantity = array_sum($schedule);

        return [
            'quantity' => $quantity,
            'subtotal_minor' => $unitMinor * $quantity,
            'net_minor' => $net,
            'taxes_minor' => $taxes,
            'total_minor' => $net + $taxes,
        ];
    }
}
