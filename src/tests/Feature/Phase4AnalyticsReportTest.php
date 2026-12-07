<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class Phase4AnalyticsReportTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_analytics_computes_occupancy_adr_revpar_and_exports_csv(): void
    {
        $tenant = Tenant::create(['name' => 'Kala Analytics', 'slug' => 'kala-p4']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Canggu',
            'code' => 'KCG',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);
        $rt = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1000000,
        ]);

        // 2 physical rooms -> 2 available room nights on 2026-12-04
        $r1 = Room::create(['tenant_id' => $tenant->id, 'property_id' => $property->id, 'room_type_id' => $rt->id, 'room_number' => '101', 'is_active' => true]);
        Room::create(['tenant_id' => $tenant->id, 'property_id' => $property->id, 'room_type_id' => $rt->id, 'room_number' => '102', 'is_active' => true]);

        $guest = Guest::create(['tenant_id' => $tenant->id, 'first_name' => 'Ayu', 'last_name' => 'Lestari']);
        $res = Reservation::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'confirmation_code' => 'KCG-TEST01',
            'primary_guest_id' => $guest->id,
            'status' => 'checked_in',
            'check_in_date' => '2026-12-04',
            'check_out_date' => '2026-12-05',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 1000000,
            'source' => 'direct',
        ]);

        // 1 occupied room night -> Occupancy = 50%
        RoomNight::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_id' => $r1->id,
            'stay_date' => '2026-12-04',
            'block_type' => 'reservation',
        ]);

        $folio = Folio::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'reservation_id' => $res->id,
            'folio_number' => 'FOL-KCG-TEST01',
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);

        // Room revenue 1,000,000 -> ADR = 1,000,000; RevPAR = 500,000
        FolioEntry::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'folio_id' => $folio->id,
            'business_date' => '2026-12-04',
            'entry_type' => 'room_charge',
            'description' => 'Room Charge (2026-12-04)',
            'amount_minor' => 1000000,
            'currency_code' => 'IDR',
        ]);

        $user = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]));

        // 1. Inertia Analytics Dashboard
        $this->actingAs($user)
            ->get('/reports/analytics?start_date=2026-12-04&end_date=2026-12-04')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Analytics')
                ->where('report.summary.occupancy_pct', 50)
                ->where('report.summary.adr_minor', 1000000)
                ->where('report.summary.revpar_minor', 500000)
            );

        // 2. CSV Export
        $response = $this->actingAs($user)
            ->get('/reports/analytics/export?start_date=2026-12-04&end_date=2026-12-04')
            ->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Occupancy (%)', $csv);
        $this->assertStringContainsString('2026-12-04,2,1,50,1000000,0,1000000,500000', $csv);
    }
}