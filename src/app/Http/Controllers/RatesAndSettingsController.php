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
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReadCommittedTransaction;
use App\Services\Finance\TaxCalculatorService;
use App\Services\Security\RbacSetupService;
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
    public function ratesIndex(): Response
    {
        $property = Property::activeOrFail();

        $roomTypes = RoomType::query()
            ->where('property_id', $property->id)
            ->withCount('rooms')
            ->orderBy('code')
            ->get()
            ->map(fn (RoomType $rt) => [
                'id' => $rt->id,
                'code' => $rt->code,
                'name' => $rt->name,
                'max_occupancy' => $rt->max_occupancy,
                'base_rate_minor' => $rt->base_rate_minor,
                'currency_code' => $rt->currency_code ?? $property->currency_code,
                'rooms_count' => $rt->rooms_count,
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
            ->with('roomType:id,code,name')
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
        ]);
    }

    public function storeRoomType(Request $request, InventoryHorizonService $horizon): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:100'],
            'max_occupancy' => ['required', 'integer', 'min:1', 'max:20'],
            'base_rate_minor' => ['required', 'integer', 'min:0'],
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'max_occupancy' => $data['max_occupancy'],
            'base_rate_minor' => $data['base_rate_minor'],
            'currency_code' => $property->currency_code ?? 'IDR',
        ]);

        // Bookable immediately: every booking path requires inventory rows for the stay dates.
        $horizon->ensureHorizon($roomType, $property->current_business_date);

        return back()->with('success', 'Room type created successfully.');
    }

    public function storeRoom(Request $request, InventoryHorizonService $horizon): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'room_number' => ['required', 'string', 'max:20'],
            'floor' => ['nullable', 'string', 'max:20'],
        ]);

        $roomType = RoomType::query()
            ->where('property_id', $property->id)
            ->findOrFail($data['room_type_id']);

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

        return back()->with('success', "Room {$data['room_number']} added.");
    }

    public function toggleRoomActive(int $room, InventoryHorizonService $horizon): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Room::query()->where('property_id', $property->id)->findOrFail($room);
        $roomType = RoomType::query()->where('property_id', $property->id)->findOrFail($model->room_type_id);
        $fromDate = $property->current_business_date;
        $deactivating = (bool) $model->is_active;

        if ($deactivating) {
            $hasFutureBlocks = DB::table('room_nights')
                ->where('room_id', $model->id)
                ->where('stay_date', '>=', $fromDate->toDateString())
                ->exists();

            if ($hasFutureBlocks) {
                return back()->with('error', "Room {$model->room_number} still has reservations or OOO blocks from "
                    . $fromDate->toDateString() . '. Move the reservations or resolve the OOO tickets first.');
            }
        }

        try {
            ReadCommittedTransaction::run(function () use ($model, $roomType, $fromDate, $deactivating, $horizon): void {
                $model->update(['is_active' => ! $deactivating]);
                $horizon->syncRoomCountDelta($roomType, $deactivating ? -1 : 1, $fromDate);
            });
        } catch (BookingConflictException $e) {
            return back()->with('error', "Room {$model->room_number} cannot be deactivated: every {$roomType->code} unit is already sold on some dates. "
                . $e->getMessage());
        }

        if (! $deactivating) {
            $horizon->ensureHorizon($roomType, $fromDate);
        }

        return back()->with('success', "Room {$model->room_number} status updated.");
    }

    public function storeRatePlan(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:100'],
            'meal_plan' => ['required', 'in:RO,BB,HB,FB,AI'],
            'base_rate_minor' => ['required', 'integer', 'min:0'],
            'base_occupancy' => ['required', 'integer', 'min:1', 'max:20'],
            'extra_person_rate_minor' => ['required', 'integer', 'min:0'],
        ]);

        $roomType = RoomType::query()
            ->where('property_id', $property->id)
            ->findOrFail($data['room_type_id']);

        RatePlan::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'meal_plan' => $data['meal_plan'],
            'base_rate_minor' => $data['base_rate_minor'],
            'base_occupancy' => $data['base_occupancy'],
            'extra_person_rate_minor' => $data['extra_person_rate_minor'],
            'is_active' => true,
        ]);

        return back()->with('success', 'Rate plan created successfully.');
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
                    'min_los' => $data['min_los'] ?? null,
                    'max_los' => $data['max_los'] ?? null,
                    'closed_to_arrival' => (bool) ($data['closed_to_arrival'] ?? false),
                    'closed_to_departure' => (bool) ($data['closed_to_departure'] ?? false),
                    'stop_sell' => (bool) ($data['stop_sell'] ?? false),
                ]
            );
            $daysApplied++;
        }

        return back()->with('success', "Rate restrictions applied for {$daysApplied} day(s).");
    }

    public function settingsIndex(TaxCalculatorService $taxCalculator): Response
    {
        $property = Property::activeOrFail();

        $staff = User::query()
            ->where('tenant_id', $property->tenant_id)
            ->orderBy('id')
            ->with('roles')
            ->get(['id', 'name', 'email', 'created_at'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->getRoleNames()->first() ?? 'owner',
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
                'direct_booking_url' => url("/book/{$property->code}"),
            ],
            'paymentGateways' => $paymentGateways,
            'staff' => $staff,
            'bookingPolicy' => BookingPolicy::defaultFor($property)?->only(BookingPolicy::PUBLIC_FIELDS),
            'taxSettings' => TaxRuleController::settingsData($property, $taxCalculator),
        ]);
    }

    /**
     * Creates or updates the property's default cancellation and no-show policy.
     * Existing bookings keep the terms copied onto them when they were made.
     */
    public function saveBookingPolicy(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'free_cancellation_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'cancellation_penalty_type' => ['required', Rule::in(BookingPolicy::PENALTY_TYPES)],
            'cancellation_penalty_percent' => ['nullable', 'required_if:cancellation_penalty_type,percent', 'integer', 'min:1', 'max:100'],
            'no_show_penalty_type' => ['required', Rule::in(BookingPolicy::PENALTY_TYPES)],
            'no_show_penalty_percent' => ['nullable', 'required_if:no_show_penalty_type,percent', 'integer', 'min:1', 'max:100'],
            'deposit_type' => ['nullable', Rule::in(BookingPolicy::DEPOSIT_TYPES)],
            'deposit_percent' => ['nullable', 'required_if:deposit_type,percent', 'integer', 'min:1', 'max:100'],
        ]);
        $depositType = $data['deposit_type'] ?? 'full_stay';

        $attributes = [
            'name' => trim($data['name']),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'free_cancellation_days' => isset($data['free_cancellation_days']) ? (int) $data['free_cancellation_days'] : null,
            'cancellation_penalty_type' => $data['cancellation_penalty_type'],
            'cancellation_penalty_percent' => $data['cancellation_penalty_type'] === 'percent' ? (int) $data['cancellation_penalty_percent'] : null,
            'no_show_penalty_type' => $data['no_show_penalty_type'],
            'no_show_penalty_percent' => $data['no_show_penalty_type'] === 'percent' ? (int) $data['no_show_penalty_percent'] : null,
            'deposit_type' => $depositType,
            'deposit_percent' => $depositType === 'percent' ? (int) $data['deposit_percent'] : null,
        ];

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

        return back()->with('success', 'Kebijakan pembatalan disimpan. Berlaku untuk booking baru.');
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
        ]);

        $property->update(array_merge([
            'name' => trim($data['name']),
            'timezone' => $data['timezone'],
            'currency_code' => strtoupper($data['currency_code']),
            'night_audit_hour' => $data['night_audit_hour'],
        ], array_key_exists('require_id_at_check_in', $data)
            ? ['require_id_at_check_in' => (bool) $data['require_id_at_check_in']]
            : []));

        return back()->with('success', 'Property settings updated.');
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

        return back()->with('success', "Staff account {$user->email} created with role {$data['role']}.");
    }

    public function updateStaffRole(Request $request, int $staff): RedirectResponse
    {
        $property = Property::activeOrFail();
        $user = User::query()->where('tenant_id', $property->tenant_id)->findOrFail($staff);

        $data = $request->validate([
            'role' => ['required', 'in:owner,manager,front_desk,housekeeping,finance'],
        ]);

        RbacSetupService::sync();
        $user->syncRoles([$data['role']]);

        return back()->with('success', "Updated role for {$user->name} to {$data['role']}.");
    }

    public function switchProperty(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'integer'],
        ]);

        // Scoped by BelongsToTenant ? fails closed (404) if property belongs to another tenant
        $property = Property::query()->findOrFail((int) $data['property_id']);
        $request->session()->put('active_property_id', $property->id);

        return back()->with('success', "Switched active property to {$property->name} ({$property->code}).");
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
            'code.unique' => 'Property code is already in use. Choose another code.',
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

        return back()->with('success', "Branch property {$branch->name} ({$branch->code}) created and selected.");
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

        return back()->with('success', strtoupper($data['provider']) . " credentials updated for {$property->code}.");
    }
}
