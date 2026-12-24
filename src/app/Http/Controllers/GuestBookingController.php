<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\DateChangeRefused;
use App\Mail\DirectBookingCancellationMail;
use App\Mail\DirectBookingDateChangeMail;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\GuestDateChangeService;
use App\Services\Operations\FrontDeskService;
use App\Support\PublicBookingSummary;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use App\Services\Guests\GuestMailer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;

/**
 * C8.4: a guest managing their own booking. The confirmation code alone never opens it, because
 * staff, invoices and phone calls share that code: the guest proves the booking is theirs with
 * the email they booked with, or follows the signed link from their confirmation email.
 */
class GuestBookingController extends Controller
{
    /** How long a link from the lookup form stays valid. */
    private const LOOKUP_LINK_HOURS = 2;

    /** The emailed link works until this many days after check-out. */
    private const EMAIL_LINK_DAYS_AFTER_CHECKOUT = 30;

    private const DATE_RULES = [
        'check_in_date' => ['required', 'date_format:Y-m-d'],
        'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
    ];

    private const NOT_FOUND = 'We could not find a booking with that confirmation code and email.';

    /** Recorded on the reservation's audit trail when the guest cancels. */
    public const CANCEL_REASON = 'Cancelled by the guest online';

    /** Only bookings made on this booking engine are cancelled by the guest; others go to the property. */
    private const SELF_SERVICE_SOURCE = 'booking_engine';

    public function lookupForm(string $propertyCode): Response
    {
        [, $property] = $this->resolve($propertyCode);

        return Inertia::render('Public/ManageLookup', [
            'property' => ['name' => $property->name, 'code' => $property->code],
        ]);
    }

    public function lookup(Request $request, string $propertyCode, TenantContext $tenantContext): RedirectResponse
    {
        [$tenant, $property] = $this->resolve($propertyCode);

        $data = $request->validate([
            'confirmation_code' => ['required', 'string', 'max:40'],
            'email' => ['required', 'email', 'max:190'],
        ]);
        $code = strtoupper(trim($data['confirmation_code']));
        $email = mb_strtolower(trim($data['email']));

        $reservation = $tenantContext->runAs($tenant, fn (): ?Reservation => Reservation::query()
            ->with('primaryGuest')
            ->where('property_id', $property->id)
            ->where('confirmation_code', $code)
            ->first());

        $guestEmail = mb_strtolower(trim((string) $reservation?->primaryGuest?->email));
        // One answer for an unknown code and a wrong email, so the form reveals nothing.
        if ($reservation === null || $guestEmail === '' || ! hash_equals($guestEmail, $email)) {
            return back()->withErrors(['confirmation_code' => self::NOT_FOUND])->onlyInput('confirmation_code', 'email');
        }

        return redirect(self::manageUrl($property, $reservation, CarbonImmutable::now()->addHours(self::LOOKUP_LINK_HOURS), absolute: false));
    }

    /** Reached only through a signed link (route middleware `signed:relative`). */
    public function show(string $propertyCode, string $confirmationCode, TenantContext $tenantContext): Response
    {
        [$tenant, $property] = $this->resolve($propertyCode);

        return $tenantContext->runAs($tenant, function () use ($property, $confirmationCode): Response {
            $reservation = Reservation::query()
                ->where('property_id', $property->id)
                ->where('confirmation_code', $confirmationCode)
                ->firstOrFail();

            return Inertia::render('Public/ManageBooking', PublicBookingSummary::for($property, $reservation) + [
                'cancellation' => $this->cancellation($property, $reservation),
                'date_change' => $this->dateChange($property, $reservation),
            ]);
        });
    }

    /**
     * The guest cancels from the manage page (signed). The terms copied onto the booking decide
     * the fee, exactly as when staff cancel; a fee is never waived here.
     */
    public function cancel(Request $request, string $propertyCode, string $confirmationCode, TenantContext $tenantContext, FrontDeskService $frontDesk): RedirectResponse
    {
        [$tenant, $property] = $this->resolve($propertyCode);
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Please confirm that you want to cancel this booking.']);

        return $tenantContext->runAs($tenant, function () use ($property, $confirmationCode, $frontDesk): RedirectResponse {
            $reservation = Reservation::query()
                ->with('primaryGuest')
                ->where('property_id', $property->id)
                ->where('confirmation_code', $confirmationCode)
                ->firstOrFail();

            $refusal = $this->refusal($property, $reservation);
            if ($refusal !== null) {
                return back()->withErrors(['cancel' => self::refusalMessage($refusal, $property)]);
            }

            try {
                $frontDesk->cancel($reservation, null, self::CANCEL_REASON);
            } catch (\RuntimeException) {
                // Someone changed the booking in the meantime (staff checked it in, or a second click).
                return back()->withErrors(['cancel' => self::refusalMessage('status', $property)]);
            }

            $cancelled = $reservation->fresh(['primaryGuest']);
            $fee = $this->postedCancellationFee($cancelled);
            $paid = max(0, ReservationTotals::for($cancelled)['paid_minor']);

            $email = (string) $cancelled->primaryGuest?->email;
            if ($email !== '') {
                app(GuestMailer::class)->send($property, $cancelled, $email, 'cancellation', new DirectBookingCancellationMail(
                    property: $property,
                    reservation: $cancelled,
                    feeMinor: $fee,
                    paidMinor: $paid,
                    refundDueMinor: max(0, $paid - $fee),
                    owedMinor: max(0, $fee - $paid),
                    manageUrl: self::manageUrl($property, $cancelled),
                ));
            }

            return redirect(self::manageUrl($property, $cancelled, CarbonImmutable::now()->addHours(self::LOOKUP_LINK_HOURS), absolute: false))
                ->with('success', "Booking {$cancelled->confirmation_code} has been cancelled.");
        });
    }

    /** What moving the booking to other dates would cost (signed). Nothing is changed. */
    public function quoteDates(Request $request, string $propertyCode, string $confirmationCode, TenantContext $tenantContext, GuestDateChangeService $dates): JsonResponse
    {
        [$tenant, $property] = $this->resolve($propertyCode);
        $data = $request->validate(self::DATE_RULES);

        return $tenantContext->runAs($tenant, function () use ($property, $confirmationCode, $dates, $data): JsonResponse {
            $reservation = $this->findReservation($property, $confirmationCode);

            try {
                return response()->json($dates->quote(
                    $property,
                    $reservation,
                    CarbonImmutable::parse($data['check_in_date']),
                    CarbonImmutable::parse($data['check_out_date']),
                ));
            } catch (DateChangeRefused $e) {
                return response()->json(['reason' => $e->reason, 'message' => $e->getMessage()], 422);
            }
        });
    }

    /**
     * The guest confirms the dates they were quoted (signed). The change goes through only while
     * the total is still the one they saw; the deposit difference gets a new payment link.
     */
    public function changeDates(Request $request, string $propertyCode, string $confirmationCode, TenantContext $tenantContext, GuestDateChangeService $dates): RedirectResponse
    {
        [$tenant, $property] = $this->resolve($propertyCode);
        $data = $request->validate(self::DATE_RULES + [
            'expected_total_minor' => ['required', 'integer', 'min:0'],
        ]);

        return $tenantContext->runAs($tenant, function () use ($property, $confirmationCode, $dates, $data): RedirectResponse {
            $reservation = $this->findReservation($property, $confirmationCode);
            $back = redirect(self::manageUrl($property, $reservation, CarbonImmutable::now()->addHours(self::LOOKUP_LINK_HOURS), absolute: false));

            try {
                $result = $dates->change(
                    $property,
                    $reservation,
                    CarbonImmutable::parse($data['check_in_date']),
                    CarbonImmutable::parse($data['check_out_date']),
                    (int) $data['expected_total_minor'],
                );
            } catch (DateChangeRefused $e) {
                return $back->withErrors(['dates' => $e->getMessage()]);
            }

            $changed = $reservation->fresh(['primaryGuest']);
            $quote = $result['quote'];

            $email = (string) $changed->primaryGuest?->email;
            if ($email !== '') {
                app(GuestMailer::class)->send($property, $changed, $email, 'date_change', new DirectBookingDateChangeMail(
                    property: $property,
                    reservation: $changed,
                    previousCheckIn: (string) $quote['previous_check_in_date'],
                    previousCheckOut: (string) $quote['previous_check_out_date'],
                    totalMinor: (int) $quote['total_minor'],
                    paidMinor: (int) $quote['paid_minor'],
                    payNowMinor: (int) $quote['pay_now_minor'],
                    paymentUrl: $result['payment']?->checkout_url,
                    freeUntil: $quote['free_until'],
                    manageUrl: self::manageUrl($property, $changed),
                ));
            }

            $back = redirect(self::manageUrl($property, $changed, CarbonImmutable::now()->addHours(self::LOOKUP_LINK_HOURS), absolute: false))
                ->with('success', "Booking {$changed->confirmation_code} now runs from {$quote['check_in_date']} to {$quote['check_out_date']}.");

            return $result['payment_error'] !== null ? $back->with('error', $result['payment_error']) : $back;
        });
    }

    /**
     * Signed link to the guest's manage page. Without an expiry it lasts until a month after
     * check-out, end of that day at the property, which is what the confirmation email carries.
     * The signature covers the path only, so it holds behind the proxy whatever host or scheme
     * the request arrives with.
     */
    public static function manageUrl(Property $property, Reservation $reservation, ?CarbonInterface $expires = null, bool $absolute = true): string
    {
        $expires ??= CarbonImmutable::parse($reservation->check_out_date->toDateString(), $property->timezone ?: 'Asia/Makassar')
            ->addDays(self::EMAIL_LINK_DAYS_AFTER_CHECKOUT)
            ->endOfDay();

        $path = URL::temporarySignedRoute('public.book.manage.show', $expires, [
            'propertyCode' => $property->code,
            'confirmationCode' => $reservation->confirmation_code,
        ], absolute: false);

        return $absolute ? url($path) : $path;
    }

    /**
     * What cancelling would cost today, for the manage page.
     *
     * @return array{allowed: bool, reason: ?string, message: ?string, free: bool, free_until: ?string, fee_minor: int, paid_minor: int, refund_due_minor: int, owed_minor: int, url: ?string}
     */
    private function cancellation(Property $property, Reservation $reservation): array
    {
        $refusal = $this->refusal($property, $reservation);
        $fee = app(BookingPolicyService::class)->cancellationFee($reservation, $this->businessDate($property));
        $feeMinor = $refusal === null ? (int) $fee['amount_minor'] : 0;
        $paid = max(0, ReservationTotals::for($reservation)['paid_minor']);

        $terms = $reservation->policy_snapshot;
        $freeDays = is_array($terms) ? ($terms['free_cancellation_days'] ?? null) : null;

        return [
            'allowed' => $refusal === null,
            'reason' => $refusal,
            'message' => $refusal === null ? null : self::refusalMessage($refusal, $property),
            'free' => $refusal === null && $feeMinor === 0,
            'free_until' => $freeDays === null ? null : $reservation->check_in_date->copy()->subDays((int) $freeDays)->toDateString(),
            'fee_minor' => $feeMinor,
            'paid_minor' => $paid,
            'refund_due_minor' => max(0, $paid - $feeMinor),
            'owed_minor' => max(0, $feeMinor - $paid),
            'url' => $refusal === null ? URL::temporarySignedRoute('public.book.manage.cancel', CarbonImmutable::now()->addHours(self::LOOKUP_LINK_HOURS), [
                'propertyCode' => $property->code,
                'confirmationCode' => $reservation->confirmation_code,
            ], absolute: false) : null,
        ];
    }

    /**
     * Whether the guest can move the booking online, and the signed addresses to do it.
     *
     * @return array<string, mixed>
     */
    private function dateChange(Property $property, Reservation $reservation): array
    {
        $dates = app(GuestDateChangeService::class);
        $reason = $dates->refusal($property, $reservation);
        $sign = fn (string $route): ?string => $reason !== null ? null : URL::temporarySignedRoute($route, CarbonImmutable::now()->addHours(self::LOOKUP_LINK_HOURS), [
            'propertyCode' => $property->code,
            'confirmationCode' => $reservation->confirmation_code,
        ], absolute: false);

        return [
            'allowed' => $reason === null,
            'reason' => $reason,
            'message' => $reason === null ? null : GuestDateChangeService::message($reason, $property),
            'min_check_in' => $this->businessDate($property)->toDateString(),
            'max_nights' => GuestDateChangeService::MAX_NIGHTS,
            'free_until' => $dates->freeUntil($reservation),
            'quote_url' => $sign('public.book.manage.dates.quote'),
            'change_url' => $sign('public.book.manage.dates.change'),
        ];
    }

    private function findReservation(Property $property, string $confirmationCode): Reservation
    {
        return Reservation::query()
            ->with('primaryGuest')
            ->where('property_id', $property->id)
            ->where('confirmation_code', $confirmationCode)
            ->firstOrFail();
    }

    /** Why the guest cannot cancel online, or null when they can. */
    private function refusal(Property $property, Reservation $reservation): ?string
    {
        return match (true) {
            $reservation->status !== 'confirmed' => 'status',
            $reservation->source !== self::SELF_SERVICE_SOURCE => 'source',
            $reservation->check_in_date->toDateString() < $this->businessDate($property)->toDateString() => 'arrived',
            default => null,
        };
    }

    private static function refusalMessage(string $reason, Property $property): string
    {
        return match ($reason) {
            'source' => "This booking was not made on our website. Please contact {$property->name} to cancel it.",
            'arrived' => "The arrival date has passed. Please contact {$property->name}.",
            default => "This booking can no longer be cancelled online. Please contact {$property->name}.",
        };
    }

    private function businessDate(Property $property): CarbonImmutable
    {
        return CarbonImmutable::parse($property->current_business_date->toDateString());
    }

    /** The cancellation fee FrontDeskService actually posted. */
    private function postedCancellationFee(Reservation $reservation): int
    {
        $folios = Folio::query()->where('reservation_id', $reservation->id)->pluck('id');

        return (int) FolioEntry::query()->whereIn('folio_id', $folios)->where('entry_type', 'cancellation_fee')->sum('amount_minor');
    }

    /** @return array{0: Tenant, 1: Property} */
    private function resolve(string $propertyCode): array
    {
        $property = Property::findByPublicCode($propertyCode);
        abort_if(! $property, 404, 'Property not found.');

        $tenant = Tenant::query()->whereKey($property->tenant_id)->where('status', 'active')->first();
        abort_if(! $tenant, 404, 'Property booking engine is currently unavailable.');

        return [$tenant, $property];
    }
}
