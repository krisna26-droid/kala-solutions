<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Finance\AnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    /** Longest range one request may cover, in days. */
    private const MAX_DAYS = 92;

    public function index(Request $request, AnalyticsService $analytics): Response
    {
        $property = Property::activeOrFail();

        [$startDate, $endDate, $businessDate] = $this->range($request, $property);

        return Inertia::render('Reports/Analytics', [
            'report' => $analytics->getPerformanceReport($property, $startDate, $endDate),
            'business_date' => $businessDate,
        ]);
    }

    public function exportCsv(Request $request, AnalyticsService $analytics): StreamedResponse
    {
        $property = Property::activeOrFail();

        [$startDate, $endDate] = $this->range($request, $property);

        $report = $analytics->getPerformanceReport($property, $startDate, $endDate);
        $filename = "analytics-{$property->code}-{$startDate}-to-{$endDate}.csv";

        return response()->streamDownload(function () use ($report): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Date',
                'Available Rooms',
                'Occupied Rooms',
                'Occupancy (%)',
                "Room Revenue ({$report['currency_code']})",
                "Add-on Revenue ({$report['currency_code']})",
                "ADR ({$report['currency_code']})",
                "RevPAR ({$report['currency_code']})",
            ]);

            foreach ($report['daily'] as $row) {
                fputcsv($out, [
                    $row['date'],
                    $row['available_rooms'],
                    $row['occupied_rooms'],
                    $row['occupancy_pct'],
                    $row['room_revenue_minor'],
                    $row['addon_revenue_minor'],
                    $row['adr_minor'],
                    $row['revpar_minor'],
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * The requested range, by default the last seven days up to the current business date.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function range(Request $request, Property $property): array
    {
        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();
        $data = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:' . $businessDate->toDateString()],
        ]);

        $end = isset($data['end_date']) ? CarbonImmutable::parse($data['end_date'])->startOfDay() : $businessDate;
        $start = isset($data['start_date']) ? CarbonImmutable::parse($data['start_date'])->startOfDay() : $end->subDays(6);

        if ($start->greaterThan($end)) {
            throw ValidationException::withMessages(['start_date' => __('validation.before_or_equal', ['attribute' => 'start date', 'date' => $end->toDateString()])]);
        }
        if ((int) $start->diffInDays($end) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['start_date' => 'The range may cover at most ' . self::MAX_DAYS . ' days.']);
        }

        return [$start->toDateString(), $end->toDateString(), $businessDate->toDateString()];
    }
}
