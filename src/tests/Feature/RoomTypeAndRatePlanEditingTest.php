<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Room types and rate plans could only be created: a typo in a name or a price, a plan that should
 * stop selling, or a room type the hotel no longer offers could not be fixed from the app, and a
 * duplicate code or room number crashed the page instead of saying so. Staff who manage rates can
 * now edit and deactivate both; a deactivated type or plan is no longer sold anywhere, including a
 * crafted booking-engine checkout.
 */
class RoomTypeAndRatePlanEditingTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'rates-edit-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private Room $room;

    private RatePlan $bar;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Rates Co', 'slug' => 'kala-rates-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Sanur',
            'code' => 'RT' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Delux Room',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
        $this->room = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'room_number' => '101',
            'is_active' => true,
        ]);
        $this->bar = RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'code' => 'BAR-DLX',
            'name' => 'Best Available Rate',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);
        app(TenantContext::class)->runAs($this->tenant, fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

        $this->owner = $this->staff('owner');
    }

    private function staff(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    private function send(User $user, string $uri, array $payload = [])
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function bookingEngineOffers(): array
    {
        $response = $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")->assertOk();

        return $response->viewData('page')['props']['offers'];
    }

    private function engineCheckout(?int $ratePlanId)
    {
        return $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", array_filter([
                '_token' => self::TOKEN,
                'room_type_id' => $this->deluxe->id,
                'rate_plan_id' => $ratePlanId,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'adults' => 2,
                'first_name' => 'Made',
                'last_name' => 'Engine',
                'email' => 'made@guest.test',
            ], fn ($v) => $v !== null), ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_a_room_type_is_edited_but_keeps_its_code(): void
    {
        $this->send($this->owner, "/rates/room-types/{$this->deluxe->id}", [
            'code' => 'XXX',
            'name' => 'Deluxe Garden Room',
            'max_occupancy' => 3,
            'base_rate_minor' => 1_250_000,
            'description' => 'Garden view, king bed, rain shower.',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $type = RoomType::withoutGlobalScopes()->findOrFail($this->deluxe->id);
        $this->assertSame('DLX', $type->code);
        $this->assertSame('Deluxe Garden Room', $type->name);
        $this->assertSame(3, (int) $type->max_occupancy);
        $this->assertSame(1_250_000, (int) $type->base_rate_minor);
        $this->assertSame('Garden view, king bed, rain shower.', $type->description);
    }

    public function test_duplicate_codes_and_room_numbers_are_refused_politely(): void
    {
        $this->send($this->owner, '/rates/room-types', ['code' => 'dlx', 'name' => 'Copy', 'max_occupancy' => 2, 'base_rate_minor' => 900_000])
            ->assertSessionHasErrors('code');
        $this->send($this->owner, '/rates/rooms', ['room_type_id' => $this->deluxe->id, 'room_number' => '101'])
            ->assertSessionHasErrors('room_number');
        $this->send($this->owner, '/rates/plans', [
            'room_type_id' => $this->deluxe->id, 'code' => 'bar-dlx', 'name' => 'Copy', 'meal_plan' => 'BB',
            'base_rate_minor' => 900_000, 'base_occupancy' => 2, 'extra_person_rate_minor' => 0,
        ])->assertSessionHasErrors('code');

        $this->assertSame(1, RoomType::withoutGlobalScopes()->where('property_id', $this->property->id)->count());
        $this->assertSame(1, Room::withoutGlobalScopes()->where('property_id', $this->property->id)->count());
        $this->assertSame(1, RatePlan::withoutGlobalScopes()->where('property_id', $this->property->id)->count());
    }

    public function test_a_room_type_with_active_rooms_cannot_be_deactivated(): void
    {
        $this->send($this->owner, "/rates/room-types/{$this->deluxe->id}/toggle")->assertSessionHasErrors('room_type');
        $this->assertTrue((bool) RoomType::withoutGlobalScopes()->whereKey($this->deluxe->id)->value('is_active'));

        $this->send($this->owner, "/rates/rooms/{$this->room->id}/toggle")->assertSessionHasNoErrors();
        $this->send($this->owner, "/rates/room-types/{$this->deluxe->id}/toggle")->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertFalse((bool) RoomType::withoutGlobalScopes()->whereKey($this->deluxe->id)->value('is_active'));
    }

    public function test_a_deactivated_room_type_is_not_offered_anywhere(): void
    {
        $this->send($this->owner, "/rates/rooms/{$this->room->id}/toggle");
        $this->send($this->owner, "/rates/room-types/{$this->deluxe->id}/toggle")->assertSessionHasNoErrors();

        $this->assertSame([], $this->bookingEngineOffers());
        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/reservations')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('roomTypes', 0));
        $this->engineCheckout($this->bar->id)->assertNotFound();
        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
    }

    public function test_a_rate_plan_is_edited_but_keeps_its_code_and_room_type(): void
    {
        $this->send($this->owner, "/rates/plans/{$this->bar->id}", [
            'code' => 'CHANGED',
            'name' => 'Bed & Breakfast',
            'meal_plan' => 'BB',
            'base_rate_minor' => 1_150_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 250_000,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $plan = RatePlan::withoutGlobalScopes()->findOrFail($this->bar->id);
        $this->assertSame('BAR-DLX', $plan->code);
        $this->assertSame((int) $this->deluxe->id, (int) $plan->room_type_id);
        $this->assertSame('Bed & Breakfast', $plan->name);
        $this->assertSame('BB', $plan->meal_plan);
        $this->assertSame(1_150_000, (int) $plan->base_rate_minor);
        $this->assertSame(250_000, (int) $plan->extra_person_rate_minor);
    }

    public function test_a_deactivated_rate_plan_stops_selling_even_through_a_crafted_checkout(): void
    {
        $this->send($this->owner, "/rates/plans/{$this->bar->id}/toggle")->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse((bool) RatePlan::withoutGlobalScopes()->whereKey($this->bar->id)->value('is_active'));

        // Its room type has no other plan: it is not sold at the bare base rate either.
        $this->assertSame([], $this->bookingEngineOffers());
        $this->engineCheckout($this->bar->id)->assertSessionHas('error');
        $this->engineCheckout(null)->assertSessionHas('error');
        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());

        $this->send($this->owner, "/rates/plans/{$this->bar->id}/toggle")->assertSessionHasNoErrors();
        $this->assertCount(1, $this->bookingEngineOffers());
    }

    public function test_front_desk_cannot_change_room_types_or_plans(): void
    {
        $frontDesk = $this->staff('front_desk');

        $this->send($frontDesk, "/rates/room-types/{$this->deluxe->id}", ['name' => 'Hacked', 'max_occupancy' => 2, 'base_rate_minor' => 1])->assertForbidden();
        $this->send($frontDesk, "/rates/plans/{$this->bar->id}/toggle")->assertForbidden();

        $this->assertSame('Delux Room', RoomType::withoutGlobalScopes()->whereKey($this->deluxe->id)->value('name'));
    }

    public function test_rates_page_lists_what_can_be_edited(): void
    {
        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/rates')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Rates/Index')
                ->where('roomTypes.0.is_active', true)
                ->where('roomTypes.0.description', null)
                ->where('roomTypes.0.active_rooms_count', 1)
                ->where('ratePlans.0.is_active', true));
    }
}
