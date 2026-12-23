<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Events\TapeChartUpdated;
use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Exceptions\DateChangeRefused;
use App\Models\AuditLog;
use App\Models\PaymentTransaction;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomNight;
use App\Services\Finance\FolioService;
use App\Services\Payments\PaymentGatewayService;
use App\Services\Payments\PaymentLinkCanceller;
use App\Services\Pricing\RateRestrictionService;
use App\Support\ReservationTotals;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * C8.4 step 3: a guest moves their own booking to other dates from the manage page.
 *
 * Only a booking made on the booking engine, on terms with free cancellation and still inside
 * that free window, is changed online: the guest could cancel it for free and book again, so
 * changing it costs the property nothing. Every night of the new stay is priced at today's price
 * of the plan the booking was sold on; a promo stays when it still fits the new stay, otherwise
 * its use is given back. The quote is worked out by making the change and rolling it back, so the
 * guest sees exactly what confirming will do, sold-out nights included.
 */
final class GuestDateChangeService
{
    /** Longest stay a guest can move to online. */
    public const MAX_NIGHTS = 30;

    public const SELF_SERVICE_SOURCE = 'booking_engine';

    public const PAYMENT_LINK_REASON = 'Booking dates changed by the guest';

    public function __construct(
        private readonly ReservationBookingService $booking,
        private readonly RateRestrictionService $rates,
        private readonly PromoCodeService $promos,
        private readonly BookingPolicyService $policies,
        private readonly InventoryHorizonService $inventory,
        private readonly PaymentLinkCanceller $paymentLinks,
        private readonly PaymentGatewayService $gateways,
        private readonly FolioService $folios,
    ) {}

    /** Why the guest cannot change the dates online, or null when they can. */
    public function refusal(Property $property, Reservation $reservation): ?string
    {
        if ($reservation->status !== 'confirmed') {
            return 'status';
        }
        if ($reservation->source !== self::SELF_SERVICE_SOURCE) {
            return 'source';
        }

        $businessDate = $this->businessDate($property);
        if ($reservation->check_in_date->toDateString() < $businessDate->toDateString()) {
            return 'arrived';
        }

        $freeDays = $this->freeCancellationDays($reservation);
        if ($freeDays === null) {
            return 'terms';
        }
        if ($this->policies->cancellationFee($reservation, $businessDate)['days_before_arrival'] < $freeDays) {
            return 'deadline';
        }

        $rooms = $this->activeRooms($reservation);
        if ($rooms->count() !== 1) {
            return 'rooms';
        }

        return $this->ratePlan($reservation, $rooms->first()) === null ? 'rate_plan' : null;
    }

    public static function message(string $reason, Property $property): string
    {
        $name = $property->name;

        return match ($reason) {
            'source' => "This booking was not made on our website. Please contact {$name} to change it.",
            'arrived' => "The arrival date has passed. Please contact {$name}.",
            'terms' => "The rate of this booking cannot be changed online. Please contact {$name} to change your dates.",
            'deadline' => "The free cancellation period of this booking has passed. Please contact {$name} to change your dates.",
            'rooms' => "Bookings with more than one room are changed by {$name}. Please contact them.",
            'rate_plan' => "The rate of this booking is no longer sold online. Please contact {$name} to change your dates.",
            'unavailable' => 'Your room is not available for all of these nights. Please try other dates.',
            'price_changed' => 'The price for these dates changed since you checked it. Please check the new price and confirm again.',
            'same' => 'These are already the dates of your booking.',
            default => "This booking can no longer be changed online. Please contact {$name}.",
        };
    }

    /** Last day the booking can be cancelled for free, under its own terms. */
    public function freeUntil(Reservation $reservation, ?CarbonImmutable $checkIn = null): ?string
    {
        $freeDays = $this->freeCancellationDays($reservation);
        if ($freeDays === null) {
            return null;
        }

        return ($checkIn ?? CarbonImmutable::parse($reservation->check_in_date->toDateString()))->subDays($freeDays)->toDateString();
    }

    /**
     * What moving to these dates would cost, without changing anything.
     *
     * @return array<string, mixed>
     *
     * @throws DateChangeRefused
     */
    public function quote(Property $property, Reservation $reservation, CarbonImmutable $checkIn, CarbonImmutable $checkOut): array
    {
        try {
            $this->apply($property, $reservation, $checkIn, $checkOut, null);
        } catch (DateChangePreview $preview) {
            return $preview->quote;
        }

        throw new \LogicException('A preview always rolls back.');
    }

    /**
     * Moves the booking when the new total is still the one the guest saw, then closes the open
     * payment links and asks for the deposit difference with a new one.
     *
     * @return array{quote: array<string, mixed>, payment: ?PaymentTransaction, payment_error: ?string}
     *
     * @throws DateChangeRefused
     */
    public function change(Property $property, Reservation $reservation, CarbonImmutable $checkIn, CarbonImmutable $checkOut, int $expectedTotalMinor): array
    {
        $oldRooms = RoomNight::query()
            ->whereIn('reservation_room_id', $this->activeRooms($reservation)->pluck('id'))
            ->pluck('room_id')
            ->unique();
        $oldNights = $this->inventory->expandNights($reservation->check_in_date, $reservation->check_out_date);

        $quote = $this->apply($property, $reservation, $checkIn, $checkOut, $expectedTotalMinor);
        $changed = $reservation->fresh(['primaryGuest']);

        // The old links asked for the old deposit; one link now asks for what is still short.
        $this->paymentLinks->cancelPendingForReservation($changed, self::PAYMENT_LINK_REASON);

        $payment = null;
        $paymentError = null;
        if ($quote['pay_now_minor'] > 0) {
            try {
                $payment = $this->gateways->createInvoice(
                    property: $property,
                    provider: 'xendit',
                    amountMinor: (int) $quote['pay_now_minor'],
                    currency: $property->currency_code ?: 'IDR',
                    folioId: $this->folios->getOrCreatePrimaryFolio($changed)->id,
                    customer: [
                        'name' => trim($changed->primaryGuest?->first_name . ' ' . $changed->primaryGuest?->last_name),
                        'email' => $changed->primaryGuest?->email,
                    ],
                );
            } catch (\Throwable $e) {
                report($e);
                $paymentError = 'Your new dates are saved, but the payment link could not be created. '
                    . "{$property->name} will contact you about the deposit.";
            }
        }

        AuditLog::create([
            'tenant_id' => $changed->tenant_id,
            'actor_id' => null,
            'action' => 'reservation.dates_changed',
            'auditable_type' => Reservation::class,
            'auditable_id' => $changed->id,
            'metadata' => [
                'by' => 'guest',
                'from' => ['check_in_date' => $quote['previous_check_in_date'], 'check_out_date' => $quote['previous_check_out_date']],
                'to' => ['check_in_date' => $quote['check_in_date'], 'check_out_date' => $quote['check_out_date']],
                'estimated_total_minor' => ['from' => $quote['previous_total_minor'], 'to' => $quote['total_minor']],
                'promo' => $quote['promo'],
                'pay_now_minor' => $quote['pay_now_minor'],
                'payment_reference' => $payment?->external_reference,
            ],
        ]);

        $roomStay = $this->activeRooms($changed)->first();
        $newRoomId = (int) ($roomStay?->room_id ?? 0);
        event(new TapeChartUpdated(
            tenantId: $changed->tenant_id,
            propertyId: $changed->property_id,
            action: 'guest_dates_changed',
            fromRoomId: (int) ($oldRooms->first() ?? $newRoomId),
            toRoomId: $newRoomId,
            reservationRoomId: $roomStay?->id,
            dates: array_values(array_unique(array_merge($oldNights, $this->inventory->expandNights($checkIn, $checkOut)))),
        ));

        return ['quote' => $quote, 'payment' => $payment, 'payment_error' => $paymentError];
    }

    /**
     * Makes the change inside a transaction. Without an expected total it is a preview: the
     * transaction is rolled back and the quote comes out in a DateChangePreview.
     *
     * @return array<string, mixed>
     */
    private function apply(Property $property, Reservation $reservation, CarbonImmutable $checkIn, CarbonImmutable $checkOut, ?int $expectedTotalMinor): array
    {
        $reason = $this->refusal($property, $reservation);
        if ($reason !== null) {
            throw new DateChangeRefused($reason, self::message($reason, $property));
        }

        $checkIn = $checkIn->startOfDay();
        $checkOut = $checkOut->startOfDay();
        $this->checkDates($property, $reservation, $checkIn, $checkOut);

        /** @var ReservationRoom $roomStay */
        $roomStay = $this->activeRooms($reservation)->first();
        /** @var RatePlan $plan */
        $plan = $this->ratePlan($reservation, $roomStay);
        $nights = $this->inventory->expandNights($checkIn, $checkOut);

        try {
            $quote = $this->rates->quoteStay($plan, $checkIn->toDateString(), $checkOut->toDateString(), max(1, (int) $reservation->adults));
        } catch (DomainException $e) {
            throw new DateChangeRefused('restriction', $e->getMessage());
        }
        $nightly = [];
        foreach ($quote['nightly_breakdown'] as $line) {
            $nightly[$line['date']] = (int) $line['subtotal_minor'];
        }

        // A promo the booking used stays when the new stay still fits it.
        $promo = $reservation->promo_code_id !== null ? PromoCode::query()->find($reservation->promo_code_id) : null;
        $hadPromo = $reservation->promo_code_id !== null || is_array($reservation->promo_snapshot);
        $keepPromo = $promo !== null
            && $this->promos->refusalForChangedStay($promo, $checkIn, count($nights)) === null
            && $this->promos->refusalForPlan($promo, (int) $plan->id) === null;
        $discount = 0;
        if ($keepPromo) {
            $discounted = $this->promos->discount($promo, $nightly);
            $nightly = $discounted['rates'];
            $discount = (int) $discounted['discount'];
        }

        $previous = [
            'check_in_date' => $reservation->check_in_date->toDateString(),
            'check_out_date' => $reservation->check_out_date->toDateString(),
            'total_minor' => (int) ReservationTotals::for($reservation)['total_minor'],
        ];

        $run = function () use ($property, $reservation, $roomStay, $checkIn, $checkOut, $nights, $nightly, $promo, $hadPromo, $keepPromo, $discount, $previous, $expectedTotalMinor): array {
            // Same lock order as every booking change: the reservation first, then its rooms.
            Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            /** @var ReservationRoom $stay */
            $stay = ReservationRoom::query()->whereKey($roomStay->id)->lockForUpdate()->firstOrFail();

            // The booked room is taken on a new night: another free room of the same type takes the stay.
            $newRoomId = null;
            if ($stay->room_id !== null && ! $this->roomFree((int) $stay->room_id, $nights, (int) $stay->id)) {
                $other = Room::query()
                    ->where('property_id', $stay->property_id)
                    ->where('room_type_id', $stay->room_type_id)
                    ->where('is_active', true)
                    ->whereKeyNot($stay->room_id)
                    ->orderBy('room_number')
                    ->get()
                    ->first(fn (Room $room): bool => $this->roomFree((int) $room->id, $nights, (int) $stay->id));
                if ($other === null) {
                    throw new BookingConflictException('No room of this type is free for the new dates.');
                }

                RoomNight::query()->where('reservation_room_id', $stay->id)->delete();
                ReservationRoom::query()->whereKey($stay->id)->update(['room_id' => null]);
                $newRoomId = (int) $other->id;
            }

            $this->booking->changeDates($reservation, $checkIn, $checkOut, [$stay->id => $nightly]);

            if ($newRoomId !== null) {
                // The unique room/night guard turns a room taken meanwhile into a BookingConflictException.
                foreach ($nights as $night) {
                    RoomNight::create([
                        'tenant_id' => $stay->tenant_id,
                        'property_id' => $stay->property_id,
                        'room_id' => $newRoomId,
                        'stay_date' => $night,
                        'block_type' => 'reservation',
                        'reservation_room_id' => $stay->id,
                    ]);
                }
                ReservationRoom::query()->whereKey($stay->id)->update(['room_id' => $newRoomId]);
            }

            if ($keepPromo) {
                Reservation::query()->whereKey($reservation->id)->update([
                    'promo_snapshot' => json_encode($this->promos->snapshot($promo, $discount)),
                ]);
            } elseif ($hadPromo) {
                if ($reservation->promo_code_id !== null) {
                    $this->promos->release((int) $reservation->promo_code_id);
                }
                Reservation::query()->whereKey($reservation->id)->update(['promo_code_id' => null, 'promo_snapshot' => null]);
            }

            // The guest's total includes extras, which follow the new nights.
            $changed = Reservation::query()->findOrFail($reservation->id);
            $totals = ReservationTotals::for($changed);
            Reservation::query()->whereKey($reservation->id)->update(['estimated_total_minor' => $totals['total_minor']]);
            $changed = $changed->fresh();

            $deposit = $this->policies->depositDueFor($changed);
            $paid = max(0, (int) $totals['paid_minor']);

            $quote = [
                'check_in_date' => $checkIn->toDateString(),
                'check_out_date' => $checkOut->toDateString(),
                'nights' => count($nights),
                'nightly' => array_map(fn (string $date): array => ['date' => $date, 'rate_minor' => (int) $nightly[$date]], array_keys($nightly)),
                'previous_check_in_date' => $previous['check_in_date'],
                'previous_check_out_date' => $previous['check_out_date'],
                'previous_total_minor' => $previous['total_minor'],
                'total_minor' => (int) $totals['total_minor'],
                'deposit_minor' => $deposit,
                'paid_minor' => $paid,
                'pay_now_minor' => max(0, $deposit - $paid),
                'promo' => $hadPromo ? [
                    'code' => $promo?->code ?? ($reservation->promo_snapshot['code'] ?? null),
                    'name' => $promo?->name ?? ($reservation->promo_snapshot['name'] ?? null),
                    'kept' => $keepPromo,
                    'discount_minor' => $discount,
                ] : null,
                'free_until' => $this->freeUntil($reservation, $checkIn),
                'room_changed' => $newRoomId !== null,
            ];

            if ($expectedTotalMinor === null) {
                throw new DateChangePreview($quote);
            }
            if ($quote['total_minor'] !== $expectedTotalMinor) {
                throw new DateChangeRefused('price_changed', self::message('price_changed', $property));
            }

            return $quote;
        };

        try {
            return ReadCommittedTransaction::run($run);
        } catch (BookingConflictException|BookingHorizonException) {
            throw new DateChangeRefused('unavailable', self::message('unavailable', $property));
        }
    }

    private function checkDates(Property $property, Reservation $reservation, CarbonImmutable $checkIn, CarbonImmutable $checkOut): void
    {
        $businessDate = $this->businessDate($property);

        if (! $checkOut->gt($checkIn)) {
            throw new DateChangeRefused('dates', 'Check-out must be after check-in.');
        }
        if ($checkIn->lt($businessDate)) {
            throw new DateChangeRefused('dates', "Arrival cannot be before {$businessDate->toDateString()}.");
        }
        if ((int) $checkIn->diffInDays($checkOut) > self::MAX_NIGHTS) {
            throw new DateChangeRefused('dates', 'Stays of more than ' . self::MAX_NIGHTS . " nights are arranged with {$property->name}. Please contact them.");
        }
        if ($checkIn->toDateString() === $reservation->check_in_date->toDateString()
            && $checkOut->toDateString() === $reservation->check_out_date->toDateString()) {
            throw new DateChangeRefused('same', self::message('same', $property));
        }
    }

    /** @param list<string> $nights */
    private function roomFree(int $roomId, array $nights, int $ownStayId): bool
    {
        return ! RoomNight::query()
            ->where('room_id', $roomId)
            ->whereIn('stay_date', $nights)
            ->where(fn ($q) => $q->whereNull('reservation_room_id')->orWhere('reservation_room_id', '!=', $ownStayId))
            ->exists();
    }

    /** @return \Illuminate\Support\Collection<int, ReservationRoom> */
    private function activeRooms(Reservation $reservation)
    {
        return ReservationRoom::query()
            ->where('reservation_id', $reservation->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->get();
    }

    /** The plan the booking was sold on, while it is still sold. */
    private function ratePlan(Reservation $reservation, ?ReservationRoom $roomStay): ?RatePlan
    {
        if ($roomStay === null || $roomStay->rate_plan_id === null) {
            return null;
        }

        return RatePlan::query()
            ->where('property_id', $reservation->property_id)
            ->where('room_type_id', $roomStay->room_type_id)
            ->where('is_active', true)
            ->find($roomStay->rate_plan_id);
    }

    private function freeCancellationDays(Reservation $reservation): ?int
    {
        $terms = $reservation->policy_snapshot;
        $days = is_array($terms) ? ($terms['free_cancellation_days'] ?? null) : null;

        return $days === null ? null : (int) $days;
    }

    private function businessDate(Property $property): CarbonImmutable
    {
        return CarbonImmutable::parse($property->current_business_date->toDateString());
    }
}
