<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class AllRoutesSmokeTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_all_web_pages_render_without_404_or_500(): void
    {
        $tenant = Tenant::create(['name' => 'Smoke Villa Group', 'slug' => 'smoke-villa']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Smoke Sanur Villa',
            'code' => 'SMK',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe Room',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_500_000,
            'currency_code' => 'IDR',
        ]);

        Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => '101',
            'floor' => '1',
            'housekeeping_status' => 'clean',
        ]);

        $guest = Guest::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Ketut',
            'last_name' => 'Surya',
            'email' => 'ketut@example.com',
        ]);

        $res = Reservation::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'confirmation_code' => 'SMK-001',
            'primary_guest_id' => $guest->id,
            'status' => 'checked_in',
            'check_in_date' => '2026-12-04',
            'check_out_date' => '2026-12-06',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 3_000_000,
            'source' => 'direct',
        ]);

        $folio = Folio::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'reservation_id' => $res->id,
            'folio_number' => 'FOL-SMK-001',
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);

        ChannelConnection::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'channel_code' => 'booking_com',
            'name' => 'Booking.com',
            'is_active' => true,
        ]);

        $user = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]));

        // Public routes
        $this->get('/login')->assertOk();
        $this->get('/health/kala')->assertOk();

        // Authenticated PMS routes
        $routes = [
            '/dashboard',
            '/front-desk',
            '/tape-chart',
            '/calendar',
            '/reservations',
            "/reservations/{$res->id}",
            "/folios/{$folio->id}",
            "/folios/{$folio->id}/invoice",
            '/guests',
            '/housekeeping',
            '/cash-audit',
            '/rates',
            '/channels',
            '/reports/analytics',
            '/reports/analytics/export',
            '/settings',
        ];

        foreach ($routes as $uri) {
            $response = $this->actingAs($user)->get($uri);
            $this->assertTrue(
                $response->isOk(),
                "Route [{$uri}] failed with HTTP status {$response->getStatusCode()}."
            );
        }
    }

    public function test_public_login_has_no_demo_credentials_and_locale_persists_in_inertia(): void
    {
        $loginSource = file_get_contents(resource_path('js/Pages/Auth/Login.jsx'));
        $this->assertStringNotContainsString('owner@kalapilot.test', $loginSource);
        $this->assertStringNotContainsString('Password123!', $loginSource);
        $this->assertStringNotContainsString('Pilot Demo', $loginSource);

        $token = 'locale-test-token';
        $this->withSession(['_token' => $token])
            ->post('/locale', ['locale' => 'en', '_token' => $token], ['X-CSRF-TOKEN' => $token])
            ->assertRedirect();

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('Auth/Login')
                ->where('locale', 'en')
            );
    }

    public function test_inertia_locale_switcher_toggles_reliably_between_id_and_en(): void
    {
        $token = 'toggle-token';

        // Switch to EN with explicit redirect path (simulating Inertia visit)
        $resEn = $this->withSession(['_token' => $token])
            ->post('/locale', [
                'locale' => 'en',
                'redirect' => '/login',
                '_token' => $token,
            ], [
                'X-CSRF-TOKEN' => $token,
                'X-Inertia' => 'true',
            ]);

        $resEn->assertStatus(303)
            ->assertRedirect('/login')
            ->assertCookie('kala_locale', 'en');

        $this->get('/login')
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('locale', 'en'));

        // Switch back to ID
        $resId = $this->withSession(['_token' => $token])
            ->post('/locale', [
                'locale' => 'id',
                'redirect' => '/login',
                '_token' => $token,
            ], [
                'X-CSRF-TOKEN' => $token,
                'X-Inertia' => 'true',
            ]);

        $resId->assertStatus(303)
            ->assertRedirect('/login')
            ->assertCookie('kala_locale', 'id');

        $this->get('/login')
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('locale', 'id'));
    }

    public function test_frontend_i18n_json_dictionaries_have_full_key_parity(): void
    {
        $flatten = static function (array $arr, string $prefix = '') use (&$flatten): array {
            $keys = [];
            foreach ($arr as $k => $v) {
                $full = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                if (is_array($v)) {
                    $keys = array_merge($keys, $flatten($v, $full));
                } else {
                    $keys[] = $full;
                }
            }
            sort($keys);
            return $keys;
        };

        $id = json_decode(file_get_contents(resource_path('js/i18n/id.json')), true, 512, JSON_THROW_ON_ERROR);
        $en = json_decode(file_get_contents(resource_path('js/i18n/en.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($flatten($id), $flatten($en), 'Frontend id.json and en.json must have identical keys.');
    }

    public function test_housekeeping_role_cannot_bypass_finance_channel_or_guest_routes(): void
    {
        $tenant = Tenant::create(['name' => 'RBAC Audit Villa', 'slug' => 'rbac-audit-villa']);
        Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'RBAC Villa',
            'code' => 'RBA',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);

        \App\Services\Security\RbacSetupService::sync();

        $hkUser = User::factory()->create(['tenant_id' => $tenant->id]);
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $hkUser->assignRole('housekeeping');

        $this->actingAs($hkUser)->get('/housekeeping')->assertOk();
        $this->actingAs($hkUser)->get('/cash-audit')->assertForbidden();
        $this->actingAs($hkUser)->get('/channels')->assertForbidden();
        $this->actingAs($hkUser)->get('/reports/analytics')->assertForbidden();
        $this->actingAs($hkUser)->get('/guests')->assertForbidden();
        $this->actingAs($hkUser)->get('/rates')->assertForbidden();
        $this->actingAs($hkUser)->get('/settings')->assertForbidden();
    }
}
