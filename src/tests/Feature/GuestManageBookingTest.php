<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Mail\DirectBookingConfirmationMail;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * C8.4 step 1: a guest finds their own booking with the confirmation code and the email they
 * booked with, and gets a signed "manage booking" link; the confirmation email carries the same
 * kind of link. The confirmation code alone never opens it, because staff, invoices and phone
 * calls share that code. A wrong code or email gets one answer, so the form does not reveal
 * which bookings exist, and repeated guesses are throttled.
 */
class GuestManageBookingTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'guest-manage-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Manage', 'slug' => 'kala-mg-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('MG');
        $this->roomType = RoomType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'VIL', 'name' => 'Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR',
        ]);
        foreach (['P01', 'P02'] as $number) {
            Room::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id, 'room_number' => $number, 'is_active' => true,
            ]);
        }
        $this->plan = RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => 'FLEX', 'name' => 'Flexible', 'meal_plan' => 'BB', 'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
        ]);
        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit', 'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co', 'secret_key_encrypted' => 'xnd_development_manage_key',
            'webhook_token_encrypted' => 'manage-webhook-secret', 'is_active' => true,
        ]);
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => 'inv_manage_001', 'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_manage_001',
                'expiry_date' => '2026-12-06T12:00:00.000Z', 'status' => 'PENDING',
            ], 200),
        ]);
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id, 'name' => "Kala {$prefix}", 'code' => $prefix . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-05',
        ]);
    }

    private function book(): Reservation
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN, 'room_type_id' => $this->roomType->id, 'rate_plan_id' => $this->plan->id,
                'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2,
                'first_name' => 'Made', 'last_name' => 'Ayu', 'email' => 'Made.Ayu@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertSessionHasNoErrors();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function lookup(string $code, string $email, ?Property $property = null): TestResponse
    {
        $property ??= $this->property;

        return $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$property->code}/manage", ['_token' => self::TOKEN, 'confirmation_code' => $code, 'email' => $email], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_the_lookup_form_opens_a_signed_manage_page_for_the_right_code_and_email(): void
    {
        $reservation = $this->book();

        $this->get("/book/{$this->property->code}/manage")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/ManageLookup')
                ->where('property.code', $this->property->code));

        // Code and email are matched without regard to case or surrounding spaces.
        $response = $this->lookup('  ' . strtolower($reservation->confirmation_code) . ' ', ' MADE.AYU@GUEST.TEST ');
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString("/book/{$this->property->code}/manage/{$reservation->confirmation_code}?", $location);
        $this->assertStringContainsString('signature=', $location);
        $this->assertStringContainsString('expires=', $location);

        $this->get($location)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/ManageBooking')
                ->where('booking.confirmation_code', $reservation->confirmation_code)
                ->where('booking.guest_name', 'Made Ayu')
                ->where('booking.status', 'confirmed')
                ->where('booking.check_in_date', '2026-12-10')
                ->where('booking.room_type', 'Pool Villa')
                ->where('booking.total_minor', 2_000_000));

        // The link stops working once it expires.
        $this->travel(3)->hours();
        $this->get($location)->assertForbidden();
    }

    public function test_a_wrong_code_or_email_gets_the_same_answer(): void
    {
        $reservation = $this->book();
        $elsewhere = $this->makeProperty('OT');

        $attempts = [
            [$reservation->confirmation_code, 'someone@else.test', null],
            [$this->property->code . '-NOTREAL1', 'made.ayu@guest.test', null],
            [$reservation->confirmation_code, 'made.ayu@guest.test', $elsewhere],
        ];
        foreach ($attempts as [$code, $email, $property]) {
            $response = $this->lookup($code, $email, $property);
            $response->assertSessionHasErrors(['confirmation_code' => 'We could not find a booking with that confirmation code and email.']);
            $this->assertStringNotContainsString('/manage/', (string) $response->headers->get('Location'));
        }

        $this->lookup('', 'not-an-email')->assertSessionHasErrors(['confirmation_code', 'email']);
    }

    public function test_the_manage_page_never_opens_without_a_valid_signature(): void
    {
        $reservation = $this->book();
        $location = (string) $this->lookup($reservation->confirmation_code, 'made.ayu@guest.test')->headers->get('Location');

        $this->get("/book/{$this->property->code}/manage/{$reservation->confirmation_code}")->assertForbidden();
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature=' . str_repeat('0', 64), $location))->assertForbidden();

        // A signature for one booking does not open another.
        $other = $this->book();
        $this->get(str_replace("/manage/{$reservation->confirmation_code}?", "/manage/{$other->confirmation_code}?", $location))->assertForbidden();
    }

    public function test_the_confirmation_email_carries_a_manage_link_that_works(): void
    {
        $reservation = $this->book();

        $manageUrl = null;
        Mail::assertSent(DirectBookingConfirmationMail::class, function (DirectBookingConfirmationMail $mail) use (&$manageUrl, $reservation): bool {
            $manageUrl = $mail->manageUrl;

            return str_contains($mail->manageUrl, "/book/{$this->property->code}/manage/{$reservation->confirmation_code}?");
        });

        $this->get($manageUrl)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/ManageBooking')
                ->where('booking.confirmation_code', $reservation->confirmation_code));

        // The emailed link lasts until a month after check-out.
        $this->travelTo('2027-01-10 12:00:00');
        $this->get($manageUrl)->assertOk();
        $this->travelTo('2027-01-12 12:00:00');
        $this->get($manageUrl)->assertForbidden();
    }

    public function test_repeated_guesses_are_throttled(): void
    {
        $reservation = $this->book();

        for ($i = 0; $i < 10; $i++) {
            $this->lookup($this->property->code . '-GUESS' . $i, 'made.ayu@guest.test')->assertSessionHasErrors('confirmation_code');
        }

        // Even the right code and email wait until the window passes.
        $blocked = $this->lookup($reservation->confirmation_code, 'made.ayu@guest.test');
        $blocked->assertSessionHasErrors(['confirmation_code' => 'Too many attempts. Please try again in a few minutes.']);
        $this->assertStringNotContainsString('/manage/', (string) $blocked->headers->get('Location'));

        $this->travel(11)->minutes();
        $this->assertStringContainsString('/manage/', (string) $this->lookup($reservation->confirmation_code, 'made.ayu@guest.test')->headers->get('Location'));
    }
}
