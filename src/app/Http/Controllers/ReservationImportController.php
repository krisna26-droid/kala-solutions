<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Services\Imports\CloudbedsReservationImport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Moving from Cloudbeds (owner only): upload the reservations export, see what each row will do,
 * then import the same file. Nothing is kept on the server between the two steps; the browser
 * sends the file again with the choices made on the preview.
 */
class ReservationImportController extends Controller
{
    public function __construct(private readonly CloudbedsReservationImport $import) {}

    public function index(Request $request): Response
    {
        return $this->page(Property::activeOrFail(), null);
    }

    public function preview(Request $request): Response
    {
        $property = Property::activeOrFail();
        $planned = $this->planFrom($request, $property);

        return $this->page($property, [
            'headers' => $planned['headers'],
            'mapping' => $planned['mapping'],
            'room_types' => $planned['room_types'],
            'counts' => self::counts($planned['plans']),
            'rows' => array_map(fn (array $plan): array => array_filter($plan, fn (string $key): bool => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY), $planned['plans']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        // A few thousand bookings take longer than a normal page.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $result = $this->import->run($property, $this->planFrom($request, $property)['plans'], auth()->id());

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => 'property.reservations_imported',
            'auditable_type' => Property::class,
            'auditable_id' => $property->id,
            'metadata' => [
                'file' => mb_substr((string) $request->file('file')?->getClientOriginalName(), 0, 120),
                'imported' => $result['imported'],
                'skipped' => $result['skipped'],
                'failed' => $result['failed'],
            ],
        ]);

        return redirect('/settings/import/reservations')
            ->with('import_result', ['imported' => $result['imported'], 'skipped' => $result['skipped'], 'failed' => $result['failed']])
            ->with('import_problems', array_slice($result['problems'], 0, 200))
            ->with('success', __('flash.reservations_imported', ['count' => $result['imported']]));
    }

    /**
     * @return array{headers: list<string>, mapping: array<string, string|null>, room_types: array<string, int|null>, plans: list<array<string, mixed>>}
     */
    private function planFrom(Request $request, Property $property): array
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
            'date_format' => ['required', Rule::in(CloudbedsReservationImport::DATE_FORMATS)],
            'price_mode' => ['required', Rule::in(CloudbedsReservationImport::PRICE_MODES)],
            'mapping' => ['nullable', 'array'],
            'room_types' => ['nullable', 'array'],
        ]);

        $given = [];
        foreach ((array) ($data['mapping'] ?? []) as $field => $header) {
            if (array_key_exists((string) $field, CloudbedsReservationImport::FIELDS) && (is_string($header) || $header === null)) {
                $given[(string) $field] = $header;
            }
        }
        $roomTypeChoices = array_filter((array) ($data['room_types'] ?? []), fn ($value): bool => is_scalar($value) || $value === null);

        $file = $this->import->read($request->file('file')->getRealPath());
        $mapping = $this->import->mapping($file['headers'], $given);
        $roomTypes = $this->import->roomTypes($property, $file['rows'], $mapping, $roomTypeChoices);
        $plans = $this->import->plan($property, $file['rows'], $mapping, $roomTypes, $data['date_format'], $data['price_mode']);

        return ['headers' => $file['headers'], 'mapping' => $mapping, 'room_types' => $roomTypes, 'plans' => $plans];
    }

    /** @param array<string, mixed>|null $preview */
    private function page(Property $property, ?array $preview): Response
    {
        return Inertia::render('Settings/ImportReservations', [
            'preview' => $preview,
            'businessDate' => CarbonImmutable::parse($property->current_business_date)->toDateString(),
            'roomTypeOptions' => RoomType::query()->where('property_id', $property->id)->where('is_active', true)->orderBy('name')
                ->get(['id', 'name', 'code'])->map(fn (RoomType $type): array => ['id' => $type->id, 'name' => $type->name, 'code' => $type->code])->values(),
            'fields' => array_keys(CloudbedsReservationImport::FIELDS),
            'dateFormats' => CloudbedsReservationImport::DATE_FORMATS,
            'priceModes' => CloudbedsReservationImport::PRICE_MODES,
            'maxRows' => CloudbedsReservationImport::MAX_ROWS,
            'result' => session('import_result'),
            'problems' => session('import_problems', []),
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
