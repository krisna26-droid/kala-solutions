<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\RatePlan;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** C8.2a: promo codes of the booking engine, kept by staff who manage rates (owner, manager, finance). */
class PromoCodeController extends Controller
{
    private const FIELDS = ['name', 'discount_type', 'discount_value', 'bookable_from', 'bookable_until',
        'stay_from', 'stay_until', 'min_nights', 'max_uses', 'rate_plan_ids'];

    public function index(): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();

        return Inertia::render('Promotions/Index', [
            'currencyCode' => $property->currency_code ?? 'IDR',
            'businessDate' => $businessDate->toDateString(),
            'ratePlans' => RatePlan::query()->where('property_id', $property->id)->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active'])
                ->map(fn (RatePlan $plan): array => ['id' => $plan->id, 'code' => $plan->code, 'name' => $plan->name, 'is_active' => (bool) $plan->is_active])
                ->values(),
            'promotions' => PromoCode::query()->where('property_id', $property->id)->orderBy('code')->get()
                ->map(fn (PromoCode $promo): array => [
                    'id' => $promo->id,
                    'code' => $promo->code,
                    'name' => $promo->name,
                    'discount_type' => $promo->discount_type,
                    'discount_value' => (int) $promo->discount_value,
                    'bookable_from' => $promo->bookable_from?->toDateString(),
                    'bookable_until' => $promo->bookable_until?->toDateString(),
                    'stay_from' => $promo->stay_from?->toDateString(),
                    'stay_until' => $promo->stay_until?->toDateString(),
                    'min_nights' => $promo->min_nights,
                    'max_uses' => $promo->max_uses,
                    'times_used' => (int) $promo->times_used,
                    'rate_plan_ids' => array_map('intval', $promo->rate_plan_ids ?? []),
                    'is_active' => (bool) $promo->is_active,
                    'status' => $promo->statusOn($businessDate),
                ])
                ->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9_\-]+$/', Rule::unique('promo_codes', 'code')->where('property_id', $property->id)],
        ] + $this->rules($request, $property), $this->messages());

        $promo = PromoCode::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $data['code'],
            'is_active' => true,
        ] + $this->attributes($data));

        $this->audit($property, 'promo_code.created', $promo, [], $promo->only(self::FIELDS));

        return back()->with('success', "Kode promo {$promo->code} dibuat.");
    }

    /** Everything but the code can change; uses already counted stay. */
    public function update(Request $request, int $promo): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = PromoCode::query()->where('property_id', $property->id)->findOrFail($promo);
        $data = $request->validate($this->rules($request, $property), $this->messages());

        $before = $model->only(self::FIELDS);
        $model->update($this->attributes($data));
        $this->audit($property, 'promo_code.updated', $model, $before, $model->only(self::FIELDS));

        return back()->with('success', "Kode promo {$model->code} diperbarui.");
    }

    public function toggle(int $promo): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = PromoCode::query()->where('property_id', $property->id)->findOrFail($promo);
        $active = ! $model->is_active;
        $model->update(['is_active' => $active]);

        $this->audit($property, $active ? 'promo_code.activated' : 'promo_code.deactivated', $model, ['is_active' => ! $active], ['is_active' => $active]);

        return back()->with('success', $active ? "Kode promo {$model->code} aktif lagi." : "Kode promo {$model->code} dinonaktifkan.");
    }

    /** @return array<string, list<mixed>> */
    private function rules(Request $request, Property $property): array
    {
        $percent = $request->input('discount_type') === 'percent';

        return [
            'name' => ['required', 'string', 'max:100'],
            'discount_type' => ['required', Rule::in(PromoCode::TYPES)],
            'discount_value' => ['required', 'integer', 'min:1', $percent ? 'max:100' : 'max:1000000000000'],
            'bookable_from' => ['nullable', 'date_format:Y-m-d'],
            'bookable_until' => array_merge(['nullable', 'date_format:Y-m-d'], $request->filled('bookable_from') ? ['after_or_equal:bookable_from'] : []),
            'stay_from' => ['nullable', 'date_format:Y-m-d'],
            'stay_until' => array_merge(['nullable', 'date_format:Y-m-d'], $request->filled('stay_from') ? ['after_or_equal:stay_from'] : []),
            'min_nights' => ['nullable', 'integer', 'min:1', 'max:365'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'rate_plan_ids' => ['nullable', 'array', 'max:100'],
            'rate_plan_ids.*' => ['integer', 'distinct', Rule::exists('rate_plans', 'id')->where('property_id', $property->id)],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'code.unique' => 'Kode promo ini sudah dipakai di properti ini.',
            'code.regex' => 'Kode hanya boleh huruf, angka, garis bawah, dan tanda minus.',
            'rate_plan_ids.*.exists' => 'Rate plan ini bukan milik properti ini.',
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $plans = array_values(array_unique(array_map('intval', $data['rate_plan_ids'] ?? [])));
        sort($plans);

        return [
            'name' => trim($data['name']),
            'discount_type' => $data['discount_type'],
            'discount_value' => (int) $data['discount_value'],
            'bookable_from' => $data['bookable_from'] ?? null,
            'bookable_until' => $data['bookable_until'] ?? null,
            'stay_from' => $data['stay_from'] ?? null,
            'stay_until' => $data['stay_until'] ?? null,
            'min_nights' => isset($data['min_nights']) ? (int) $data['min_nights'] : null,
            'max_uses' => isset($data['max_uses']) ? (int) $data['max_uses'] : null,
            'rate_plan_ids' => $plans === [] ? null : $plans,
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function audit(Property $property, string $action, PromoCode $promo, array $before, array $after): void
    {
        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => $action,
            'auditable_type' => PromoCode::class,
            'auditable_id' => $promo->id,
            'metadata' => ['code' => $promo->code, 'before' => $before, 'after' => $after],
        ]);
    }
}
