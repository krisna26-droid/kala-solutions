<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Finance\AnalyticsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    public function index(Request $request, AnalyticsService $analytics): Response
    {
        $property = Property::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->firstOrFail();

        $defaultEnd = $property->current_business_date->toDateString();
        $defaultStart = $property->current_business_date->subDays(6)->toDateString();

        $startDate = (string) $request->query('start_date', $defaultStart);
        $endDate = (string) $request->query('end_date', $defaultEnd);

        return Inertia::render('Reports/Analytics', [
            'report' => $analytics->getPerformanceReport($property, $startDate, $endDate),
        ]);
    }

    public function exportCsv(Request $request, AnalyticsService $analytics): StreamedResponse
    {
        $property = Property::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->firstOrFail();

        $defaultEnd = $property->current_business_date->toDateString();
        $defaultStart = $property->current_business_date->subDays(6)->toDateString();

        $startDate = (string) $request->query('start_date', $defaultStart);
        $endDate = (string) $request->query('end_date', $defaultEnd);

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
}