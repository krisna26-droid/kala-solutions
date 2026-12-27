<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** C4.1: the property's item catalog, kept by staff who manage rates (owner, manager, finance). */
class CatalogItemController extends Controller
{
    /** Fields recorded before and after in the audit log. */
    private const AUDITED = ['name', 'category', 'group_name', 'sku', 'price_minor', 'apply_taxes', 'sold_online', 'online_pricing', 'description'];

    public function index(): Response
    {
        $property = Property::activeOrFail();

        $items = CatalogItem::query()
            ->where('property_id', $property->id)
            ->orderByDesc('is_active')
            ->orderBy('group_name')
            ->orderBy('category')
            ->orderBy('code')
            ->get();

        return Inertia::render('Items/Index', [
            'currencyCode' => $property->currency_code ?? 'IDR',
            'categories' => CatalogItem::CATEGORIES,
            // The hotel's own groups, offered when adding or editing an item.
            'groups' => $items->pluck('group_name')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'onlinePricings' => CatalogItem::ONLINE_PRICINGS,
            'items' => $items
                ->map(fn (CatalogItem $item): array => [
                    'id' => $item->id,
                    'code' => $item->code,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'category' => $item->category,
                    'group_name' => $item->group_name,
                    'price_minor' => (int) $item->price_minor,
                    'apply_taxes' => (bool) $item->apply_taxes,
                    'is_active' => (bool) $item->is_active,
                    'sold_online' => (bool) $item->sold_online,
                    'online_pricing' => $item->online_pricing,
                    'description' => $item->description,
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
        self::normalise($request);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9_\-]+$/', Rule::unique('catalog_items', 'code')->where('property_id', $property->id)],
        ] + $this->fieldRules($property), [
            'code.unique' => __('errors.item_code_taken'),
            'code.regex' => __('errors.code_characters'),
            'sku.unique' => __('errors.item_sku_taken'),
        ]);

        $item = CatalogItem::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $data['code'],
            'sku' => $data['sku'] ?? null,
            'name' => trim($data['name']),
            'category' => $data['category'],
            'group_name' => $data['group_name'] ?? null,
            'price_minor' => (int) $data['price_minor'],
            'apply_taxes' => (bool) ($data['apply_taxes'] ?? true),
            'is_active' => true,
            'sold_online' => (bool) ($data['sold_online'] ?? false),
            'online_pricing' => $data['online_pricing'] ?? 'per_stay',
            'description' => self::description($data['description'] ?? null),
        ]);

        $this->audit($property, 'catalog_item.created', $item, [], $item->only(self::AUDITED));

        return back()->with('success', __('flash.catalog_item_added', ['code' => $item->code]));
    }

    /**
     * Name, category, price, tax flag and how it is sold online can change; the code cannot. Past
     * folio lines keep their price. Online fields left out of the request stay as they are.
     */
    public function update(int $item, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = CatalogItem::query()->where('property_id', $property->id)->findOrFail($item);
        self::normalise($request);
        $data = $request->validate($this->fieldRules($property, $model->id), ['sku.unique' => __('errors.item_sku_taken')]);

        $before = $model->only(self::AUDITED);
        $changes = [
            'name' => trim($data['name']),
            'category' => $data['category'],
            'price_minor' => (int) $data['price_minor'],
            'apply_taxes' => (bool) ($data['apply_taxes'] ?? $model->apply_taxes),
        ];
        foreach (['group_name', 'sku'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
            }
        }
        if (array_key_exists('sold_online', $data)) {
            $changes['sold_online'] = (bool) $data['sold_online'];
        }
        if (array_key_exists('online_pricing', $data)) {
            $changes['online_pricing'] = $data['online_pricing'];
        }
        if (array_key_exists('description', $data)) {
            $changes['description'] = self::description($data['description']);
        }
        $model->update($changes);

        $this->audit($property, 'catalog_item.updated', $model, $before, $model->only(self::AUDITED));

        return back()->with('success', __('flash.item_updated', ['code' => $model->code]));
    }

    public function toggle(int $item): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = CatalogItem::query()->where('property_id', $property->id)->findOrFail($item);
        $active = ! $model->is_active;
        $model->update(['is_active' => $active]);

        $this->audit($property, $active ? 'catalog_item.activated' : 'catalog_item.deactivated', $model, ['is_active' => ! $active], ['is_active' => $active]);

        return back()->with('success', __($active ? 'flash.item_activated' : 'flash.item_deactivated', ['code' => $model->code]));
    }

    /** Group and SKU are trimmed, a SKU is upper case, and a blank one means none. */
    private static function normalise(Request $request): void
    {
        foreach (['group_name', 'sku'] as $field) {
            if (! $request->has($field)) {
                continue;
            }
            $value = is_string($request->input($field)) ? trim($request->input($field)) : '';
            $request->merge([$field => $value === '' ? null : ($field === 'sku' ? strtoupper($value) : $value)]);
        }
    }

    /** @return array<string, list<mixed>> */
    private function fieldRules(Property $property, ?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'category' => ['required', Rule::in(CatalogItem::CATEGORIES)],
            'group_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:40',
                Rule::unique('catalog_items', 'sku')->where('property_id', $property->id)->ignore($ignoreId)],
            'price_minor' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'apply_taxes' => ['sometimes', 'boolean'],
            'sold_online' => ['sometimes', 'boolean'],
            'online_pricing' => ['sometimes', Rule::in(CatalogItem::ONLINE_PRICINGS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }

    /** What the guest reads on the booking engine; blank means none. */
    private static function description(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Property $property, string $action, CatalogItem $item, array $before, array $after): void
    {
        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => $action,
            'auditable_type' => CatalogItem::class,
            'auditable_id' => $item->id,
            'metadata' => ['code' => $item->code, 'before' => $before, 'after' => $after],
        ]);
    }
}
