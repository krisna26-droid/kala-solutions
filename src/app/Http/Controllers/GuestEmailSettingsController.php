<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The owner switches the before-arrival and after-stay notes on or off and writes their message. */
class GuestEmailSettingsController extends Controller
{
    /** @return array<string, mixed> */
    public static function settingsData(Property $property): array
    {
        return $property->guestEmailSettings();
    }

    public function update(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $request->merge([
            'pre_arrival_message' => trim((string) $request->input('pre_arrival_message', '')) ?: null,
            'post_stay_message' => trim((string) $request->input('post_stay_message', '')) ?: null,
        ]);

        $data = $request->validate([
            'pre_arrival_email_enabled' => ['required', 'boolean'],
            'pre_arrival_days' => ['required', 'integer', 'min:1', 'max:14'],
            'pre_arrival_message' => ['nullable', 'string', 'max:2000'],
            'post_stay_email_enabled' => ['required', 'boolean'],
            'post_stay_message' => ['nullable', 'string', 'max:2000'],
        ]);

        $before = $property->guestEmailSettings();
        $property->fill([
            'pre_arrival_email_enabled' => (bool) $data['pre_arrival_email_enabled'],
            'pre_arrival_days' => (int) $data['pre_arrival_days'],
            'pre_arrival_message' => $data['pre_arrival_message'] ?? null,
            'post_stay_email_enabled' => (bool) $data['post_stay_email_enabled'],
            'post_stay_message' => $data['post_stay_message'] ?? null,
        ]);
        $after = $property->guestEmailSettings();
        $fields = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($fields !== []) {
            $property->save();
            AuditLog::create([
                'tenant_id' => $property->tenant_id,
                'actor_id' => $request->user()->id,
                'action' => 'property.guest_emails_updated',
                'auditable_type' => Property::class,
                'auditable_id' => $property->id,
                'metadata' => ['fields' => $fields],
            ]);
        }

        return back()->with('success', __('flash.guest_email_settings_saved'));
    }
}
