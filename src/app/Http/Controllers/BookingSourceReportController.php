<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Finance\BookingSourceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** C7.3b: production per booking source and per market segment (report access), with CSV export. */
class BookingSourceReportController extends Controller
{
    /** Longest range one request may cover, in days. */
    private const MAX_DAYS = 366;

    public function index(Request $request, BookingSourceService $sources): Response
    {
        $property = Property::activeOrFail();
        [$from, $to, $businessDate] = $this->range($request, $property);

        return Inertia::render('Reports/Sources', [
            'report' => $sources->forRange($property, $from, $to),
            'business_date' => $businessDate->toDateString(),
        ]);
    }

    public function export(Request $request, BookingSourceService $sources): StreamedResponse
    {
        $property = Property::activeOrFail();
        [$from, $to] = $this->range($request, $property);
        $report = $sources->forRange($property, $from, $to);
        // ?by=segment exports the market segment split instead of the booking sources.
        $bySegment = $request->query('by') === 'segment';
        $filename = ($bySegment ? 'segments' : 'sources') . "-{$property->code}-{$report['from']}-to-{$report['to']}.csv";

        return response()->streamDownload(function () use ($report, $bySegment): void {
            $out = fopen('php://output', 'w');
            $currency = $report['currency_code'];
            $figures = ['Stays', 'Room nights', "Room revenue ({$currency})", "ADR ({$currency})", 'Share of nights (%)',
                'Average lead time (days)', 'Average length of stay (nights)', 'Cancelled arrivals', 'No-shows'];
            fputcsv($out, $bySegment ? ['Segment', 'Segment name', ...$figures] : ['Source', ...$figures]);

            $rows = $bySegment
                ? [...array_map(fn (array $row): array => ['label' => $row['segment'] ?? '(none)', 'name' => $row['segment_name'] ?? ''] + $row, $report['segments']),
                    ['label' => 'TOTAL', 'name' => ''] + $report['totals']]
                : [...array_map(fn (array $row): array => ['label' => $row['source']] + $row, $report['sources']), ['label' => 'TOTAL'] + $report['totals']];
            foreach ($rows as $row) {
                fputcsv($out, [$row['label'], ...($bySegment ? [$row['name']] : []), $row['reservations'], $row['room_nights'], $row['room_revenue_minor'],
                    $row['adr_minor'], $row['share_pct'], $row['avg_lead_days'], $row['avg_length_of_stay'], $row['cancelled'], $row['no_show']]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The requested nights, by default the month of the business date. Past and future nights are
     * both allowed: the report reads what was sold, not what was posted.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable}
     */
    private function range(Request $request, Property $property): array
    {
        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'])->startOfDay() : $businessDate->startOfMonth();
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->startOfDay() : $from->endOfMonth()->startOfDay();

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => __('validation.before_or_equal', ['attribute' => 'from', 'date' => $to->toDateString()])]);
        }
        if ((int) $from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('errors.report_range_max', ['days' => self::MAX_DAYS])]);
        }

        return [$from, $to, $businessDate];
    }
}
