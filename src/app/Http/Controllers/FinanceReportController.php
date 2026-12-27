<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\NetRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** C7.2: finance report by business date (finance access), with its payments one by one and CSV exports. */
class FinanceReportController extends Controller
{
    /** Longest range one request may cover, in days. */
    private const MAX_DAYS = 92;

    public function index(Request $request, FinanceReportService $reports): Response
    {
        $property = Property::activeOrFail();
        [$from, $to, $businessDate] = $this->range($request, $property);
        $method = $this->method($request);

        return Inertia::render('Reports/Finance', [
            'report' => $reports->forRange($property, $from, $to),
            'transactions' => $reports->transactions($property, $from, $to, $method),
            'method' => $method,
            'business_date' => $businessDate->toDateString(),
        ]);
    }

    public function export(Request $request, FinanceReportService $reports): StreamedResponse
    {
        $property = Property::activeOrFail();
        [$from, $to] = $this->range($request, $property);
        $report = $reports->forRange($property, $from, $to);
        $filename = "finance-{$property->code}-{$report['from']}-to-{$report['to']}.csv";

        return response()->streamDownload(function () use ($report): void {
            $out = fopen('php://output', 'w');
            $currency = $report['currency_code'];
            fputcsv($out, [
                'Date',
                "Room ({$currency})", "Add-on ({$currency})", "Discount ({$currency})",
                "Service charge ({$currency})", "Tax ({$currency})", "Revenue total ({$currency})", "Taxable base ({$currency})",
                "Received cash ({$currency})", "Received EDC ({$currency})", "Received online ({$currency})",
                "Received transfer ({$currency})", "Received via OTA ({$currency})",
                "Refund cash ({$currency})", "Refund EDC ({$currency})", "Refund online ({$currency})", "Refund transfer ({$currency})",
                "Net money in ({$currency})", "Written off ({$currency})",
            ]);
            foreach ($report['days'] as $day) {
                fputcsv($out, $this->csvRow($day['date'], $day));
            }
            fputcsv($out, $this->csvRow('TOTAL', $report['totals']));
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportPayments(Request $request, FinanceReportService $reports): StreamedResponse
    {
        $property = Property::activeOrFail();
        [$from, $to] = $this->range($request, $property);
        $rows = $reports->transactions($property, $from, $to, $this->method($request));
        $currency = $property->currency_code;
        $filename = "payments-{$property->code}-{$from->toDateString()}-to-{$to->toDateString()}.csv";

        return response()->streamDownload(function () use ($rows, $currency): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Business date', 'Posted at', 'Method', 'Kind', "Amount ({$currency})", 'Folio', 'Reservation', 'Guest', 'Posted by', 'Description']);
            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['business_date'], $row['posted_at'], $row['method'], $row['kind'], $row['amount_minor'],
                    $row['folio_number'], $row['confirmation_code'], $row['guest_name'] ?? $row['house_account'], $row['posted_by'], $row['description'],
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function method(Request $request): ?string
    {
        $data = $request->validate(['method' => ['nullable', 'in:' . implode(',', NetRevenue::METHODS)]]);

        return $data['method'] ?? null;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string|int>
     */
    private function csvRow(string $label, array $row): array
    {
        return [
            $label,
            $row['revenue']['room'], $row['revenue']['addon'], $row['revenue']['discount'],
            $row['revenue']['service_charge'], $row['revenue']['tax'], $row['revenue']['total'], $row['taxable_base'],
            $row['received']['cash'], $row['received']['edc'], $row['received']['online'],
            $row['received']['transfer'], $row['received']['ota'],
            $row['refunds']['cash'], $row['refunds']['edc'], $row['refunds']['online'], $row['refunds']['transfer'],
            $row['payments']['total'],
            $row['write_offs'],
        ];
    }

    /**
     * The requested range, by default month to date up to the day the night audit last closed.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable}
     */
    private function range(Request $request, Property $property): array
    {
        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:' . $businessDate->toDateString()],
        ]);

        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->startOfDay() : $businessDate->subDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'])->startOfDay() : $to->startOfMonth();

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => __('validation.before_or_equal', ['attribute' => 'from', 'date' => $to->toDateString()])]);
        }
        if ((int) $from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('errors.report_range_max', ['days' => self::MAX_DAYS])]);
        }

        return [$from, $to, $businessDate];
    }
}
