<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\BookingConflictException;
use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypePhoto;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReadCommittedTransaction;
use App\Services\Finance\TaxCalculatorService;
use App\Services\Security\RbacSetupService;
use App\Services\Security\StaffAccountService;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RatesAndSettingsController extends Controller
{
    private const MEAL_PLANS = ['RO', 'BB', 'HB', 'FB', 'AI'];

    /** Fixed price, or derived from another plan (C3.2). */
    private const PRICING_RULES = [
        'base_rate_minor' => ['nullable', 'required_without:parent_rate_plan_id', 'integer', 'min:0'],
        'parent_rate_plan_id' => ['nullable', 'integer'],
        'derived_type' => ['nullable', 'required_with:parent_rate_plan_id', 'in:percent,amount'],
        'derived_value' => ['nullable', 'required_with:parent_rate_plan_id', 'numeric'],
        'inherit_restrictions' => ['sometimes', 'boolean'],
    ];

    public function ratesIndex(): Response
    {
        $property = Property::activeOrFail();

        $roomTypes = RoomType::query()
            ->where('property_id', $property->id)
            ->withCount(['rooms', 'rooms as active_rooms_count' => fn ($q) => $q->where('is_active', true)])
            ->with('photos')
            ->orderBy('code')
            ->get()
            ->map(fn (RoomType $rt) => [
                'id' => $rt->id,
                'code' => $rt->code,
                'name' => $rt->name,
                'description' => $rt->description,
                'max_occupancy' => $rt->max_occupancy,
                'base_rate_minor' => $rt->base_rate_minor,
                'currency_code' => $rt->currency_code ?? $property->currency_code,
                'rooms_count' => $rt->rooms_count,
                'active_rooms_count' => (int) $rt->active_rooms_count,
                'is_active' => (bool) $rt->is_active,
                'photos' => $rt->photos->map(fn (RoomTypePhoto $photo): array => $photo->toGallery($property))->values()->all(),
            ])->values();

        $rooms = Room::query()
            ->where('property_id', $property->id)
            ->with('roomType:id,code,name')
            ->orderBy('room_number')
            ->get()
            ->map(fn (Room $r) => [
                'id' => $r->id,
                'room_number' => $r->room_number,
                'floor' => $r->floor,
                'room_type_id' => $r->room_type_id,
                'room_type_code' => $r->roomType?->code ?? '-',
                'room_type_name' => $r->roomType?->name ?? '-',
                'housekeeping_status' => $r->housekeeping_status,
                'is_active' => (bool) $r->is_active,
            ])->values();

        $ratePlans = RatePlan::query()
            ->where('property_id', $property->id)
            ->with(['roomType:id,code,name', 'parent:id,code'])
            ->withCount('derivedPlans')
            ->orderBy('code')
            ->get()
            ->map(fn (RatePlan $rp) => [
                'id' => $rp->id,
                'code' => $rp->code,
                'name' => $rp->name,
                'meal_plan' => $rp->meal_plan,
                'room_type_id' => $rp->room_type_id,
                'room_type_code' => $rp->roomType?->code ?? '-',
                'base_rate_minor' => $rp->base_rate_minor,
                'base_occupancy' => $rp->base_occupancy,
                'extra_person_rate_minor' => $rp->extra_person_rate_minor,
                'is_active' => (bool) $rp->is_active,
                'parent_rate_plan_id' => $rp->parent_rate_plan_id,
                'parent_code' => $rp->parent?->code,
                'derived_type' => $rp->derived_type,
                // Percent is stored in basis points; the page shows and edits plain percent.
                'derived_value' => $rp->derived_type === 'percent' ? $rp->derived_value / 100 : $rp->derived_value,
                'inherit_restrictions' => (bool) $rp->inherit_restrictions,
                'derived_children_count' => (int) $rp->derived_plans_count,
                'booking_policy_id' => $rp->booking_policy_id === null ? null : (int) $rp->booking_policy_id,
            ])->values();

        $restrictions = RateRestriction::query()
            ->where('property_id', $property->id)
            ->with('ratePlan:id,code,name')
            ->orderByDesc('stay_date')
            ->limit(50)
            ->get()
            ->map(fn (RateRestriction $rr) => [
                'id' => $rr->id,
                'rate_plan_code' => $rr->ratePlan?->code ?? '-',
                'stay_date' => $rr->stay_date?->toDateString(),
                'rate_override_minor' => $rr->rate_override_minor,
                'min_los' => $rr->min_los,
                'max_los' => $rr->max_los,
                'closed_to_arrival' => (bool) $rr->closed_to_arrival,
                'closed_to_departure' => (bool) $rr->closed_to_departure,
                'stop_sell' => (bool) $rr->stop_sell,
            ])->values();

        return Inertia::render('Rates/Index', [
            'businessDate' => (string) $property->current_business_date->toDateString(),
            'currencyCode' => $property->currency_code ?? 'IDR',
            'roomTypes' => $roomTypes,
            'rooms' => $rooms,
            'ratePlans' => $ratePlans,
            'restrictions' => $restrictions,
            'bookingPolicies' => BookingPolicy::query()->where('property_id', $property->id)
                ->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'is_default'])
                ->map(fn (BookingPolicy $p) => ['id' => $p->id, 'name' => $p->name, 'is_default' => (bool) $p->is_default])->values(),
        ]);
    }

    public function storeRoomType(Request $request, InventoryHorizonService $horizon): RedirectResponse
    {
        $property = Property::activeOrFail();

        $this->normaliseCode($request);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('room_types', 'code')->where('property_id', $property->id)],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'max_occupancy' => ['required', 'integer', 'min:1', 'max:20'],
            'base_rate_minor' => ['required', 'integer', 'min:0'],
        ], [
            'code.unique' => __('errors.room_type_code_taken'),
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $data['code'],
            'name' => trim($data['name']),
            'description' => $this->cleanText($data['description'] ?? null),
            'max_occupancy' => $data['max_occupancy'],
            'base_rate_minor' => $data['base_rate_minor'],
            'currency_code' => $property->currency_code ?? 'IDR',
            'is_active' => true,
        ]);

        // Bookable immediately: every booking path requires inventory rows for the stay dates.
        $horizon->ensureHorizon($roomType, $property->current_business_date);

        return back()->with('success', __('flash.room_type_created', ['code' => $roomType->code]));
    }

    /**
     * Name, capacity, default price and description can change; the code cannot, because OTA
     * mappings, reports and staff habits refer to it.
     */
    public function updateRoomType(Request $request, int $roomType): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = RoomType::query()->where('property_id', $property->id)->findOrFail($roomType);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'max_occupancy' => ['required', 'integer', 'min:1', 'max:20'],
            'base_rate_minor' => ['required', 'integer', 'min:0'],
        ]);

        $before = $model->only(['name', 'description', 'max_occupancy', 'base_rate_minor']);
        $model->update([
            'name' => trim($data['name']),
            'description' => $this->cleanText($data['description'] ?? null),
            'max_occupancy' => (int) $data['max_occupancy'],
            'base_rate_minor' => (int) $data['base_rate_minor'],
        ]);

        $this->audit($property, 'room_type.updated', $model, $before, $model->only(array_keys($before)));

        return back()->with('success', __('flash.room_type_updated', ['code' => $model->code]));
    }

    /**
     * A room type stops being sold everywhere once deactivated. Its rooms must be deactivated first,
     * so nothing that is still in service (or still has bookings) disappears from the sale list.
     */
    public function toggleRoomType(int $roomType): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = RoomType::query()->where('property_id', $property->id)->findOrFail($roomType);
        $deactivating = (bool) $model->is_active;

        if ($deactivating) {
            $activeRooms = Room::query()
                ->where('property_id', $property->id)
                ->where('room_type_id', $model->id)
                ->where('is_active', true)
                ->count();

            if ($activeRooms > 0) {
                return back()->withErrors(['room_type' => __('errors.room_type_has_active_rooms', ['code' => $model->code, 'count' => $activeRooms])]);
            }
        }

        $model->update(['is_active' => ! $deactivating]);
        $this->audit($property, $deactivating ? 'room_type.deactivated' : 'room_type.activated', $model, ['is_active' => $deactivating], ['is_active' => ! $deactivating]);

        return back()->with('success', $deactivating
            ? __('flash.room_type_deactivated', ['code' => $model->code])
            : __('flash.room_type_activated', ['code' => $model->code]));
    }

    public function storeRoom(Request $request, InventoryHorizonService $horizon): RedirectResponse
    {
        $property = Property::activeOrFail();

        $request->merge(['room_number' => is_string($request->input('room_number')) ? trim($request->input('room_number')) : $request->input('room_number')]);
        $data = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'room_number' => ['required', 'string', 'max:20', Rule::unique('rooms', 'room_number')->where('property_id', $property->id)],
            'floor' => ['nullable', 'string', 'max:20'],
        ], [
            'room_number.unique' => __('errors.room_number_taken'),
        ]);

        $roomType = RoomType::query()
            ->where('property_id', $property->id)
            ->findOrFail($data['room_type_id']);

        if (! $roomType->is_active) {
            return back()->withErrors(['room_type_id' => __('errors.room_type_inactive_add_room', ['code' => $roomType->code])]);
        }

        ReadCommittedTransaction::run(function () use ($property, $roomType, $data, $horizon): void {
            Room::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'room_type_id' => $roomType->id,
                'room_number' => trim($data['room_number']),
                'floor' => $data['floor'] ?? null,
                'housekeeping_status' => 'clean',
                'is_active' => true,
            ]);

            // Existing rows first (+1), then create any missing rows with the new count.
            $horizon->syncRoomCountDelta($roomType, 1, $property->current_business_date);
        });

        $horizon->ensureHorizon($roomType, $property->current_business_date);

        return back()->with('success', __('flash.setup_room_added', ['room' => $data['room_number']]));
    }

    public function toggleRoomActive(int $room, InventoryHorizonService $horizon): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Room::query()->where('property_id', $property->id)->findOrFail($room);
        $roomType = RoomType::query()->where('property_id', $property->id)->findOrFail($model->room_type_id);
        $fromDate = $property->current_business_date;
        $deactivating = (bool) $model->is_active;

        if (! $deactivating && ! $roomType->is_active) {
            return back()->with('error', __('errors.room_in_inactive_type', ['room' => $model->room_number, 'code' => $roomType->code]));
        }

        if ($deactivating) {
            $hasFutureBlocks = DB::table('room_nights')
                ->where('room_id', $model->id)
                ->where('stay_date', '>=', $fromDate->toDateString())
                ->exists();

            if ($hasFutureBlocks) {
                return back()->with('error', __('errors.room_has_future_blocks', ['room' => $model->room_number, 'date' => $fromDate->toDateString()]));
            }
        }

        try {
            ReadCommittedTransaction::run(function () use ($model, $roomType, $fromDate, $deactivating, $horizon): void {
                $model->update(['is_active' => ! $deactivating]);
                $horizon->syncRoomCountDelta($roomType, $deactivating ? -1 : 1, $fromDate);
            });
        } catch (BookingConflictException $e) {
            return back()->with('error', __('errors.room_units_sold', ['room' => $model->room_number, 'code' => $roomType->code]) . ' ' . $e->getMessage());
        }

        if (! $deactivating) {
            $horizon->ensureHorizon($roomType, $fromDate);
        }

        return back()->with('success', __('flash.setup_room_updated', ['room' => $model->room_number]));
    }

    public function storeRatePlan(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $this->normaliseCode($request);
        $data = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'code' => ['required', 'string', 'max:30', Rule::unique('rate_plans', 'code')->where('property_id', $property->id)],
            'name' => ['required', 'string', 'max:100'],
            'meal_plan' => ['required', 'in:'.implode(',', self::MEAL_PLANS)],
            'base_occupancy' => ['required', 'integer', 'min:1', 'max:20'],
            'extra_person_rate_minor' => ['required', 'integer', 'min:0'],
            'booking_policy_id' => $this->policyRule($property),
        ] + self::PRICING_RULES, [
            'code.unique' => __('errors.rate_plan_code_taken'),
            'booking_policy_id.exists' => __('errors.policy_not_here'),
        ]);

        $roomType = RoomType::query()
            ->where('property_id', $property->id)
            ->findOrFail($data['room_type_id']);

        if (! $roomType->is_active) {
            return back()->withErrors(['room_type_id' => __('errors.room_type_switched_off', ['code' => $roomType->code])]);
        }

        $pricing = $this->pricing($data, $property, (int) $roomType->id, null);
        if (is_string($pricing['error'] ?? null)) {
            return back()->withErrors([$pricing['field'] => $pricing['error']])->withInput();
        }

        RatePlan::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'code' => $data['code'],
            'name' => trim($data['name']),
            'meal_plan' => $data['meal_plan'],
            'base_occupancy' => $data['base_occupancy'],
            'extra_person_rate_minor' => $data['extra_person_rate_minor'],
            'is_active' => true,
            'booking_policy_id' => isset($data['booking_policy_id']) ? (int) $data['booking_policy_id'] : null,
        ] + $pricing['attributes']);

        return back()->with('success', __('flash.rate_plan_created', ['code' => $data['code']]));
    }

    /**
     * Prices and labels can change; the code and the room type cannot, because reservations,
     * OTA mappings and restrictions already point at this plan.
     */
    public function updateRatePlan(Request $request, int $ratePlan): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = RatePlan::query()->where('property_id', $property->id)->findOrFail($ratePlan);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'meal_plan' => ['required', 'in:'.implode(',', self::MEAL_PLANS)],
            'base_occupancy' => ['required', 'integer', 'min:1', 'max:20'],
            'extra_person_rate_minor' => ['required', 'integer', 'min:0'],
            'booking_policy_id' => $this->policyRule($property),
        ] + self::PRICING_RULES, [
            'booking_policy_id.exists' => __('errors.policy_not_here'),
        ]);
        // Only a form that sends the field changes the plan's policy; an empty value means the default.
        $policyChange = $request->exists('booking_policy_id')
            ? ['booking_policy_id' => isset($data['booking_policy_id']) ? (int) $data['booking_policy_id'] : null]
            : [];

        $pricing = $this->pricing($data, $property, (int) $model->room_type_id, $model);
        if (is_string($pricing['error'] ?? null)) {
            return back()->withErrors([$pricing['field'] => $pricing['error']])->withInput();
        }

        $fields = ['name', 'meal_plan', 'base_rate_minor', 'base_occupancy', 'extra_person_rate_minor',
            'parent_rate_plan_id', 'derived_type', 'derived_value', 'inherit_restrictions', 'booking_policy_id'];
        $before = $model->only($fields);

        DB::transaction(function () use ($model, $data, $pricing, $policyChange): void {
            $model->update([
                'name' => trim($data['name']),
                'meal_plan' => $data['meal_plan'],
                'base_occupancy' => (int) $data['base_occupancy'],
                'extra_person_rate_minor' => (int) $data['extra_person_rate_minor'],
            ] + $policyChange + $pricing['attributes']);

            // Plans priced from this one move with it.
            RatePlan::query()->where('parent_rate_plan_id', $model->id)->get()
                ->each(fn (RatePlan $child) => $child->update(['base_rate_minor' => $child->deriveFrom((int) $model->base_rate_minor)]));
        });

        $this->audit($property, 'rate_plan.updated', $model, $before, $model->only($fields));

        return back()->with('success', __('flash.rate_plan_updated', ['code' => $model->code]));
    }

    /**
     * A plan's policy must be one of this property's policies; empty means the property default.
     *
     * @return list<mixed>
     */
    private function policyRule(Property $property): array
    {
        return ['nullable', 'integer', Rule::exists('booking_policies', 'id')->where('property_id', $property->id)];
    }

    /** An inactive plan is not quoted or sold; existing reservations keep the price they were booked at. */
    public function toggleRatePlan(int $ratePlan): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = RatePlan::query()->where('property_id', $property->id)->findOrFail($ratePlan);
        $deactivating = (bool) $model->is_active;

        if (! $deactivating) {
            $roomType = RoomType::query()->where('property_id', $property->id)->find($model->room_type_id);
            if ($roomType === null || ! $roomType->is_active) {
                return back()->withErrors(['rate_plan' => __('errors.rate_plan_room_type_inactive', ['code' => $model->code])]);
            }
        }

        $model->update(['is_active' => ! $deactivating]);
        $this->audit($property, $deactivating ? 'rate_plan.deactivated' : 'rate_plan.activated', $model, ['is_active' => $deactivating], ['is_active' => ! $deactivating]);

        return back()->with('success', $deactivating
            ? __('flash.rate_plan_deactivated', ['code' => $model->code])
            : __('flash.rate_plan_activated', ['code' => $model->code]));
    }

    /**
     * How a plan is priced: a fixed base rate, or derived from another plan of the same room type.
     *
     * @param  array<string, mixed>  $data
     * @return array{attributes: array<string, mixed>}|array{field: string, error: string}
     */
    private function pricing(array $data, Property $property, int $roomTypeId, ?RatePlan $self): array
    {
        $inherit = ! array_key_exists('inherit_restrictions', $data) || (bool) $data['inherit_restrictions'];

        if (empty($data['parent_rate_plan_id'])) {
            if (! isset($data['base_rate_minor']) || $data['base_rate_minor'] === null) {
                return ['field' => 'base_rate_minor', 'error' => __('errors.rate_base_required')];
            }

            return ['attributes' => [
                'base_rate_minor' => (int) $data['base_rate_minor'],
                'parent_rate_plan_id' => null,
                'derived_type' => null,
                'derived_value' => null,
                'inherit_restrictions' => true,
            ]];
        }

        $parent = RatePlan::query()->where('property_id', $property->id)->find((int) $data['parent_rate_plan_id']);
        if ($parent === null) {
            return ['field' => 'parent_rate_plan_id', 'error' => __('errors.rate_parent_not_found')];
        }
        if ($self !== null && $parent->id === $self->id) {
            return ['field' => 'parent_rate_plan_id', 'error' => __('errors.rate_parent_self')];
        }
        if ((int) $parent->room_type_id !== $roomTypeId) {
            return ['field' => 'parent_rate_plan_id', 'error' => __('errors.rate_parent_other_type')];
        }
        if ($parent->isDerived()) {
            return ['field' => 'parent_rate_plan_id', 'error' => __('errors.rate_parent_is_derived', ['code' => $parent->code])];
        }
        if ($self !== null && RatePlan::query()->where('parent_rate_plan_id', $self->id)->exists()) {
            return ['field' => 'parent_rate_plan_id', 'error' => __('errors.rate_is_parent', ['code' => $self->code])];
        }

        $raw = (string) $data['derived_value'];
        if ($data['derived_type'] === 'percent') {
            $percent = (float) $raw;
            if ($percent <= -100 || $percent > 1000) {
                return ['field' => 'derived_value', 'error' => __('errors.rate_percent_range')];
            }
            $value = (int) round($percent * 100);
        } else {
            if (preg_match('/^-?\d+$/', $raw) !== 1 || abs((int) $raw) > 1_000_000_000_000) {
                return ['field' => 'derived_value', 'error' => __('errors.rate_amount_whole')];
            }
            $value = (int) $raw;
        }

        $derived = new RatePlan(['derived_type' => $data['derived_type'], 'derived_value' => $value]);

        return ['attributes' => [
            'parent_rate_plan_id' => $parent->id,
            'derived_type' => $data['derived_type'],
            'derived_value' => $value,
            'inherit_restrictions' => $inherit,
            // Snapshot of today's derived base, refreshed whenever the parent changes.
            'base_rate_minor' => $derived->deriveFrom((int) $parent->base_rate_minor),
        ]];
    }

    /** Codes are compared upper-cased, so "dlx" and "DLX" are the same code. */
    private function normaliseCode(Request $request): void
    {
        $code = $request->input('code');
        if (is_string($code)) {
            $request->merge(['code' => strtoupper(trim($code))]);
        }
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Property $property, string $action, RoomType|RatePlan $model, array $before, array $after): void
    {
        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => $action,
            'auditable_type' => $model::class,
            'auditable_id' => $model->id,
            'metadata' => ['code' => $model->code, 'before' => $before, 'after' => $after],
        ]);
    }

    private function cleanText(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    public function storeRestriction(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'rate_plan_id' => ['required', 'integer'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'rate_override_minor' => ['nullable', 'integer', 'min:0'],
            'min_los' => ['nullable', 'integer', 'min:1', 'max:30'],
            'max_los' => ['nullable', 'integer', 'min:1', 'max:90'],
            'closed_to_arrival' => ['boolean'],
            'closed_to_departure' => ['boolean'],
            'stop_sell' => ['boolean'],
        ]);

        $ratePlan = RatePlan::query()
            ->where('property_id', $property->id)
            ->findOrFail($data['rate_plan_id']);

        $period = CarbonPeriod::create($data['start_date'], $data['end_date']);
        $daysApplied = 0;

        foreach ($period as $date) {
            RateRestriction::updateOrCreate(
                [
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'rate_plan_id' => $ratePlan->id,
                    'stay_date' => $date->toDateString(),
                ],
                [
                    'rate_override_minor' => $data['rate_override_minor'] ?? null,
                    // The column is NOT NULL: an empty minimum stay means "no minimum", i.e. 1 night.
                    'min_los' => $data['min_los'] ?? 1,
                    'max_los' => $data['max_los'] ?? null,
                    'closed_to_arrival' => (bool) ($data['closed_to_arrival'] ?? false),
                    'closed_to_departure' => (bool) ($data['closed_to_departure'] ?? false),
                    'stop_sell' => (bool) ($data['stop_sell'] ?? false),
                ]
            );
            $daysApplied++;
        }

        return back()->with('success', __('flash.restrictions_applied', ['days' => $daysApplied]));
    }

    public function settingsIndex(TaxCalculatorService $taxCalculator): Response
    {
        $property = Property::activeOrFail();

        $staff = User::query()
            ->where('tenant_id', $property->tenant_id)
            ->orderBy('id')
            ->with('roles')
            ->get(['id', 'name', 'email', 'deactivated_at', 'created_at'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->getRoleNames()->first() ?? 'owner',
                'active' => $u->isActive(),
                'is_me' => $u->id === auth()->id(),
                'deactivated_at' => $u->deactivated_at?->toDateString(),
                'created_at' => $u->created_at?->toDateString(),
            ])->values();

        $gatewaysByProvider = PropertyPaymentGateway::query()
            ->where('property_id', $property->id)
            ->get()
            ->keyBy('provider');

        $paymentGateways = collect(['xendit', 'flywire'])->map(function (string $provider) use ($gatewaysByProvider, $property) {
            /** @var PropertyPaymentGateway|null $gw */
            $gw = $gatewaysByProvider->get($provider);

            return [
                'provider' => $provider,
                'mode' => $gw?->mode ?? 'simulated',
                'base_url' => $gw?->base_url ?? ($provider === 'xendit' ? 'https://api.xendit.co' : ''),
                'is_active' => $gw ? (bool) $gw->is_active : true,
                'has_secret_key' => ! empty($gw?->secret_key_encrypted),
                'has_webhook_token' => ! empty($gw?->webhook_token_encrypted),
                'webhook_url' => url("/webhooks/payments/{$provider}/{$property->code}"),
            ];
        })->values();

        return Inertia::render('Settings/Index', [
            'property' => [
                'id' => $property->id,
                'name' => $property->name,
                'code' => $property->code,
                'timezone' => $property->timezone,
                'currency_code' => $property->currency_code,
                'current_business_date' => $property->current_business_date?->toDateString(),
                'night_audit_hour' => $property->night_audit_hour,
                'require_id_at_check_in' => (bool) $property->require_id_at_check_in,
                'auto_night_audit' => (bool) $property->auto_night_audit,
                'direct_booking_url' => url("/book/{$property->code}"),
            ],
            'paymentGateways' => $paymentGateways,
            'staff' => $staff,
            'bookingPolicy' => BookingPolicy::defaultFor($property)?->only(BookingPolicy::PUBLIC_FIELDS),
            'bookingPolicies' => BookingPolicyController::settingsData($property),
            'taxSettings' => TaxRuleController::settingsData($property, $taxCalculator),
            'billingIdentity' => BillingIdentityController::settingsData($property),
            'stayRules' => StayRulesController::settingsData($property),
            'guestEmailSettings' => GuestEmailSettingsController::settingsData($property),
        ]);
    }

    /**
     * Creates or updates the property's default cancellation and no-show policy.
     * Existing bookings keep the terms copied onto them when they were made.
     */
    public function saveBookingPolicy(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $attributes = BookingPolicyController::termsFrom($request);

        $policy = DB::transaction(function () use ($property, $attributes): BookingPolicy {
            $policy = BookingPolicy::query()
                ->where('property_id', $property->id)
                ->where('is_default', true)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();

            if ($policy === null) {
                return BookingPolicy::create($attributes + [
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'is_default' => true,
                ]);
            }

            $policy->fill($attributes)->save();

            return $policy;
        });

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'settings.booking_policy_updated',
            'auditable_type' => BookingPolicy::class,
            'auditable_id' => $policy->id,
            'metadata' => ['changed' => array_values(array_diff(array_keys($policy->getChanges() ?: $attributes), ['updated_at', 'created_at']))],
        ]);

        return back()->with('success', __('flash.cancellation_policy_saved'));
    }

    public function updateProperty(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', 'max:60'],
            'currency_code' => ['required', 'string', 'size:3'],
            'night_audit_hour' => ['required', 'integer', 'min:0', 'max:23'],
            'require_id_at_check_in' => ['sometimes', 'boolean'],
            'auto_night_audit' => ['sometimes', 'boolean'],
        ]);

        $property->update(array_merge([
            'name' => trim($data['name']),
            'timezone' => $data['timezone'],
            'currency_code' => strtoupper($data['currency_code']),
            'night_audit_hour' => $data['night_audit_hour'],
        ], array_key_exists('require_id_at_check_in', $data)
            ? ['require_id_at_check_in' => (bool) $data['require_id_at_check_in']]
            : [], array_key_exists('auto_night_audit', $data)
            ? ['auto_night_audit' => (bool) $data['auto_night_audit']]
            : []));

        return back()->with('success', __('flash.property_settings_updated'));
    }

    public function storeStaff(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', 'in:owner,manager,front_desk,housekeeping,finance'],
        ]);

        $user = new User;
        $user->forceFill([
            'tenant_id' => $property->tenant_id,
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'password' => Hash::make($data['password']),
            'email_verified_at' => now(),
        ]);
        $user->save();
        RbacSetupService::sync();
        $user->syncRoles([$data['role']]);

        return back()->with('success', __('flash.staff_created', ['email' => $user->email, 'role' => $data['role']]));
    }

    public function updateStaffRole(Request $request, int $staff, StaffAccountService $accounts): RedirectResponse
    {
        $property = Property::activeOrFail();
        $user = User::query()->where('tenant_id', $property->tenant_id)->findOrFail($staff);

        $data = $request->validate([
            'role' => ['required', 'in:owner,manager,front_desk,housekeeping,finance'],
        ]);

        RbacSetupService::sync();
        $accounts->ensureRoleChangeKeepsAnOwner($user, $data['role']);
        $user->syncRoles([$data['role']]);

        return back()->with('success', __('flash.staff_role_updated', ['name' => $user->name, 'role' => $data['role']]));
    }

    public function switchProperty(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'integer'],
        ]);

        // Scoped by BelongsToTenant ? fails closed (404) if property belongs to another tenant
        $property = Property::query()->findOrFail((int) $data['property_id']);
        $request->session()->put('active_property_id', $property->id);

        return back()->with('success', __('flash.property_switched', ['name' => $property->name, 'code' => $property->code]));
    }

    public function storeProperty(Request $request): RedirectResponse
    {
        $current = Property::activeOrFail();

        $request->merge(['code' => Property::normalizeCode((string) $request->input('code', ''))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            // Globally unique: the code is the public booking/webhook identifier.
            'code' => ['required', 'string', 'max:16', 'alpha_dash', Rule::unique('properties', 'code')],
            'timezone' => ['required', 'string', 'max:60'],
            'currency_code' => ['required', 'string', 'size:3'],
            'night_audit_hour' => ['required', 'integer', 'min:0', 'max:23'],
        ], [
            'code.unique' => __('errors.property_code_taken'),
        ]);

        $code = $data['code'];

        $branch = new Property;
        $branch->forceFill([
            'tenant_id' => $current->tenant_id,
            'uuid' => (string) Str::uuid(),
            'name' => trim($data['name']),
            'code' => $code,
            'timezone' => $data['timezone'],
            'currency_code' => strtoupper($data['currency_code']),
            'current_business_date' => now($data['timezone'])->toDateString(),
            'night_audit_hour' => (int) $data['night_audit_hour'],
        ]);
        $branch->save();

        $request->session()->put('active_property_id', $branch->id);

        return back()->with('success', __('flash.branch_created', ['name' => $branch->name, 'code' => $branch->code]));
    }

    public function savePaymentGateway(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'provider' => ['required', 'in:xendit,flywire'],
            'mode' => ['required', 'in:simulated,sandbox,live'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'secret_key' => ['nullable', 'string', 'max:500'],
            'webhook_token' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ]);

        $gateway = PropertyPaymentGateway::query()->firstOrNew([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'provider' => $data['provider'],
        ]);

        $gateway->mode = $data['mode'];
        $gateway->base_url = ! empty($data['base_url']) ? trim($data['base_url']) : null;
        $gateway->is_active = (bool) ($data['is_active'] ?? true);

        if (! empty($data['secret_key'])) {
            $gateway->secret_key_encrypted = trim($data['secret_key']);
        }
        if (! empty($data['webhook_token'])) {
            $gateway->webhook_token_encrypted = trim($data['webhook_token']);
        }

        $gateway->save();

        return back()->with('success', __('flash.gateway_credentials_updated', ['provider' => strtoupper($data['provider']), 'code' => $property->code]));
    }
}
