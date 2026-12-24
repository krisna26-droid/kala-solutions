<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Operations\FrontDeskService;
use App\Services\Pricing\RateRestrictionService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Sign-in, access refusals, front desk refusals, rate restrictions, report ranges and the
 * remaining staff screens answer in the language the staff member picked.
 */
class AccessAndOperationsMessagesLanguageTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'access-lang-token';

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Access', 'slug' => 'kala-access-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Access',
            'code' => 'ACC' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function login(string $email, string $password, string $locale)
    {
        return $this->withSession(['_token' => self::TOKEN, 'locale' => $locale])
            ->post('/login', ['_token' => self::TOKEN, 'email' => $email, 'password' => $password], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_sign_in_speaks_the_chosen_language(): void
    {
        $user = new User;
        $user->forceFill(['tenant_id' => $this->tenant->id, 'name' => 'Desk', 'email' => 'desk@kala.test', 'password' => Hash::make('right-password')])->save();

        $this->login('desk@kala.test', 'wrong', 'en')->assertSessionHasErrors(['email' => 'The email or password is not correct.']);
        $this->login('desk@kala.test', 'wrong', 'id')->assertSessionHasErrors(['email' => 'Email atau password tidak sesuai.']);

        foreach (range(1, 5) as $ignored) {
            $this->login('desk@kala.test', 'wrong', 'en');
        }
        $this->login('desk@kala.test', 'wrong', 'en')->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many sign-in attempts. Try again in', (string) session('errors')->first('email'));
        $this->login('desk@kala.test', 'wrong', 'id')->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Terlalu banyak percobaan login. Coba lagi dalam', (string) session('errors')->first('email'));
    }

    public function test_access_refusals_speak_the_chosen_language(): void
    {
        $housekeeper = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'housekeeping');

        $this->actingAs($housekeeper)
            ->withSession(['active_property_id' => $this->property->id, 'locale' => 'id'])
            ->get('/settings')
            ->assertForbidden()
            ->assertSee('Anda tidak punya akses ke modul ini');

        $this->actingAs($housekeeper)
            ->withSession(['active_property_id' => $this->property->id, 'locale' => 'en'])
            ->get('/settings')
            ->assertForbidden()
            ->assertSee('You do not have access to this module');
    }

    public function test_report_ranges_speak_the_chosen_language(): void
    {
        $owner = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'owner');

        $this->actingAs($owner)
            ->withSession(['active_property_id' => $this->property->id, 'locale' => 'id'])
            ->get('/reports/finance?from=2026-01-01&to=2026-12-10')
            ->assertSessionHasErrors(['from' => 'Rentang tanggal paling panjang 92 hari.']);
    }

    public function test_front_desk_and_rate_refusals_speak_the_chosen_language(): void
    {
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);

        $reservation = app(TenantContext::class)->runAs($this->tenant, function () use ($type): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => 'Lang']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => 'ACC-1',
                'primary_guest_id' => $guest->id,
                'status' => 'confirmed',
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
            ]);
            ReservationRoom::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'reservation_id' => $reservation->id,
                'room_type_id' => $type->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'status' => 'active',
            ]);

            return $reservation;
        });

        $checkIn = function (string $locale) use ($reservation): string {
            App::setLocale($locale);
            try {
                app(TenantContext::class)->runAs($this->tenant, fn () => app(FrontDeskService::class)->checkIn($reservation, 0));
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }

            return '';
        };
        $this->assertSame('Assign a room before check-in.', $checkIn('en'));
        $this->assertSame('Tetapkan kamar sebelum check-in.', $checkIn('id'));

        $plan = RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $type->id,
            'code' => 'BAR',
            'name' => 'Room Only',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => false,
        ]);
        $restriction = function (string $locale) use ($plan): string {
            App::setLocale($locale);
            try {
                app(TenantContext::class)->runAs($this->tenant, fn () => app(RateRestrictionService::class)->quoteStay($plan, '2026-12-10', '2026-12-12'));
            } catch (\DomainException $e) {
                return $e->getMessage();
            }

            return '';
        };
        $this->assertSame('This rate plan is not active.', $restriction('en'));
        $this->assertSame('Rate plan ini tidak aktif.', $restriction('id'));
    }
}
