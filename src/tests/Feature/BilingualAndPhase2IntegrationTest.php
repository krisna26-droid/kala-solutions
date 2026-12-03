<?php

namespace Tests\Feature;

use App\Http\Middleware\SetAppLocale;
use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Compliance\GuestComplianceService;
use App\Services\Operations\MaintenanceService;
use App\Services\Operations\TapeChartService;
use App\Services\Pricing\RateRestrictionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class BilingualAndPhase2IntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_id_and_en_translation_dictionaries_have_full_key_parity(): void
    {
        $idPath = base_path('lang/id.json');
        $enPath = base_path('lang/en.json');

        $this->assertFileExists($idPath);
        $this->assertFileExists($enPath);

        $idKeys = array_keys(json_decode(file_get_contents($idPath), true, 512, JSON_THROW_ON_ERROR));
        $enKeys = array_keys(json_decode(file_get_contents($enPath), true, 512, JSON_THROW_ON_ERROR));

        sort($idKeys);
        sort($enKeys);

        $this->assertSame($idKeys, $enKeys, 'id.json and en.json must have identical translation keys.');
        $this->assertGreaterThanOrEqual(25, count($enKeys));
    }

    public function test_locale_switcher_endpoint_and_middleware_switch_between_id_and_en(): void
    {
        $response = $this->withSession(['_token' => 'test-token'])->postJson('/locale', ['locale' => 'en'], ['X-CSRF-TOKEN' => 'test-token']);
        $response->assertOk()
            ->assertJsonPath('locale', 'en')
            ->assertSessionHas('locale', 'en');

        $invalid = $this->withSession(['_token' => 'test-token'])->postJson('/locale', ['locale' => 'fr'], ['X-CSRF-TOKEN' => 'test-token']);
        $invalid->assertStatus(422);

        $middleware = new SetAppLocale();
        $request = Request::create('/calendar', 'GET');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('locale', 'en');

        $middleware->handle($request, function () {
            $this->assertSame('en', App::getLocale());
            return response('ok');
        });
    }

    public function test_phase2_end_to_end_integration_ooo_rates_apoa_and_tape_chart(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Phase 2 Group',
            'slug' => 'kala-p2-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Uluwatu',
            'code' => 'KUL-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'VILLA',
            'name' => 'Ocean Villa',
            'base_occupancy' => 2,
            'max_occupancy' => 4,
            'base_rate_minor' => 2_500_000,
        ]);

        $room = Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => 'V01',
        ]);

        // 1. Maintenance OOO blocks room_nights
        $maintenance = app(MaintenanceService::class);
        $ticket = $maintenance->createTicket($room, [
            'title' => 'Pool Pump Repair',
            'blocks_room' => true,
            'ooo_start_date' => '2026-12-10',
            'ooo_end_date' => '2026-12-12',
        ]);

        // 2. Tape Chart reflects OOO block
        $tapeChart = app(TapeChartService::class);
        $matrix = $tapeChart->getMatrix($property, '2026-12-10', 14);
        $this->assertSame('ooo', $matrix['rooms'][0]['cells']['2026-12-10']['block_type']);
        $this->assertSame($ticket->id, $matrix['rooms'][0]['cells']['2026-12-10']['maintenance_ticket_id']);

        // 3. Rate Plan & Restrictions quote
        $ratePlan = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'code' => 'PEAK-BB',
            'name' => 'Peak Season Breakfast',
            'meal_plan' => 'BB',
            'base_rate_minor' => 2_500_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 400_000,
            'is_active' => true,
        ]);

        $pricing = app(RateRestrictionService::class);
        $quote = $pricing->quoteStay($ratePlan, '2026-12-12', '2026-12-14', 3);
        $this->assertSame(5_800_000, $quote['total_minor']);

        // 4. APOA foreign guest report
        $cols = Schema::getColumnListing('guests');
        $guestData = [
            'tenant_id' => $tenant->id,
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Elena',
            'last_name' => 'Rossi',
            'nationality_code' => 'IT',
            'passport_number_encrypted' => Crypt::encryptString('IT778899'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $filtered = array_intersect_key($guestData, array_flip($cols));
        $guestId = DB::table('guests')->insertGetId($filtered);
        $guest = Guest::withoutGlobalScopes()->findOrFail($guestId);

        $compliance = app(GuestComplianceService::class);
        $report = $compliance->generateForeignGuestReport($property, '2026-12-12', 'APOA', [
            ['room_number' => 'V01', 'check_in' => '2026-12-12', 'check_out' => '2026-12-14', 'guest' => $guest],
        ]);
        $this->assertSame(1, $report->foreign_guest_count);
    }
}
