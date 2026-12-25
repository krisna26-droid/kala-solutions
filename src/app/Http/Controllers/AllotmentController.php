<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Allotment;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Services\Booking\AllotmentHolds;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Allotments kept by staff who manage rates (owner, manager, finance). A block must fit the rooms
 * that are free when it is created, changed or switched back on; the code and room type never
 * change. Switching a block off frees its held rooms at once; bookings made for it stay linked.
 */
class AllotmentController extends Controller
{
    /** Fields recorded before and after in the audit log. */
    private const AUDITED = ['name', 'start_date', 'end_date', 'rooms', 'release_days', 'notes'];

    public function __construct(private readonly AllotmentHolds $holds) {}

    public function index(): Response
    {
        $property = Property::activeOrFail();
        $businessDate = AllotmentHolds::businessDate((int) $property->id);
        $allotments = Allotment::query()
            ->with('roomType:id,name')
            ->where('property_id', $property->id)
            ->orderByDesc('is_active')
            ->orderBy('start_date')
            ->orderBy('code')
            ->get();

        return Inertia::render('Allotments/Index', [
            'businessDate' => $businessDate,
            'roomTypes' => RoomType::query()->where('property_id', $property->id)->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (RoomType $type): array => ['id' => $type->id, 'name' => $type->name])->values(),
            'allotments' => $allotments->map(function (Allotment $allotment) use ($businessDate): array {
                $nights = $this->nights($allotment, $businessDate);
                $contracted = array_sum(array_column($nights, 'rooms'));
                $picked = array_sum(array_column($nights, 'picked_up'));
                $upcoming = array_values(array_filter(array_column($nights, 'release_date'), fn (string $date): bool => $date > $businessDate));

                return $this->summary($allotment) + [
                    'contracted_room_nights' => $contracted,
                    'picked_up_room_nights' => $picked,
                    'held_room_nights' => array_sum(array_column($nights, 'held')),
                    'released_room_nights' => array_sum(array_column($nights, 'released')),
                    'pickup_pct' => $contracted > 0 ? round($picked / $contracted * 100, 1) : 0.0,
                    'next_release_date' => $allotment->is_active && $upcoming !== [] ? min($upcoming) : null,
                ];
            })->values(),
        ]);
    }

    public function show(int $allotment): Response
    {
        $property = Property::activeOrFail();
        $model = Allotment::query()->with('roomType:id,name')->where('property_id', $property->id)->findOrFail($allotment);
        $businessDate = AllotmentHolds::businessDate((int) $property->id);

        return Inertia::render('Allotments/Show', [
            'businessDate' => $businessDate,
            'allotment' => $this->summary($model),
            'nights' => $this->nights($model, $businessDate),
            'reservations' => Reservation::query()
                ->with('primaryGuest:id,first_name,last_name')
                ->where('property_id', $property->id)
                ->where('allotment_id', $model->id)
                ->orderBy('check_in_date')
                ->get()
                ->map(fn (Reservation $reservation): array => [
                    'id' => $reservation->id,
                    'confirmation_code' => $reservation->confirmation_code,
                    'status' => $reservation->status,
                    'guest_name' => trim(($reservation->primaryGuest?->first_name ?? '') . ' ' . ($reservation->primaryGuest?->last_name ?? '')),
                    'check_in_date' => $reservation->check_in_date->toDateString(),
                    'check_out_date' => $reservation->check_out_date->toDateString(),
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
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9_\-]+$/', Rule::unique('allotments', 'code')->where('property_id', $property->id)],
            'room_type_id' => ['required', 'integer', Rule::exists('room_types', 'id')->where('property_id', $property->id)],
        ] + $this->fieldRules(), [
            'code.unique' => __('errors.allotment_code_taken'),
            'code.regex' => __('errors.code_characters'),
        ]);

        $allotment = new Allotment([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $data['code'],
            'room_type_id' => (int) $data['room_type_id'],
            'is_active' => true,
        ] + $this->attributes($data));
        $this->assertFits($property, $allotment);
        $allotment->save();

        $this->audit($property, 'allotment.created', $allotment, [], $this->audited($allotment));

        return back()->with('success', __('flash.allotment_added', ['code' => $allotment->code]));
    }

    /** Everything but the code and the room type can change, as long as the block still fits. */
    public function update(int $allotment, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Allotment::query()->where('property_id', $property->id)->findOrFail($allotment);
        $data = $request->validate($this->fieldRules());

        $before = $this->audited($model);
        $model->fill($this->attributes($data));
        if ($model->is_active) {
            $this->assertFits($property, $model);
        }
        $model->save();

        $this->audit($property, 'allotment.updated', $model, $before, $this->audited($model));

        return back()->with('success', __('flash.allotment_updated', ['code' => $model->code]));
    }

    public function toggle(int $allotment): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Allotment::query()->where('property_id', $property->id)->findOrFail($allotment);
        $active = ! $model->is_active;
        if ($active) {
            $this->assertFits($property, $model);
        }
        $model->update(['is_active' => $active]);

        $this->audit($property, $active ? 'allotment.activated' : 'allotment.deactivated', $model, ['is_active' => ! $active], ['is_active' => $active]);

        return back()->with('success', __($active ? 'flash.allotment_activated' : 'flash.allotment_deactivated', ['code' => $model->code]));
    }

    /**
     * Night by night: rooms contracted, picked up, still held and released (rooms not picked up by
     * the release date).
     *
     * @return list<array{date: string, rooms: int, picked_up: int, held: int, released: int, release_date: string}>
     */
    private function nights(Allotment $allotment, string $businessDate): array
    {
        $dates = $this->dates($allotment);
        $pickup = $this->holds->pickup([(int) $allotment->id], $dates[0], end($dates))[(int) $allotment->id] ?? [];

        return array_map(function (string $date) use ($allotment, $pickup, $businessDate): array {
            $picked = (int) ($pickup[$date] ?? 0);
            $open = max(0, $allotment->rooms - $picked);
            $released = AllotmentHolds::isReleased($date, $allotment->release_days, $businessDate);

            return [
                'date' => $date,
                'rooms' => $allotment->rooms,
                'picked_up' => $picked,
                'held' => $allotment->is_active && ! $released ? $open : 0,
                'released' => $released ? $open : 0,
                'release_date' => AllotmentHolds::releaseDate($date, $allotment->release_days),
            ];
        }, $dates);
    }

    /**
     * A block must fit on every night it would still hold: the rooms of its type that are free,
     * plus those already booked for it, must cover it. The nights must lie inside the inventory.
     */
    private function assertFits(Property $property, Allotment $allotment): void
    {
        $dates = $this->dates($allotment);
        $inventory = RoomTypeDailyInventory::query()
            ->where('property_id', $property->id)
            ->where('room_type_id', $allotment->room_type_id)
            ->whereIn('stay_date', $dates)
            ->get()
            ->keyBy(fn (RoomTypeDailyInventory $row): string => $row->stay_date->toDateString());

        if ($inventory->count() !== count($dates)) {
            throw ValidationException::withMessages(['start_date' => __('errors.outside_booking_horizon')]);
        }

        $businessDate = AllotmentHolds::businessDate((int) $property->id);
        $others = $this->holds->heldByNight($property, (int) $allotment->room_type_id, $dates, $allotment->exists ? (int) $allotment->id : null);
        $own = $allotment->exists ? ($this->holds->pickup([(int) $allotment->id], $dates[0], end($dates))[(int) $allotment->id] ?? []) : [];

        foreach ($dates as $date) {
            if (AllotmentHolds::isReleased($date, $allotment->release_days, $businessDate)) {
                continue;
            }
            $row = $inventory->get($date);
            $left = (int) $row->total_rooms - (int) $row->ooo_rooms - (int) $row->booked_count - ($others[$date] ?? 0) + ($own[$date] ?? 0);
            if ($left < $allotment->rooms) {
                throw ValidationException::withMessages(['rooms' => __('errors.allotment_not_enough_rooms', ['date' => $date, 'free' => max(0, $left)])]);
            }
        }
    }

    /** @return list<string> */
    private function dates(Allotment $allotment): array
    {
        return array_map(
            fn ($day): string => $day->toDateString(),
            iterator_to_array(CarbonPeriod::create($allotment->start_date, $allotment->end_date), false),
        );
    }

    /** @return array<string, list<mixed>> */
    private function fieldRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'rooms' => ['required', 'integer', 'min:1', 'max:500'],
            'release_days' => ['required', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return [
            'name' => trim((string) $data['name']),
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'rooms' => (int) $data['rooms'],
            'release_days' => (int) $data['release_days'],
            'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function summary(Allotment $allotment): array
    {
        return [
            'id' => $allotment->id,
            'code' => $allotment->code,
            'name' => $allotment->name,
            'room_type_id' => (int) $allotment->room_type_id,
            'room_type_name' => $allotment->roomType?->name,
            'start_date' => $allotment->start_date->toDateString(),
            'end_date' => $allotment->end_date->toDateString(),
            'rooms' => $allotment->rooms,
            'release_days' => $allotment->release_days,
            'notes' => $allotment->notes,
            'is_active' => (bool) $allotment->is_active,
        ];
    }

    /** @return array<string, mixed> */
    private function audited(Allotment $allotment): array
    {
        $values = $allotment->only(self::AUDITED);
        $values['start_date'] = $allotment->start_date?->toDateString();
        $values['end_date'] = $allotment->end_date?->toDateString();

        return $values;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Property $property, string $action, Allotment $allotment, array $before, array $after): void
    {
        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => $action,
            'auditable_type' => Allotment::class,
            'auditable_id' => $allotment->id,
            'metadata' => ['code' => $allotment->code, 'before' => $before, 'after' => $after],
        ]);
    }
}
