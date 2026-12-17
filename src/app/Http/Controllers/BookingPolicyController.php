<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * C8.1a: the property's named booking policies (owner only). One of them is the default; bookings
 * keep a copy of the terms they were made with, so editing a policy only affects new bookings.
 */
class BookingPolicyController extends Controller
{
    /** Every policy of the property for the settings page, the default first, then by name. */
    public static function settingsData(Property $property): array
    {
        return BookingPolicy::query()
            ->where('property_id', $property->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (BookingPolicy $policy): array => ['id' => $policy->id, 'is_default' => (bool) $policy->is_default]
                + $policy->only(BookingPolicy::PUBLIC_FIELDS))
            ->all();
    }

    /**
     * Validated terms of a policy form, shared with the older single-policy form.
     *
     * @return array<string, mixed>
     */
    public static function termsFrom(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'free_cancellation_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'cancellation_penalty_type' => ['required', Rule::in(BookingPolicy::PENALTY_TYPES)],
            'cancellation_penalty_percent' => ['nullable', 'required_if:cancellation_penalty_type,percent', 'integer', 'min:1', 'max:100'],
            'no_show_penalty_type' => ['required', Rule::in(BookingPolicy::PENALTY_TYPES)],
            'no_show_penalty_percent' => ['nullable', 'required_if:no_show_penalty_type,percent', 'integer', 'min:1', 'max:100'],
            'deposit_type' => ['nullable', Rule::in(BookingPolicy::DEPOSIT_TYPES)],
            'deposit_percent' => ['nullable', 'required_if:deposit_type,percent', 'integer', 'min:1', 'max:100'],
        ]);
        $depositType = $data['deposit_type'] ?? 'full_stay';

        return [
            'name' => trim($data['name']),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'free_cancellation_days' => isset($data['free_cancellation_days']) ? (int) $data['free_cancellation_days'] : null,
            'cancellation_penalty_type' => $data['cancellation_penalty_type'],
            'cancellation_penalty_percent' => $data['cancellation_penalty_type'] === 'percent' ? (int) $data['cancellation_penalty_percent'] : null,
            'no_show_penalty_type' => $data['no_show_penalty_type'],
            'no_show_penalty_percent' => $data['no_show_penalty_type'] === 'percent' ? (int) $data['no_show_penalty_percent'] : null,
            'deposit_type' => $depositType,
            'deposit_percent' => $depositType === 'percent' ? (int) $data['deposit_percent'] : null,
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $terms = self::termsFrom($request);

        $policy = DB::transaction(function () use ($property, $terms): BookingPolicy {
            $this->ensureUniqueName($property, $terms['name']);
            $hasDefault = BookingPolicy::query()->where('property_id', $property->id)->where('is_default', true)->lockForUpdate()->exists();

            return BookingPolicy::create($terms + [
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'is_default' => ! $hasDefault,
            ]);
        });

        $this->audit($request, $policy, 'settings.booking_policy_created', ['name' => $policy->name]);

        return back()->with('success', "Kebijakan {$policy->name} ditambahkan.");
    }

    public function update(Request $request, int $policy): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->find($property, $policy);
        $terms = self::termsFrom($request);
        $this->ensureUniqueName($property, $terms['name'], $model->id);

        $model->fill($terms)->save();
        $this->audit($request, $model, 'settings.booking_policy_updated', [
            'changed' => array_values(array_diff(array_keys($model->getChanges()), ['updated_at', 'created_at'])),
        ]);

        return back()->with('success', "Kebijakan {$model->name} disimpan. Berlaku untuk booking baru.");
    }

    public function makeDefault(Request $request, int $policy): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->find($property, $policy);

        DB::transaction(function () use ($property, $model): void {
            BookingPolicy::query()->where('property_id', $property->id)->lockForUpdate()->get();
            BookingPolicy::query()->where('property_id', $property->id)->where('id', '!=', $model->id)->update(['is_default' => false]);
            $model->forceFill(['is_default' => true])->save();
        });

        $this->audit($request, $model, 'settings.booking_policy_default_changed', ['name' => $model->name]);

        return back()->with('success', "{$model->name} sekarang kebijakan default untuk booking baru.");
    }

    private function find(Property $property, int $id): BookingPolicy
    {
        return BookingPolicy::query()->where('property_id', $property->id)->findOrFail($id);
    }

    private function ensureUniqueName(Property $property, string $name, ?int $ignoreId = null): void
    {
        $taken = BookingPolicy::query()
            ->where('property_id', $property->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Nama kebijakan ini sudah dipakai di properti ini.']);
        }
    }

    /** @param array<string, mixed> $metadata */
    private function audit(Request $request, BookingPolicy $policy, string $action, array $metadata): void
    {
        AuditLog::create([
            'tenant_id' => $policy->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => $action,
            'auditable_type' => BookingPolicy::class,
            'auditable_id' => $policy->id,
            'metadata' => $metadata,
        ]);
    }
}
