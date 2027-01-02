<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Booking\RoomAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rooms still for sale per room type and night. The tape chart shows which guest is in which
 * room; this answers how much is left to sell (see RoomAvailability).
 */
class CalendarController extends Controller
{
    private const SPANS = [7, 14, 30];

    private const DEFAULT_SPAN = 14;

    public function index(Request $request, RoomAvailability $availability): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', RoomAvailability::dateOr($request->query('start'), $businessDate));
        $span = in_array((int) $request->query('days'), self::SPANS, true) ? (int) $request->query('days') : self::DEFAULT_SPAN;

        $dates = [];
        $days = [];
        for ($i = 0; $i < $span; $i++) {
            $day = $start->addDays($i);
            $dates[] = $day->toDateString();
            $days[] = ['date' => $day->toDateString(), 'weekday' => $day->dayOfWeekIso];
        }

        $grid = $availability->grid($property, $dates);

        return Inertia::render('Calendar/Index', [
            'days' => $days,
            'types' => $grid['types'],
            'totals' => $grid['totals'],
            'startDate' => $start->toDateString(),
            'businessDate' => $businessDate,
            'span' => $span,
            'spans' => self::SPANS,
        ]);
    }
}
