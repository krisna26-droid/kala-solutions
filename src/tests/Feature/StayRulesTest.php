<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Mail\DirectBookingConfirmationMail;
use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C10.2: the owner records the property's stay rules once (check-in and check-out times, how late
 * a guest may stay and what that costs, children, pets and house rules). Guests see them before
 * they book, on their confirmation and in the confirmation email; the desk gets the usual late
 * check-out fee filled in.
 */
class StayRulesTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'stay-rules-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $ratePlan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Rules Co', 'slug' => 'kala-rules-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Amed',
            'code' => 'AMD' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'BUN',
            'name' => 'Beach Bungalow',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
        Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'room_number' => 'B01',
            'is_active' => true,
        ]);
        $this->ratePlan = RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'code' => 'BAR',
            'name' => 'Room Only',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);
        // Pay at the property, so booking needs no payment gateway.
        BookingPolicy::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'name' => 'Pay at property',
            'free_cancellation_days' => 3,
            'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'full_stay',
            'deposit_type' => 'none',
            'is_default' => true,
        ]);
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

    /** @param  array<string, mixed>  $data */
    private function save(User $user, array $data)
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/settings/stay-rules', ['_token' => self::TOKEN] + $data, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** @return array<string, mixed> */
    private function rules(array $overrides = []): array
    {
        return array_merge([
            'check_in_time' => '15:00',
            'check_out_time' => '11:00',
            'late_check_out_until' => '16:00',
            'late_check_out_fee_minor' => 250_000,
            'children_allowed' => true,
            'pets_allowed' => false,
            'house_rules' => 'Quiet hours after 22:00. No smoking inside the bungalows.',
        ], $overrides);
    }

    private function checkout(): Reservation
    {
        $this->app['auth']->forgetGuards();
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN,
                'room_type_id' => $this->roomType->id,
                'rate_plan_id' => $this->ratePlan->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'adults' => 2,
                'first_name' => 'Ketut',
                'last_name' => 'Ayu',
                'email' => 'ketut@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    public function test_a_new_property_starts_with_usual_rules(): void
    {
        $this->assertSame([
            'check_in_time' => '14:00',
            'check_out_time' => '12:00',
            'late_check_out_until' => null,
            'late_check_out_fee_minor' => null,
            'children_allowed' => true,
            'pets_allowed' => false,
            'house_rules' => null,
        ], $this->property->fresh()->stayRules());
    }

    public function test_the_owner_records_the_stay_rules(): void
    {
        $owner = $this->staff('owner');

        $this->save($owner, $this->rules())->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame($this->rules(), $this->property->fresh()->stayRules());
        $audit = AuditLog::withoutGlobalScopes()->where('action', 'property.stay_rules_updated')->sole();
        $this->assertSame($owner->id, (int) $audit->actor_id);
        $this->assertEqualsCanonicalizing(
            ['check_in_time', 'check_out_time', 'late_check_out_until', 'late_check_out_fee_minor', 'house_rules'],
            $audit->metadata['fields'],
        );

        // Saving the same rules again changes nothing and logs nothing.
        $this->save($owner, $this->rules())->assertSessionHasNoErrors();
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'property.stay_rules_updated')->count());

        // Late check-out can be switched off again.
        $this->save($owner, $this->rules(['late_check_out_until' => null, 'late_check_out_fee_minor' => null]))->assertSessionHasNoErrors();
        $this->assertNull($this->property->fresh()->late_check_out_until);
        $this->assertNull($this->property->fresh()->late_check_out_fee_minor);
    }

    public function test_odd_rules_are_refused(): void
    {
        $owner = $this->staff('owner');

        $this->save($owner, $this->rules(['check_in_time' => '25:00']))->assertSessionHasErrors('check_in_time');
        $this->save($owner, $this->rules(['check_out_time' => '9am']))->assertSessionHasErrors('check_out_time');
        $this->save($owner, $this->rules(['late_check_out_until' => '10:00']))->assertSessionHasErrors('late_check_out_until');
        $this->save($owner, $this->rules(['late_check_out_fee_minor' => -5]))->assertSessionHasErrors('late_check_out_fee_minor');
        $this->save($owner, $this->rules(['house_rules' => str_repeat('a', 2001)]))->assertSessionHasErrors('house_rules');

        $this->assertSame('14:00', $this->property->fresh()->check_in_time);
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('action', 'property.stay_rules_updated')->count());
    }

    public function test_only_the_owner_changes_the_rules(): void
    {
        $this->save($this->staff('manager'), $this->rules())->assertForbidden();
        $this->save($this->staff('front_desk'), $this->rules())->assertForbidden();
        $this->assertSame('14:00', $this->property->fresh()->check_in_time);
    }

    public function test_settings_shows_the_rules(): void
    {
        $owner = $this->staff('owner');
        $this->save($owner, $this->rules());

        $this->actingAs($owner)->withSession(['active_property_id' => $this->property->id])
            ->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('stayRules.check_in_time', '15:00')
                ->where('stayRules.late_check_out_fee_minor', 250_000)
                ->where('stayRules.pets_allowed', false));
    }

    public function test_guests_see_the_rules_before_and_after_booking(): void
    {
        $this->save($this->staff('owner'), $this->rules(['pets_allowed' => true]));
        $this->app['auth']->forgetGuards();

        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('property.stay_rules.check_in_time', '15:00')
                ->where('property.stay_rules.check_out_time', '11:00')
                ->where('property.stay_rules.pets_allowed', true)
                ->where('property.stay_rules.house_rules', 'Quiet hours after 22:00. No smoking inside the bungalows.'));

        $reservation = $this->checkout();

        $this->get("/book/{$this->property->code}/confirmation/{$reservation->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('property.stay_rules.check_in_time', '15:00')
                ->where('property.stay_rules.late_check_out_until', '16:00'));
    }

    public function test_the_confirmation_email_states_the_rules_safely(): void
    {
        $this->save($this->staff('owner'), $this->rules(['house_rules' => 'No <b>parties</b> & no loud music.']));
        $this->checkout();

        Mail::assertSent(DirectBookingConfirmationMail::class, function (DirectBookingConfirmationMail $mail): bool {
            $html = $mail->render();
            $text = view($mail->content()->text, $mail->buildViewData())->render();

            return str_contains($html, 'Check-in from 15:00')
                && str_contains($html, 'Check-out by 11:00')
                && str_contains($html, 'Late check-out until 16:00: IDR 250,000')
                && str_contains($html, 'No &lt;b&gt;parties&lt;/b&gt; &amp; no loud music.')
                && ! str_contains($html, '<b>parties</b>')
                && str_contains($text, 'Check-in from 15:00')
                && str_contains($text, 'Pets: not allowed')
                && str_contains($text, 'No <b>parties</b> & no loud music.');
        });
    }

    public function test_the_desk_gets_the_usual_late_check_out_fee(): void
    {
        $this->save($this->staff('owner'), $this->rules());
        $reservation = $this->checkout();
        $reservation->forceFill(['status' => 'checked_in'])->save();

        $this->actingAs($this->staff('front_desk'))
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-out")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('late_check_out.until', '16:00')
                ->where('late_check_out.fee_minor', 250_000)
                ->where('late_check_out.check_out_time', '11:00'));
    }
}
