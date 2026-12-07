<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_authenticated_staff_can_view_dashboard_with_kpis(): void
    {
        $tenant = Tenant::create([
            'name' => 'Kala Pilot Tenant',
            'slug' => 'kala-pilot',
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Puri Sanur Pilot Villa',
            'code' => 'PSV',
            'timezone' => 'Asia/Makassar',
            'currency' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe Room',
            'base_occupancy' => 2,
            'max_occupancy' => 3,
            'base_rate_minor' => 1500000,
        ]);

        Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => '101',
            'housekeeping_status' => 'clean',
            'is_active' => true,
        ]);

        $user = $this->grantRole(User::factory()->create([
            'tenant_id' => $tenant->id,
        ]));

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->component('Dashboard/Index'));
    }
}