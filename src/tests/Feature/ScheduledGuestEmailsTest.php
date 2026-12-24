<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Mail\PostStayMail;
use App\Mail\PreArrivalMail;
use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\GuestEmail;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C9.2: the property can send each guest a note a few days before arrival and a thank-you after
 * the stay, in its own words. The scheduler sends each one once per booking, retries a failed one
 * a few times, and logs every attempt like any other guest email.
 */
class ScheduledGuestEmailsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'scheduled-email-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $ratePlan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Scheduled Co', 'slug' => 'kala-sched-' . Str::random(4), 'status' => 'active']);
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
        foreach (['L02', 'L03', 'L04'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id,
                'room_number' => $number,
                'is_active' => true,
            ]);
        }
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

    private function book(string $checkIn, string $checkOut, string $email = 'wayan@guest.test')
    {
        $this->app['auth']->forgetGuards();

        return $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN,
                'room_type_id' => $this->roomType->id,
                'rate_plan_id' => $this->ratePlan->id,
                'check_in_date' => $checkIn,
                'check_out_date' => $checkOut,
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

    private function saveSettings(User $user, array $data)
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/settings/guest-emails', ['_token' => self::TOKEN] + $data, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** @return array<string, mixed> */
    private function settings(array $overrides = []): array
    {
        return array_merge([
            'pre_arrival_email_enabled' => true,
            'pre_arrival_days' => 2,
            'pre_arrival_message' => "We look forward to welcoming you.\nOur driver can pick you up from the airport.",
            'post_stay_email_enabled' => true,
            'post_stay_message' => 'Thank you for staying with us. We hope to see you again.',
        ], $overrides);
    }

    private function enable(array $overrides = []): void
    {
        $this->property->forceFill($this->settings($overrides))->save();
    }

    public function test_a_new_property_sends_nothing_until_switched_on(): void
    {
        Mail::fake();
        $fresh = $this->property->fresh();
        $this->assertFalse($fresh->pre_arrival_email_enabled);
        $this->assertFalse($fresh->post_stay_email_enabled);
        $this->assertSame(2, $fresh->pre_arrival_days);

        $this->book('2026-12-07', '2026-12-09')->assertRedirect();
        $this->artisan('pms:send-guest-emails')->assertSuccessful();

        Mail::assertNotSent(PreArrivalMail::class);
    }

    public function test_the_owner_sets_the_guest_emails(): void
    {
        $owner = $this->staff('owner');

        $this->saveSettings($owner, $this->settings())->assertSessionHasNoErrors()->assertSessionHas('success');

        $fresh = $this->property->fresh();
        $this->assertTrue($fresh->pre_arrival_email_enabled);
        $this->assertSame(2, $fresh->pre_arrival_days);
        $this->assertSame("We look forward to welcoming you.\nOur driver can pick you up from the airport.", $fresh->pre_arrival_message);
        $this->assertTrue($fresh->post_stay_email_enabled);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'property.guest_emails_updated')->count());

        $this->saveSettings($owner, $this->settings(['pre_arrival_days' => 0]))->assertSessionHasErrors('pre_arrival_days');
        $this->saveSettings($owner, $this->settings(['pre_arrival_days' => 15]))->assertSessionHasErrors('pre_arrival_days');
        $this->saveSettings($owner, $this->settings(['post_stay_message' => str_repeat('a', 2001)]))->assertSessionHasErrors('post_stay_message');
        $this->saveSettings($this->staff('manager'), $this->settings())->assertForbidden();

        $this->actingAs($owner)->withSession(['active_property_id' => $this->property->id])
            ->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('guestEmailSettings.pre_arrival_email_enabled', true)
                ->where('guestEmailSettings.pre_arrival_days', 2));
    }

    public function test_guests_arriving_in_the_set_number_of_days_get_the_note_once(): void
    {
        Mail::fake();
        $this->enable();
        $this->book('2026-12-07', '2026-12-09')->assertRedirect();
        $arriving = $this->reservation();
        $this->book('2026-12-08', '2026-12-09', 'later@guest.test')->assertRedirect();
        $this->book('2026-12-07', '2026-12-08', 'cancelled@guest.test')->assertRedirect();
        $this->reservation()->forceFill(['status' => 'cancelled'])->save();

        $this->artisan('pms:send-guest-emails')->assertSuccessful();
        $this->artisan('pms:send-guest-emails')->assertSuccessful();

        Mail::assertSent(PreArrivalMail::class, 1);
        Mail::assertSent(PreArrivalMail::class, function (PreArrivalMail $mail) use ($arriving): bool {
            $html = $mail->render();
            $text = view($mail->content()->text, $mail->buildViewData())->render();

            return $mail->hasTo('wayan@guest.test')
                && $mail->reservation->is($arriving)
                && str_contains($html, $arriving->confirmation_code)
                && str_contains($html, 'Our driver can pick you up from the airport.')
                && str_contains($html, 'Check-in from 14:00')
                && str_contains($text, 'Our driver can pick you up from the airport.');
        });

        $log = GuestEmail::withoutGlobalScopes()->where('kind', 'pre_arrival')->sole();
        $this->assertSame($arriving->id, (int) $log->reservation_id);
        $this->assertSame('sent', $log->status);
        $this->assertNull($log->sent_by);
    }

    public function test_guests_who_left_get_the_thank_you_once(): void
    {
        Mail::fake();
        $this->enable(['pre_arrival_email_enabled' => false]);
        $this->book('2026-12-07', '2026-12-09')->assertRedirect();
        $left = $this->reservation();
        $left->forceFill(['status' => 'checked_out', 'check_in_date' => '2026-12-03', 'check_out_date' => '2026-12-05'])->save();
        $this->book('2026-12-07', '2026-12-09', 'old@guest.test')->assertRedirect();
        $this->reservation()->forceFill(['status' => 'checked_out', 'check_in_date' => '2026-11-20', 'check_out_date' => '2026-11-22'])->save();
        $this->book('2026-12-07', '2026-12-09', 'inhouse@guest.test')->assertRedirect();
        $this->reservation()->forceFill(['status' => 'checked_in', 'check_in_date' => '2026-12-04'])->save();

        $this->artisan('pms:send-guest-emails')->assertSuccessful();
        $this->artisan('pms:send-guest-emails')->assertSuccessful();

        Mail::assertNotSent(PreArrivalMail::class);
        Mail::assertSent(PostStayMail::class, 1);
        Mail::assertSent(PostStayMail::class, fn (PostStayMail $mail): bool => $mail->hasTo('wayan@guest.test')
            && $mail->reservation->is($left)
            && str_contains($mail->render(), 'We hope to see you again.'));
        $this->assertSame(1, GuestEmail::withoutGlobalScopes()->where('kind', 'post_stay')->count());
    }

    public function test_a_failed_note_is_tried_again_but_not_forever(): void
    {
        $this->enable(['post_stay_email_enabled' => false]);
        Mail::fake();
        $this->book('2026-12-07', '2026-12-09')->assertRedirect();

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));
        foreach (range(1, 5) as $run) {
            $this->artisan('pms:send-guest-emails')->assertSuccessful();
        }

        $this->assertSame(3, GuestEmail::withoutGlobalScopes()->where('kind', 'pre_arrival')->where('status', 'failed')->count());
    }

    public function test_guests_without_email_or_erased_and_other_properties_are_left_alone(): void
    {
        Mail::fake();
        $this->enable();

        $this->book('2026-12-07', '2026-12-09', 'erased@guest.test')->assertRedirect();
        $this->reservation()->primaryGuest()->withoutGlobalScopes()->first()->forceFill(['anonymized_at' => now()])->save();

        $this->book('2026-12-07', '2026-12-09', 'noemail@guest.test')->assertRedirect();
        $this->reservation()->primaryGuest()->withoutGlobalScopes()->first()->forceFill(['email' => null])->save();

        // A property of the same group that never switched the notes on.
        $other = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Quiet',
            'code' => 'QUI' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-05',
        ]);
        $this->book('2026-12-07', '2026-12-09', 'quiet@guest.test')->assertRedirect();
        $this->reservation()->forceFill(['property_id' => $other->id])->save();

        $this->artisan('pms:send-guest-emails')->assertSuccessful();

        Mail::assertNotSent(PreArrivalMail::class);
        $this->assertSame(0, GuestEmail::withoutGlobalScopes()->where('kind', 'pre_arrival')->count());
    }

    public function test_the_scheduler_runs_it_every_hour(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) ($event->command ?? ''), 'pms:send-guest-emails'));

        $this->assertNotNull($event, 'Expected pms:send-guest-emails to be scheduled.');
        $this->assertSame('0 * * * *', $event->expression);
    }
}
