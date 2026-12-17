<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Finance\ForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** C7.3a: occupancy forecast from the business date forward (report access), with CSV export. */
class ForecastReportController extends Controller
{
    /** Nights shown when no range is given. */
    private const DEFAULT_DAYS = 30;

    /** Longest range one request may cover, in days. */
    private const MAX_DAYS = 92;

    public function index(Request $request, ForecastService $forecast): Response
    {
        $property = Property::activeOrFail();
        [$from, $to, $businessDate] = $this->range($request, $property);

        return Inertia::render('Reports/Forecast', [
            'report' => $forecast->forRange($property, $from, $to),
            'business_date' => $businessDate->toDateString(),
        ]);
    }

    public function export(Request $request, ForecastService $forecast): StreamedResponse
    {
        $property = Property::activeOrFail();
        [$from, $to] = $this->range($request, $property);
        $report = $forecast->forRange($property, $from, $to);
        $filename = "forecast-{$property->code}-{$report['from']}-to-{$report['to']}.csv";

        return response()->streamDownload(function () use ($report): void {
            $out = fopen('php://output', 'w');
            $currency = $report['currency_code'];
            fputcsv($out, ['Date', 'Available rooms', 'Out of order', 'Sold', 'Left to sell', 'Occupancy (%)', 'Arrivals', 'Departures',
                "Room revenue on the books ({$currency})", "ADR ({$currency})"]);
            foreach ($report['days'] as $day) {
                fputcsv($out, [$day['date'], $day['available_rooms'], $day['ooo_rooms'], $day['sold_rooms'], $day['left_to_sell'],
                    $day['occupancy_pct'], $day['arrivals'], $day['departures'], $day['room_revenue_minor'], $day['adr_minor']]);
            }
            $t = $report['totals'];
            fputcsv($out, ['TOTAL', $t['available_room_nights'], $t['ooo_room_nights'], $t['sold_room_nights'], $t['left_to_sell'],
                $t['occupancy_pct'], $t['arrivals'], $t['departures'], $t['room_revenue_minor'], $t['adr_minor']]);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The requested nights, by default the next thirty from the business date. A forecast never
     * starts before the business date: closed days belong to the other reports.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable}
     */
    private function range(Request $request, Property $property): array
    {
        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:' . $businessDate->toDateString()],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'])->startOfDay() : $businessDate;
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->startOfDay() : $from->addDays(self::DEFAULT_DAYS - 1);

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => __('validation.before_or_equal', ['attribute' => 'from', 'date' => $to->toDateString()])]);
        }
        if ((int) $from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => 'The range may cover at most ' . self::MAX_DAYS . ' days.']);
        }

        return [$from, $to, $businessDate];
    }
}
