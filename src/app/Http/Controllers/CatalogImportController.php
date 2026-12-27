<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Property;
use App\Services\Imports\CatalogItemImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Importing the catalog from a CSV (staff who manage rates): upload, see what each row will do and
 * pick a tax category per group, then import the same file. Nothing is kept between the two steps.
 */
class CatalogImportController extends Controller
{
    public function __construct(private readonly CatalogItemImport $import) {}

    public function index(): Response
    {
        return $this->page(null);
    }

    public function preview(Request $request): Response
    {
        $property = Property::activeOrFail();
        $plans = $this->plansFrom($request, $property);

        return $this->page([
            'counts' => self::counts($plans),
            'groups' => $this->import->groups($plans),
            'rows' => $plans,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $plans = $this->plansFrom($request, $property);
        $categories = array_map('strval', (array) $request->input('group_categories', []));
        $created = $this->import->run($property, $plans, $categories);
        $counts = self::counts($plans);

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => 'property.catalog_imported',
            'auditable_type' => Property::class,
            'auditable_id' => $property->id,
            'metadata' => [
                'file' => mb_substr((string) $request->file('file')?->getClientOriginalName(), 0, 120),
                'imported' => $created,
                'skipped' => $counts['skip'],
                'failed' => $counts['error'],
            ],
        ]);

        return redirect('/items')->with('success', __('flash.items_imported', ['count' => $created]));
    }

    /** @return list<array<string, mixed>> */
    private function plansFrom(Request $request, Property $property): array
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
            'group_categories' => ['nullable', 'array'],
            'group_categories.*' => ['string', Rule::in(CatalogItem::CATEGORIES)],
        ]);
        $file = $this->import->read($request->file('file')->getRealPath());

        return $this->import->plan($property, $file['rows'], $this->import->mapping($file['headers']));
    }

    /** @param array<string, mixed>|null $preview */
    private function page(?array $preview): Response
    {
        return Inertia::render('Items/Import', [
            'preview' => $preview,
            'categories' => CatalogItem::CATEGORIES,
            'maxRows' => CatalogItemImport::MAX_ROWS,
            'currencyCode' => Property::activeOrFail()->currency_code ?? 'IDR',
        ]);
    }

    /**
     * @param list<array<string, mixed>> $plans
     * @return array{import: int, skip: int, error: int}
     */
    private static function counts(array $plans): array
    {
        $counts = ['import' => 0, 'skip' => 0, 'error' => 0];
        foreach ($plans as $plan) {
            $counts[$plan['action']]++;
        }

        return $counts;
    }
}
