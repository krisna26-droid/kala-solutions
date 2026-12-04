<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Services\Security\RbacSetupService;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class RatesAndSettingsController extends Controller
{
    public function ratesIndex(): Response
    {
        $property = Property::query()->firstOrFail();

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

    public function storeRoomType(Request $request): RedirectResponse
    {
        $property = Property::query()->firstOrFail();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:100'],
            'max_occupancy' => ['required', 'integer', 'min:1', 'max:20'],
            'base_rate_minor' => ['required', 'integer', 'min:0'],
        ]);

        RoomType::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'max_occupancy' => $data['max_occupancy'],
            'base_rate_minor' => $data['base_rate_minor'],
            'currency_code' => $property->currency_code ?? 'IDR',
        ]);

        return back()->with('success', 'Room type created successfully.');
    }

    public function storeRoom(Request $request): RedirectResponse
    {
        $property = Property::query()->firstOrFail();

        $data = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'room_number' => ['required', 'string', 'max:20'],
            'floor' => ['nullable', 'string', 'max:20'],
        ]);

        $roomType = RoomType::query()
            ->where('property_id', $property->id)
            ->findOrFail($data['room_type_id']);

        Room::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => trim($data['room_number']),
            'floor' => $data['floor'] ?? null,
            'housekeeping_status' => 'clean',
            'is_active' => true,
        ]);

        return back()->with('success', "Room {$data['room_number']} added.");
    }

    public function toggleRoomActive(int $room): RedirectResponse
    {
        $property = Property::query()->firstOrFail();
        $model = Room::query()->where('property_id', $property->id)->findOrFail($room);

        $model->update(['is_active' => ! $model->is_active]);

        return back()->with('success', "Room {$model->room_number} status updated.");
    }

    public function storeRatePlan(Request $request): RedirectResponse
    {
        $property = Property::query()->firstOrFail();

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
        $property = Property::query()->firstOrFail();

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

    public function settingsIndex(): Response
    {
        $property = Property::query()->firstOrFail();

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

        return Inertia::render('Settings/Index', [
            'property' => [
                'id' => $property->id,
                'name' => $property->name,
                'code' => $property->code,
                'timezone' => $property->timezone,
                'currency_code' => $property->currency_code,
                'current_business_date' => $property->current_business_date?->toDateString(),
                'night_audit_hour' => $property->night_audit_hour,
            ],
            'staff' => $staff,
        ]);
    }

    public function updateProperty(Request $request): RedirectResponse
    {
        $property = Property::query()->firstOrFail();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', 'max:60'],
            'currency_code' => ['required', 'string', 'size:3'],
            'night_audit_hour' => ['required', 'integer', 'min:0', 'max:23'],
        ]);

        $property->update([
            'name' => trim($data['name']),
            'timezone' => $data['timezone'],
            'currency_code' => strtoupper($data['currency_code']),
            'night_audit_hour' => $data['night_audit_hour'],
        ]);

        return back()->with('success', 'Property settings updated.');
    }

    public function storeStaff(Request $request): RedirectResponse
    {
        $property = Property::query()->firstOrFail();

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
        $property = Property::query()->firstOrFail();
        $user = User::query()->where('tenant_id', $property->tenant_id)->findOrFail($staff);

        $data = $request->validate([
            'role' => ['required', 'in:owner,manager,front_desk,housekeeping,finance'],
        ]);

        RbacSetupService::sync();
        $user->syncRoles([$data['role']]);

        return back()->with('success', "Updated role for {$user->name} to {$data['role']}.");
    }
}
