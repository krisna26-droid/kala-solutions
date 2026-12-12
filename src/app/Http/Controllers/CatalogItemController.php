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
    public function index(): Response
    {
        $property = Property::activeOrFail();

        return Inertia::render('Items/Index', [
            'currencyCode' => $property->currency_code ?? 'IDR',
            'categories' => CatalogItem::CATEGORIES,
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
        ]);

        $this->audit($property, 'catalog_item.created', $item, [], $item->only(['name', 'category', 'price_minor', 'apply_taxes']));

        return back()->with('success', "Item {$item->code} ditambahkan ke katalog.");
    }

    /** Name, category, price and tax flag can change; the code cannot. Past folio lines keep their price. */
    public function update(int $item, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = CatalogItem::query()->where('property_id', $property->id)->findOrFail($item);
        $data = $request->validate($this->fieldRules());

        $fields = ['name', 'category', 'price_minor', 'apply_taxes'];
        $before = $model->only($fields);
        $model->update([
            'name' => trim($data['name']),
            'category' => $data['category'],
            'price_minor' => (int) $data['price_minor'],
            'apply_taxes' => (bool) ($data['apply_taxes'] ?? $model->apply_taxes),
        ]);

        $this->audit($property, 'catalog_item.updated', $model, $before, $model->only($fields));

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
        ];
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
