<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Mail\DirectBookingConfirmationMail;
use App\Models\BookingPolicy;
use App\Models\GuestEmail;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C9.1: every email sent to a guest is written down, with whether it went out. A mail server that
 * refuses never undoes the booking; staff see what failed on the reservation and can send the
 * confirmation again, also for bookings they took by phone or at the desk.
 */
class GuestEmailLogTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'guest-email-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $ratePlan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Mail Co', 'slug' => 'kala-mail-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Lovina',
            'code' => 'LOV' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
        Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'room_number' => 'L01',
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

    private function staff(string $role, ?Tenant $tenant = null): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'name' => ucfirst(str_replace('_', ' ', $role)),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    private function book(string $email = 'wayan@guest.test')
    {
        $this->app['auth']->forgetGuards();

        return $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN,
                'room_type_id' => $this->roomType->id,
                'rate_plan_id' => $this->ratePlan->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'adults' => 2,
                'first_name' => 'Wayan',
                'last_name' => 'Putra',
                'email' => $email,
            ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function reservation(): Reservation
    {
        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function sendConfirmation(User $user, Reservation $reservation)
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/reservations/{$reservation->id}/emails/confirmation", ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_the_booking_confirmation_is_logged_and_listed_on_the_reservation(): void
    {
        Mail::fake();
        $this->book()->assertRedirect();
        $reservation = $this->reservation();

        Mail::assertSent(DirectBookingConfirmationMail::class);
        $log = GuestEmail::withoutGlobalScopes()->sole();
        $this->assertSame($reservation->id, (int) $log->reservation_id);
        $this->assertSame((int) $reservation->primary_guest_id, (int) $log->guest_id);
        $this->assertSame('confirmation', $log->kind);
        $this->assertSame('wayan@guest.test', $log->recipient);
        $this->assertSame('sent', $log->status);
        $this->assertStringContainsString($reservation->confirmation_code, $log->subject);
        $this->assertNull($log->sent_by);

        $this->actingAs($this->staff('front_desk'))
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('emails', 1)
                ->where('emails.0.kind', 'confirmation')
                ->where('emails.0.recipient', 'wayan@guest.test')
                ->where('emails.0.status', 'sent')
                ->where('emails.0.sent_by', null)
                ->has('emails.0.sent_at'));
    }

    public function test_a_mail_server_that_refuses_never_undoes_the_booking(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Connection could not be established with host "smtp.example": timed out'));

        $this->book()->assertRedirect();
        $reservation = $this->reservation();
        $this->assertSame('confirmed', $reservation->status);

        $log = GuestEmail::withoutGlobalScopes()->sole();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('could not be established', $log->error);
    }

    public function test_mail_that_only_goes_to_the_server_log_is_marked_so(): void
    {
        config(['mail.default' => 'log']);
        Mail::fake();

        $this->book()->assertRedirect();

        $this->assertSame('log_only', GuestEmail::withoutGlobalScopes()->sole()->status);
    }

    public function test_staff_send_the_confirmation_again(): void
    {
        Mail::fake();
        $this->book()->assertRedirect();
        $reservation = $this->reservation();
        $desk = $this->staff('front_desk');

        $this->sendConfirmation($desk, $reservation)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        Mail::assertSent(DirectBookingConfirmationMail::class, 2);
        Mail::assertSent(DirectBookingConfirmationMail::class, fn (DirectBookingConfirmationMail $mail): bool => $mail->hasTo('wayan@guest.test')
            && $mail->totalMinor === 2_000_000
            && str_contains($mail->render(), 'Pay at the property'));

        $resent = GuestEmail::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame('confirmation', $resent->kind);
        $this->assertSame($desk->id, (int) $resent->sent_by);
        $this->assertSame(2, GuestEmail::withoutGlobalScopes()->count());
    }

    public function test_a_paid_booking_is_not_told_to_pay_at_the_property(): void
    {
        Mail::fake();
        $this->book()->assertRedirect();
        $reservation = $this->reservation();
        app(TenantContext::class)->runAs($this->tenant, function () use ($reservation): void {
            $folios = app(FolioService::class);
            $folios->recordPayment($folios->getOrCreatePrimaryFolio($reservation), 'edc', 2_000_000, '2026-12-05');
        });

        $this->sendConfirmation($this->staff('front_desk'), $reservation)->assertSessionHasNoErrors();

        Mail::assertSent(DirectBookingConfirmationMail::class, fn (DirectBookingConfirmationMail $mail): bool => $mail->paidMinor === 2_000_000
            && str_contains($mail->render(), 'Paid in full')
            && ! str_contains($mail->render(), 'Pay at the property'));
    }

    public function test_confirmations_go_only_to_a_live_booking_with_an_email_of_this_property(): void
    {
        Mail::fake();
        $this->book()->assertRedirect();
        $reservation = $this->reservation();
        $desk = $this->staff('front_desk');

        $reservation->primaryGuest()->withoutGlobalScopes()->first()->forceFill(['email' => null])->save();
        $this->sendConfirmation($desk, $reservation)->assertSessionHasErrors('email');

        $reservation->primaryGuest()->withoutGlobalScopes()->first()->forceFill(['email' => 'wayan@guest.test'])->save();
        $reservation->forceFill(['status' => 'cancelled'])->save();
        $this->sendConfirmation($desk, $reservation)->assertSessionHasErrors('email');

        $this->sendConfirmation($this->staff('housekeeping'), $reservation)->assertForbidden();

        $other = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Other',
            'code' => 'OTH' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-05',
        ]);
        $this->actingAs($desk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $other->id])
            ->post("/reservations/{$reservation->id}/emails/confirmation", ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertNotFound();

        $this->assertSame(1, GuestEmail::withoutGlobalScopes()->count());
    }
}
