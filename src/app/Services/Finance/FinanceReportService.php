<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;

/**
 * C7.2: finance report over a range of business dates. Each day carries net revenue by kind (the
 * NetRevenue rules), the taxable base (net rooms and add-ons, before service charge and tax), money
 * received and refunded per method, and the net money in. Days without entries are listed as zero.
 */
final class FinanceReportService
{
    public function __construct(private readonly NetRevenue $net) {}

    /** @return array<string, mixed> */
    public function forRange(Property $property, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $byDate = $this->net->byDate($property, $from, $to);
        $days = [];
        $totals = $this->row(NetRevenue::empty());

        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            $row = ['date' => $date] + $this->row($byDate[$date] ?? NetRevenue::empty());
            $days[] = $row;

            foreach (['revenue', 'received', 'refunds', 'payments'] as $group) {
                foreach ($row[$group] as $key => $value) {
                    $totals[$group][$key] += $value;
                }
            }
            $totals['taxable_base'] += $row['taxable_base'];
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'property_name' => $property->name,
            'currency_code' => $property->currency_code,
            'days' => $days,
            'totals' => $totals,
        ];
    }

    /**
     * @param array{revenue: array<string, int>, payments: array<string, int>, received: array<string, int>, refunds: array<string, int>, room_net: int, addon_net: int} $money
     * @return array<string, mixed>
     */
    private function row(array $money): array
    {
        return [
            'revenue' => $money['revenue'],
            'taxable_base' => $money['room_net'] + $money['addon_net'],
            'received' => $money['received'],
            'refunds' => $money['refunds'],
            'payments' => $money['payments'],
        ];
    }
}
