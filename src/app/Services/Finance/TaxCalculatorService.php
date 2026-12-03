<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\TaxRule;
use Illuminate\Support\Collection;

final class TaxCalculatorService
{
    /**
     * Compute net base + ordered tax/service lines using integer basis points (10000 = 100%).
     *
     * @param Collection<int, TaxRule> $rules Ordered by calculation_order ASC
     * @return array{net_minor: int, lines: list<array{code: string, name: string, entry_type: string, amount_minor: int}>, total_minor: int}
     */
    public function calculate(int $amountMinor, Collection $rules): array
    {
        $activeRules = $rules
            ->filter(static fn (TaxRule $r): bool => $r->is_active)
            ->sortBy('calculation_order')
            ->values();

        if ($activeRules->isEmpty()) {
            return [
                'net_minor' => $amountMinor,
                'lines' => [],
                'total_minor' => $amountMinor,
            ];
        }

        $isInclusive = (bool) $activeRules->first()->is_inclusive;

        if ($isInclusive) {
            return $this->calculateInclusive($amountMinor, $activeRules);
        }

        return $this->calculateExclusive($amountMinor, $activeRules);
    }

    /**
     * @param Collection<int, TaxRule> $rules
     */
    private function calculateExclusive(int $baseMinor, Collection $rules): array
    {
        $runningTotal = $baseMinor;
        $lines = [];

        foreach ($rules as $rule) {
            $taxable = $rule->is_compound ? $runningTotal : $baseMinor;
            $taxAmount = (int) round(($taxable * $rule->rate_bps) / 10_000, 0, PHP_ROUND_HALF_UP);
            $runningTotal += $taxAmount;

            $lines[] = [
                'code' => $rule->code,
                'name' => $rule->name,
                'entry_type' => str_contains(strtolower($rule->code), 'svc') ? 'service_charge' : 'tax',
                'amount_minor' => $taxAmount,
            ];
        }

        return [
            'net_minor' => $baseMinor,
            'lines' => $lines,
            'total_minor' => $runningTotal,
        ];
    }

    /**
     * Back-calculate net base & tax components from an inclusive gross total.
     *
     * @param Collection<int, TaxRule> $rules
     */
    private function calculateInclusive(int $grossMinor, Collection $rules): array
    {
        // Compute exact combined multiplier: starts at 1.0
        $multiplier = 1.0;
        foreach ($rules as $rule) {
            $rate = $rule->rate_bps / 10_000.0;
            $multiplier = $rule->is_compound
                ? $multiplier * (1.0 + $rate)
                : $multiplier + $rate;
        }

        $estimatedNet = (int) round($grossMinor / $multiplier, 0, PHP_ROUND_HALF_UP);
        $calc = $this->calculateExclusive($estimatedNet, $rules);

        // Absorb any 1-unit rounding remainder cleanly into net_minor so total_minor === grossMinor
        $diff = $grossMinor - $calc['total_minor'];
        $calc['net_minor'] += $diff;
        $calc['total_minor'] = $grossMinor;

        return $calc;
    }
}
