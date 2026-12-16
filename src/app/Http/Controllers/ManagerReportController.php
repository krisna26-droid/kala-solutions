<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Finance\ManagerReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** C7.1: manager's report for a business date (finance access). */
class ManagerReportController extends Controller
{
    public function index(Request $request, ManagerReportService $reports): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();

        // The day the night audit last closed is the one a manager reads in the morning.
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:' . $businessDate->toDateString()],
        ]);
        $date = isset($data['date']) ? CarbonImmutable::parse($data['date'])->startOfDay() : $businessDate->subDay();

        return Inertia::render('Reports/Manager', [
            'report' => $reports->forDate($property, $date),
            'business_date' => $businessDate->toDateString(),
        ]);
    }
}
