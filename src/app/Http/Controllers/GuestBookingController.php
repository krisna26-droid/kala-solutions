<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Support\PublicBookingSummary;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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

    private const NOT_FOUND = 'We could not find a booking with that confirmation code and email.';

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

            return Inertia::render('Public/ManageBooking', PublicBookingSummary::for($property, $reservation));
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
