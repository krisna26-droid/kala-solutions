<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DailyRate;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class Phase3BillingAndLifecycleTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_multi_room_addons_split_folio_invoice_and_cancel_release_inventory(): void
    {
        $tenant = Tenant::create(['name' => 'Kala Phase 3', 'slug' => 'kala-p3']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Seminyak',
            'code' => 'KSM',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);
        $rt = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'STE',
            'name' => 'Suite',
            'max_occupancy' => 2,
            'base_rate_minor' => 2000000,
        ]);
        $r1 = Room::create(['tenant_id' => $tenant->id, 'property_id' => $property->id, 'room_type_id' => $rt->id, 'room_number' => '201']);
        $r2 = Room::create(['tenant_id' => $tenant->id, 'property_id' => $property->id, 'room_type_id' => $rt->id, 'room_number' => '202']);

        TaxRule::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'PB1',
            'name' => 'PB1 Tax',
            'rate_bps' => 1000,
            'is_inclusive' => false,
            'applies_to_service' => false,
            'calculation_order' => 1,
            'is_active' => true,
        ]);

        foreach (['2026-12-04', '2026-12-05'] as $d) {
            RoomTypeDailyInventory::create([
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_type_id' => $rt->id,
                'stay_date' => $d,
                'total_rooms' => 2,
                'ooo_rooms' => 0,
                'booked_count' => 0,
            ]);
            DailyRate::create([
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_type_id' => $rt->id,
                'stay_date' => $d,
                'rate_minor' => 2000000,
                'currency_code' => 'IDR',
            ]);
        }

        $user = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]));
        $token = 'p3-token';
        $headers = ['X-CSRF-TOKEN' => $token];

        // 1. Multi-room booking (2 rooms in 1 reservation)
        $this->actingAs($user)->withSession(['_token' => $token])->post('/reservations', [
            '_token' => $token,
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'room_ids' => [$r1->id, $r2->id],
            'check_in_date' => '2026-12-04',
            'check_out_date' => '2026-12-06',
        ], $headers)->assertRedirect();

        $res = Reservation::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(2, $res->reservationRooms()->withoutGlobalScopes()->count());
        $this->assertSame(4, RoomNight::withoutGlobalScopes()->count());

        // 2. Create primary folio, post Add-on with PB1 tax, Split Folio, Transfer Entry, Print Invoice
        $primaryFolio = Folio::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'reservation_id' => $res->id,
            'folio_number' => 'FOL-' . $res->confirmation_code,
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);

        $this->actingAs($user)->withSession(['_token' => $token])->post("/folios/{$primaryFolio->id}/charges", [
            '_token' => $token,
            'description' => 'Airport Pickup',
            'amount_minor' => 500000,
            'apply_taxes' => true,
        ], $headers)->assertRedirect();

        $addonEntry = FolioEntry::withoutGlobalScopes()->where('folio_id', $primaryFolio->id)->where('entry_type', 'addon')->firstOrFail();
        $this->assertSame(500000, $addonEntry->amount_minor);

        // Split Folio
        $this->actingAs($user)->withSession(['_token' => $token])->post("/folios/{$primaryFolio->id}/split", [
            '_token' => $token,
        ], $headers)->assertRedirect();

        $splitFolio = Folio::withoutGlobalScopes()->where('reservation_id', $res->id)->where('id', '!=', $primaryFolio->id)->firstOrFail();

        // Transfer Add-on to Split Folio
        $this->actingAs($user)->withSession(['_token' => $token])->post("/folios/entries/{$addonEntry->id}/transfer", [
            '_token' => $token,
            'target_folio_id' => $splitFolio->id,
        ], $headers)->assertRedirect();

        // The add-on moves with its 10% PB1, so the guest's first folio keeps no tax on it.
        $this->assertSame(550000, (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $splitFolio->id)->sum('amount_minor'));
        $this->assertSame(0, (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $primaryFolio->id)->sum('amount_minor'));

        // Printable Invoice
        $this->actingAs($user)->get("/folios/{$splitFolio->id}/invoice")->assertOk()->assertSee('TAX INVOICE');

        // 3. Cancel reservation releases all room_nights & restores inventory
        $this->actingAs($user)->withSession(['_token' => $token])->post("/reservations/{$res->id}/cancel", [
            '_token' => $token,
            'reason' => 'Flight rescheduled',
        ], $headers)->assertRedirect();

        $this->assertSame('cancelled', $res->fresh()->status);
        $this->assertSame(0, RoomNight::withoutGlobalScopes()->count());
        $this->assertSame(0, RoomTypeDailyInventory::withoutGlobalScopes()->where('stay_date', '2026-12-04')->value('booked_count'));
    }
}