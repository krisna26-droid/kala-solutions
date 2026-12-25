<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\TaxRule;
use App\Services\Finance\TaxCalculatorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Taxes and service charges of the active property (Settings). Rules are never deleted, only
 * switched off, and their code is fixed once created because night audit postings are keyed by it.
 * Changes apply to charges posted from now on; folio entries already posted stay as they are.
 */
class TaxRuleController extends Controller
{
    /** Amount the Settings page uses to show what the current rules do to a charge. */
    public const EXAMPLE_BASE_MINOR = 1_000_000;

    /** @return array<string, mixed> Settings page props. */
    public static function settingsData(Property $property, TaxCalculatorService $calculator): array
    {
        $rules = TaxRule::query()
            ->where('property_id', $property->id)
            ->orderBy('calculation_order')
            ->orderBy('id')
            ->get();

        // The example is a room night of a booking from no excluded source.
        $example = $calculator->calculate(self::EXAMPLE_BASE_MINOR, $rules
            ->filter(fn (TaxRule $rule): bool => $rule->is_active && $rule->appliesTo(TaxRule::CATEGORY_ROOM))
            ->values());

        return [
            'prices_include_tax' => (bool) $property->prices_include_tax,
            'rules' => $rules->map(fn (TaxRule $rule): array => [
                'id' => $rule->id,
                'code' => $rule->code,
                'name' => $rule->name,
                'kind' => $rule->entryType(),
                'rate_percent' => $rule->ratePercent(),
                'calculation_order' => $rule->calculation_order,
                'is_compound' => (bool) $rule->is_compound,
                'is_active' => (bool) $rule->is_active,
                'applies_to' => $rule->applies_to,
                'excluded_sources' => $rule->excluded_sources,
            ])->values()->all(),
            'categories' => TaxRule::categories(),
            'sources' => TaxRule::sources(),
            'example' => [
                'base_minor' => self::EXAMPLE_BASE_MINOR,
                'net_minor' => $example['net_minor'],
                'total_minor' => $example['total_minor'],
                'lines' => $example['lines'],
            ],
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $request->merge(['code' => strtoupper(trim((string) $request->input('code', '')))]);

        $data = $request->validate($this->ruleFields() + [
            'code' => [
                'required', 'string', 'max:24', 'alpha_dash',
                Rule::unique('tax_rules', 'code')->where('property_id', $property->id),
            ],
        ]);

        $rule = TaxRule::create($this->attributes($data) + $this->scope($data) + [
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $data['code'],
            'is_inclusive' => (bool) $property->prices_include_tax,
            'is_active' => true,
        ]);

        $this->audit($request, $property, $rule, 'settings.tax_rule_created');

        return back()->with('success', __('flash.tax_rule_added', ['name' => $rule->name]));
    }

    public function update(Request $request, int $taxRule): RedirectResponse
    {
        $property = Property::activeOrFail();
        $rule = $this->ruleOf($property, $taxRule);

        $data = $request->validate($this->ruleFields());
        // Forms that do not send the scope leave it as it is.
        $rule->fill($this->attributes($data) + $this->scope($data))->save();

        $this->audit($request, $property, $rule, 'settings.tax_rule_updated', ['changed' => array_keys($rule->getChanges())]);

        return back()->with('success', __('flash.tax_rule_updated', ['name' => $rule->name]));
    }

    public function toggle(Request $request, int $taxRule): RedirectResponse
    {
        $property = Property::activeOrFail();
        $rule = $this->ruleOf($property, $taxRule);

        $rule->forceFill(['is_active' => ! $rule->is_active])->save();

        $this->audit($request, $property, $rule, $rule->is_active ? 'settings.tax_rule_activated' : 'settings.tax_rule_deactivated');

        return back()->with('success', __($rule->is_active ? 'flash.tax_rule_activated' : 'flash.tax_rule_deactivated', ['name' => $rule->name]));
    }

    /** Service charge 10% then PB1 10% on top of it: the usual setup for hotels in Bali. */
    public function baliPreset(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $created = DB::transaction(function () use ($property): bool {
            Property::query()->whereKey($property->id)->lockForUpdate()->first();
            if (TaxRule::query()->where('property_id', $property->id)->exists()) {
                return false;
            }

            foreach ([
                ['code' => 'SVC', 'name' => 'Service Charge', 'kind' => TaxRule::KIND_SERVICE_CHARGE, 'calculation_order' => 1, 'is_compound' => false],
                ['code' => 'PB1', 'name' => 'PB1', 'kind' => TaxRule::KIND_TAX, 'calculation_order' => 2, 'is_compound' => true],
            ] as $preset) {
                TaxRule::create($preset + [
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'rate_bps' => 1000,
                    'is_inclusive' => (bool) $property->prices_include_tax,
                    'is_active' => true,
                ]);
            }

            return true;
        });

        if (! $created) {
            return back()->withErrors(['preset' => __('errors.tax_preset_exists')]);
        }

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'settings.tax_rules_preset_applied',
            'auditable_type' => Property::class,
            'auditable_id' => $property->id,
            'metadata' => ['preset' => 'bali'],
        ]);

        return back()->with('success', __('flash.tax_preset_added'));
    }

    /** Nett (prices include tax) or ++ for the whole property; every rule follows it. */
    public function updateMode(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $data = $request->validate(['prices_include_tax' => ['required', 'boolean']]);
        $inclusive = (bool) $data['prices_include_tax'];

        DB::transaction(function () use ($property, $inclusive): void {
            $property->forceFill(['prices_include_tax' => $inclusive])->save();
            TaxRule::query()->where('property_id', $property->id)->update(['is_inclusive' => $inclusive]);
        });

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'settings.tax_mode_updated',
            'auditable_type' => Property::class,
            'auditable_id' => $property->id,
            'metadata' => ['prices_include_tax' => $inclusive],
        ]);

        return back()->with('success', $inclusive
            ? __('flash.tax_mode_nett')
            : __('flash.tax_mode_plus'));
    }

    /** @return array<string, list<mixed>> */
    private function ruleFields(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in(TaxRule::KINDS)],
            'rate_percent' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            'calculation_order' => ['required', 'integer', 'min:1', 'max:20'],
            'is_compound' => ['sometimes', 'boolean'],
            // "everything" (or every kind) means the rule applies to every charge.
            'applies_to' => ['sometimes', 'array', 'min:1'],
            'applies_to.*' => ['string', 'distinct', Rule::in(['everything', ...TaxRule::categories()])],
            'excluded_sources' => ['sometimes', 'nullable', 'array'],
            'excluded_sources.*' => ['string', 'distinct', Rule::in(TaxRule::sources())],
        ];
    }

    /**
     * The scope fields that were sent, stored as null when they cover everything.
     *
     * @return array<string, list<string>|null>
     */
    private function scope(array $data): array
    {
        $scope = [];
        if (array_key_exists('applies_to', $data)) {
            $categories = array_values(array_unique($data['applies_to']));
            $everything = in_array('everything', $categories, true) || array_diff(TaxRule::categories(), $categories) === [];
            // Kept in the order the categories are listed, whatever order the form sent them in.
            $scope['applies_to'] = $everything ? null : array_values(array_intersect(TaxRule::categories(), $categories));
        }
        if (array_key_exists('excluded_sources', $data)) {
            $sources = array_values(array_unique($data['excluded_sources'] ?? []));
            $scope['excluded_sources'] = $sources === [] ? null : array_values(array_intersect(TaxRule::sources(), $sources));
        }

        return $scope;
    }

    /** @return array<string, mixed> */
    private function attributes(array $data): array
    {
        return [
            'name' => trim($data['name']),
            'kind' => $data['kind'],
            'rate_bps' => (int) round(((float) $data['rate_percent']) * 100),
            'calculation_order' => (int) $data['calculation_order'],
            'is_compound' => (bool) ($data['is_compound'] ?? false),
        ];
    }

    private function ruleOf(Property $property, int $id): TaxRule
    {
        return TaxRule::query()->where('property_id', $property->id)->findOrFail($id);
    }

    private function audit(Request $request, Property $property, TaxRule $rule, string $action, array $extra = []): void
    {
        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => $action,
            'auditable_type' => TaxRule::class,
            'auditable_id' => $rule->id,
            'metadata' => ['code' => $rule->code, 'rate_bps' => $rule->rate_bps] + $extra,
        ]);
    }
}
