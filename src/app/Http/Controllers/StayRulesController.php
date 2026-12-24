<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The owner's stay rules: check-in and check-out times, late check-out, children, pets and house rules. */
class StayRulesController extends Controller
{
    private const TIME = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';

    /** @return array<string, mixed> */
    public static function settingsData(Property $property): array
    {
        return $property->stayRules();
    }

    public function update(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $request->merge(['house_rules' => trim((string) $request->input('house_rules', '')) ?: null]);

        $data = $request->validate([
            'check_in_time' => ['required', 'string', self::TIME],
            'check_out_time' => ['required', 'string', self::TIME],
            'late_check_out_until' => ['nullable', 'string', self::TIME, function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                // Both are "HH:MM", so comparing the strings compares the times.
                if (is_string($value) && $value <= (string) $request->input('check_out_time')) {
                    $fail(__('errors.late_check_out_after_check_out'));
                }
            }],
            'late_check_out_fee_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'children_allowed' => ['required', 'boolean'],
            'pets_allowed' => ['required', 'boolean'],
            'house_rules' => ['nullable', 'string', 'max:2000'],
        ]);

        $before = $property->stayRules();
        $property->fill([
            'check_in_time' => $data['check_in_time'],
            'check_out_time' => $data['check_out_time'],
            'late_check_out_until' => $data['late_check_out_until'] ?? null,
            'late_check_out_fee_minor' => isset($data['late_check_out_fee_minor']) ? (int) $data['late_check_out_fee_minor'] : null,
            'children_allowed' => (bool) $data['children_allowed'],
            'pets_allowed' => (bool) $data['pets_allowed'],
            'house_rules' => $data['house_rules'] ?? null,
        ]);
        $after = $property->stayRules();
        $fields = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($fields !== []) {
            $property->save();
            AuditLog::create([
                'tenant_id' => $property->tenant_id,
                'actor_id' => $request->user()->id,
                'action' => 'property.stay_rules_updated',
                'auditable_type' => Property::class,
                'auditable_id' => $property->id,
                'metadata' => ['fields' => $fields],
            ]);
        }

        return back()->with('success', __('flash.stay_rules_saved'));
    }
}
