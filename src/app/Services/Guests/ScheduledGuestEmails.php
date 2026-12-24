<?php

declare(strict_types=1);

namespace App\Services\Guests;

use App\Http\Controllers\GuestBookingController;
use App\Mail\PostStayMail;
use App\Mail\PreArrivalMail;
use App\Models\GuestEmail;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * C9.2: sends the before-arrival note and the after-stay thank-you of every property that switched
 * them on. Dates follow the property's business date. Each note goes once per booking; a failed
 * one is tried again on later runs, at most MAX_ATTEMPTS times in all.
 */
class ScheduledGuestEmails
{
    public const MAX_ATTEMPTS = 3;

    /** Guests who left up to this many business days ago still get the thank-you. */
    public const POST_STAY_WINDOW_DAYS = 2;

    public function __construct(
        private readonly GuestMailer $mailer,
        private readonly TenantContext $tenants,
    ) {}

    /** @return array{pre_arrival: int, post_stay: int} */
    public function run(?string $propertyCode = null): array
    {
        $sent = ['pre_arrival' => 0, 'post_stay' => 0];

        $properties = Property::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('pre_arrival_email_enabled', true)->orWhere('post_stay_email_enabled', true))
            ->when($propertyCode !== null, fn ($q) => $q->where('code', Property::normalizeCode($propertyCode)))
            ->orderBy('id')
            ->get();

        foreach ($properties as $property) {
            $tenant = Tenant::query()->whereKey($property->tenant_id)->where('status', 'active')->first();
            if ($tenant === null) {
                continue;
            }

            $this->tenants->runAs($tenant, function () use ($property, &$sent): void {
                $businessDate = CarbonImmutable::parse($property->current_business_date)->startOfDay();

                if ($property->pre_arrival_email_enabled) {
                    $arriving = $this->reservations($property, 'confirmed')
                        ->whereDate('check_in_date', $businessDate->addDays((int) $property->pre_arrival_days)->toDateString())
                        ->get();
                    $sent['pre_arrival'] += $this->sendEach($property, $arriving, 'pre_arrival', fn (Reservation $r) => new PreArrivalMail(
                        $property,
                        $r,
                        $property->pre_arrival_message,
                        GuestBookingController::manageUrl($property, $r),
                    ));
                }

                if ($property->post_stay_email_enabled) {
                    $left = $this->reservations($property, 'checked_out')
                        ->whereDate('check_out_date', '>=', $businessDate->subDays(self::POST_STAY_WINDOW_DAYS)->toDateString())
                        ->whereDate('check_out_date', '<=', $businessDate->toDateString())
                        ->get();
                    $sent['post_stay'] += $this->sendEach($property, $left, 'post_stay', fn (Reservation $r) => new PostStayMail(
                        $property,
                        $r,
                        $property->post_stay_message,
                    ));
                }
            });
        }

        return $sent;
    }

    private function reservations(Property $property, string $status)
    {
        return Reservation::query()
            ->where('property_id', $property->id)
            ->where('status', $status)
            ->with('primaryGuest')
            ->orderBy('id');
    }

    /** @param  Collection<int, Reservation>  $reservations */
    private function sendEach(Property $property, Collection $reservations, string $kind, \Closure $mail): int
    {
        $count = 0;

        foreach ($reservations as $reservation) {
            $guest = $reservation->primaryGuest;
            if ($guest === null || blank($guest->email) || $guest->anonymized_at !== null || ! $this->due($reservation, $kind)) {
                continue;
            }

            $log = $this->mailer->send($property, $reservation, (string) $guest->email, $kind, $mail($reservation));
            if ($log->status !== GuestEmail::STATUS_FAILED) {
                $count++;
            }
        }

        return $count;
    }

    /** Not sent yet, and not given up on after repeated failures. */
    private function due(Reservation $reservation, string $kind): bool
    {
        $attempts = GuestEmail::withoutGlobalScopes()
            ->where('reservation_id', $reservation->id)
            ->where('kind', $kind)
            ->pluck('status');

        return ! $attempts->contains(fn (string $status): bool => $status !== GuestEmail::STATUS_FAILED)
            && $attempts->count() < self::MAX_ATTEMPTS;
    }
}
