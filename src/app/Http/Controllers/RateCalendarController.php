<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\RatePlan;
use App\Services\Pricing\RateCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** C3.3: rates and restrictions per plan and night, with bulk updates. */
class RateCalendarController extends Controller
{
    private const VIEW_DAYS = [7, 14, 30];

    private const MAX_RANGE_DAYS = 366;

    public function index(Request $request, RateCalendarService $calendar): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date ?? now($property->timezone ?? 'UTC'));

        $start = $businessDate;
        if (is_string($request->query('start')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->query('start')) === 1) {
            try {
                $start = CarbonImmutable::createFromFormat('!Y-m-d', $request->query('start'));
            } catch (\Throwable) {
                $start = $businessDate;
            }
        }
        $days = in_array((int) $request->query('days'), self::VIEW_DAYS, true) ? (int) $request->query('days') : 14;

        $grid = $calendar->grid($property, $start, $days);

        return Inertia::render('Rates/Calendar', [
            'businessDate' => $businessDate->toDateString(),
            'currencyCode' => $property->currency_code ?? 'IDR',
            'start' => $start->toDateString(),
            'days' => $days,
            'viewDays' => self::VIEW_DAYS,
            'dates' => $grid['dates'],
            'roomTypes' => $grid['room_types'],
        ]);
    }

    public function bulk(Request $request, RateCalendarService $calendar): RedirectResponse
    {
        $property = Property::activeOrFail();
        $fields = array_keys(RateCalendarService::DEFAULTS);

        $validator = Validator::make($request->all(), [
            'rate_plan_ids' => ['required', 'array', 'min:1', 'max:100'],
            'rate_plan_ids.*' => ['integer', 'distinct'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'weekdays' => ['required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'changes' => ['required', 'array', 'min:1', 'array:' . implode(',', $fields)],
            'changes.rate_override_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'changes.min_los' => ['nullable', 'integer', 'min:1', 'max:30'],
            'changes.max_los' => ['nullable', 'integer', 'min:1', 'max:90'],
            'changes.closed_to_arrival' => ['boolean'],
            'changes.closed_to_departure' => ['boolean'],
            'changes.stop_sell' => ['boolean'],
        ], [
            'changes.required' => 'Pilih minimal satu hal yang diubah.',
            'changes.array' => 'Ada isian perubahan yang tidak dikenal.',
            'weekdays.required' => 'Pilih minimal satu hari.',
        ]);

        $validator->after(function ($v) use ($request): void {
            $changes = (array) $request->input('changes', []);
            if (isset($changes['min_los'], $changes['max_los']) && (int) $changes['max_los'] < (int) $changes['min_los']) {
                $v->errors()->add('changes.max_los', 'Max LOS tidak boleh di bawah min LOS.');
            }

            $start = $request->input('start_date');
            $end = $request->input('end_date');
            if (is_string($start) && is_string($end) && strtotime($start) !== false && strtotime($end) !== false
                && CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) >= self::MAX_RANGE_DAYS) {
                $v->errors()->add('end_date', 'Rentang tanggal paling panjang ' . self::MAX_RANGE_DAYS . ' hari.');
            }
        });

        $data = $validator->validate();

        $ids = array_map('intval', $data['rate_plan_ids']);
        $plans = RatePlan::query()->where('property_id', $property->id)->whereIn('id', $ids)->orderBy('code')->get();
        if ($plans->count() !== count($ids)) {
            throw ValidationException::withMessages(['rate_plan_ids' => 'Ada rate plan yang tidak ditemukan di properti ini.']);
        }

        // Only the fields that were sent change; booleans arrive as "1"/"0" from forms.
        $changes = [];
        foreach ((array) $request->input('changes', []) as $field => $value) {
            $changes[$field] = match ($field) {
                'closed_to_arrival', 'closed_to_departure', 'stop_sell' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                default => $value === null || $value === '' ? null : (int) $value,
            };
        }

        $cells = $calendar->bulkApply(
            $property,
            $plans,
            $data['start_date'],
            $data['end_date'],
            array_map('intval', $data['weekdays']),
            $changes,
            $request->user()?->id,
        );

        return back()->with('success', "Kalender tarif diperbarui: {$cells} malam-plan berubah.");
    }
}
