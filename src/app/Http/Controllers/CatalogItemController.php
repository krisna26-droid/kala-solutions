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
    private const AUDITED = ['name', 'category', 'price_minor', 'apply_taxes', 'sold_online', 'online_pricing', 'description'];

    public function index(): Response
    {
        $property = Property::activeOrFail();

        return Inertia::render('Items/Index', [
            'currencyCode' => $property->currency_code ?? 'IDR',
            'categories' => CatalogItem::CATEGORIES,
            'onlinePricings' => CatalogItem::ONLINE_PRICINGS,
            'items' => CatalogItem::query()
                ->where('property_id', $property->id)
                ->orderByDesc('is_active')
                ->orderBy('category')
                ->orderBy('code')
                ->get()
                ->map(fn (CatalogItem $item): array => [
                    'id' => $item->id,
                    'code' => $item->code,
                    'name' => $item->name,
                    'category' => $item->category,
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

        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9_\-]+$/', Rule::unique('catalog_items', 'code')->where('property_id', $property->id)],
        ] + $this->fieldRules(), [
            'code.unique' => 'Kode item ini sudah dipakai di properti ini.',
            'code.regex' => 'Kode hanya boleh huruf, angka, garis bawah, dan tanda minus.',
        ]);

        $item = CatalogItem::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $data['code'],
            'name' => trim($data['name']),
            'category' => $data['category'],
            'price_minor' => (int) $data['price_minor'],
            'apply_taxes' => (bool) ($data['apply_taxes'] ?? true),
            'is_active' => true,
            'sold_online' => (bool) ($data['sold_online'] ?? false),
            'online_pricing' => $data['online_pricing'] ?? 'per_stay',
            'description' => self::description($data['description'] ?? null),
        ]);

        $this->audit($property, 'catalog_item.created', $item, [], $item->only(self::AUDITED));

        return back()->with('success', "Item {$item->code} ditambahkan ke katalog.");
    }

    /**
     * Name, category, price, tax flag and how it is sold online can change; the code cannot. Past
     * folio lines keep their price. Online fields left out of the request stay as they are.
     */
    public function update(int $item, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = CatalogItem::query()->where('property_id', $property->id)->findOrFail($item);
        $data = $request->validate($this->fieldRules());

        $before = $model->only(self::AUDITED);
        $changes = [
            'name' => trim($data['name']),
            'category' => $data['category'],
            'price_minor' => (int) $data['price_minor'],
            'apply_taxes' => (bool) ($data['apply_taxes'] ?? $model->apply_taxes),
        ];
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

        return back()->with('success', "Item {$model->code} diperbarui.");
    }

    public function toggle(int $item): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = CatalogItem::query()->where('property_id', $property->id)->findOrFail($item);
        $active = ! $model->is_active;
        $model->update(['is_active' => $active]);

        $this->audit($property, $active ? 'catalog_item.activated' : 'catalog_item.deactivated', $model, ['is_active' => ! $active], ['is_active' => $active]);

        return back()->with('success', $active ? "Item {$model->code} dijual lagi." : "Item {$model->code} tidak dijual lagi.");
    }

    /** @return array<string, list<mixed>> */
    private function fieldRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'category' => ['required', Rule::in(CatalogItem::CATEGORIES)],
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
