<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MarketSegment;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The property's market segments (why guests stay), kept by staff who manage rates (owner, manager,
 * finance). Codes never change; a segment is switched off rather than deleted, so reservations and
 * reports keep it.
 */
class MarketSegmentController extends Controller
{
    public function index(): Response
    {
        $property = Property::activeOrFail();
        $usage = Reservation::query()
            ->where('property_id', $property->id)
            ->whereNotNull('market_segment_id')
            ->groupBy('market_segment_id')
            ->selectRaw('market_segment_id, COUNT(*) as total')
            ->pluck('total', 'market_segment_id');

        return Inertia::render('Segments/Index', [
            'segments' => MarketSegment::query()
                ->where('property_id', $property->id)
                ->orderByDesc('is_active')
                ->orderBy('code')
                ->get()
                ->map(fn (MarketSegment $segment): array => [
                    'id' => $segment->id,
                    'code' => $segment->code,
                    'name' => $segment->name,
                    'is_active' => (bool) $segment->is_active,
                    'reservations' => (int) ($usage[$segment->id] ?? 0),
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
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9_\-]+$/', Rule::unique('market_segments', 'code')->where('property_id', $property->id)],
            'name' => ['required', 'string', 'max:100'],
        ], [
            'code.unique' => __('errors.segment_code_taken'),
            'code.regex' => __('errors.code_characters'),
        ]);

        $segment = MarketSegment::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $data['code'],
            'name' => trim($data['name']),
            'is_active' => true,
        ]);

        $this->audit($property, 'market_segment.created', $segment, [], ['name' => $segment->name]);

        return back()->with('success', __('flash.segment_added', ['code' => $segment->code]));
    }

    /** Only the name can change: the code is what reports and exports group by. */
    public function update(int $segment, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = MarketSegment::query()->where('property_id', $property->id)->findOrFail($segment);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $before = ['name' => $model->name];
        $model->update(['name' => trim($data['name'])]);
        $this->audit($property, 'market_segment.updated', $model, $before, ['name' => $model->name]);

        return back()->with('success', __('flash.segment_updated', ['code' => $model->code]));
    }

    /** Switched off, a segment can no longer be picked; reservations that carry it keep it. */
    public function toggle(int $segment): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = MarketSegment::query()->where('property_id', $property->id)->findOrFail($segment);
        $active = ! $model->is_active;
        $model->update(['is_active' => $active]);

        $this->audit($property, $active ? 'market_segment.activated' : 'market_segment.deactivated', $model, ['is_active' => ! $active], ['is_active' => $active]);

        return back()->with('success', __($active ? 'flash.segment_activated' : 'flash.segment_deactivated', ['code' => $model->code]));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Property $property, string $action, MarketSegment $segment, array $before, array $after): void
    {
        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => $action,
            'auditable_type' => MarketSegment::class,
            'auditable_id' => $segment->id,
            'metadata' => ['code' => $segment->code, 'before' => $before, 'after' => $after],
        ]);
    }
}
