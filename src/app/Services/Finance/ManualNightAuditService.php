<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\AuditLog;
use App\Models\DailyRate;
use App\Models\NightAuditRun;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoomRate;
use App\Models\RoomNight;
use App\Models\RoomTypeDailyInventory;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\AddonPricing;
use App\Services\Booking\ReadCommittedTransaction;
use App\Services\Operations\DailyHousekeepingPlanner;
use App\Services\Payments\PaymentLinkCanceller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

final class ManualNightAuditService
{
    public function __construct(
        private readonly FolioService $folioService,
        private readonly BookingPolicyService $policies,
        private readonly PaymentLinkCanceller $paymentLinks,
        private readonly DailyHousekeepingPlanner $housekeeping,
    ) {}

    /**
     * Execute manual Night Audit for property.current_business_date:
     * 1) Post room charges + taxes for all checked_in reservations covering current_business_date
     * 2) Mark unarrived confirmed reservations (check_in_date <= current_business_date) as no_show and release future inventory
     * 3) Advance property.current_business_date by +1 day
     * 4) After the commit, cancel the payment links still open on the stays marked no-show
     *    (references the gateway would not close are left on $run->openLinkReferences)
     *
     * When $expectedBusinessDate is given (staff confirmed a date on screen) the audit only runs if the
     * property is still on that date, checked under the row lock: a repeated or concurrent submit must
     * not silently audit the following day as well.
     */
    public function run(Property $property, ?int $userId = null, ?string $expectedBusinessDate = null, string $mode = 'manual'): NightAuditRun
    {
        /** @var list<Reservation> $noShowStays */
        $noShowStays = [];

        $run = ReadCommittedTransaction::run(function () use ($property, $userId, $expectedBusinessDate, $mode, &$noShowStays): NightAuditRun {
            $lockedProp = Property::query()->whereKey($property->id)->lockForUpdate()->firstOrFail();
            $bizDate = $lockedProp->current_business_date->toDateString();

            if ($expectedBusinessDate !== null && $expectedBusinessDate !== $bizDate) {
                throw new BusinessDateMismatchException($expectedBusinessDate, $bizDate);
            }

            if (NightAuditRun::query()->where('property_id', $lockedProp->id)->where('business_date', $bizDate)->exists()) {
                throw new \RuntimeException(__('errors.audit_already_done', ['date' => $bizDate]));
            }

            // Guests due to leave must be checked out first: once the day closes their room looks
            // free for tonight while they are still in it.
            $pendingDepartures = Reservation::query()
                ->where('property_id', $lockedProp->id)
                ->where('status', 'checked_in')
                ->where('check_out_date', '<=', $bizDate)
                ->orderBy('check_out_date')
                ->orderBy('id')
                ->pluck('confirmation_code')
                ->all();
            if ($pendingDepartures !== []) {
                throw new DeparturesPendingException($pendingDepartures);
            }

            $postedNights = 0;

            // 1. Post nightly room charges for checked-in stays covering $bizDate
            $inHouse = Reservation::query()
                ->with(['reservationRooms', 'addons.catalogItem'])
                ->where('property_id', $lockedProp->id)
                ->where('status', 'checked_in')
                ->where('check_in_date', '<=', $bizDate)
                ->where('check_out_date', '>', $bizDate)
                ->get();

            foreach ($inHouse as $reservation) {
                foreach ($reservation->reservationRooms as $resRoom) {
                    if ($resRoom->status !== 'active') {
                        continue;
                    }
                    $folio = $this->folioService->folioForRoom($reservation, $resRoom);
                    // The price the night was sold at; stays booked before rate locking use today's daily rate.
                    $rate = ReservationRoomRate::query()
                        ->where('reservation_room_id', $resRoom->id)
                        ->where('stay_date', $bizDate)
                        ->value('rate_minor')
                        ?? DailyRate::query()
                            ->where('property_id', $lockedProp->id)
                            ->where('room_type_id', $resRoom->room_type_id)
                            ->where('stay_date', $bizDate)
                            ->value('rate_minor');

                    $rateMinor = $rate !== null ? (int) $rate : (int) $resRoom->roomType->base_rate_minor;
                    $created = $this->folioService->postRoomNightWithTaxes($folio, $resRoom, $bizDate, $rateMinor, $userId);
                    if (! empty($created)) {
                        $postedNights++;
                    }
                }

                // 1b. Extras booked with the stay (C8.2c), on the nights they belong to: a per-night
                // extra every night, a per-stay or per-guest extra on the first night only.
                $isFirstNight = $reservation->check_in_date->toDateString() === $bizDate;
                foreach ($reservation->addons as $addon) {
                    $quantity = AddonPricing::quantityOn($addon->pricing, (int) $addon->guests, $isFirstNight);
                    if ($quantity < 1) {
                        continue;
                    }
                    $this->folioService->postAddonCharge(
                        $this->folioService->getOrCreatePrimaryFolio($reservation),
                        $addon->postingDescription($quantity, $bizDate),
                        (int) $addon->unit_price_minor * $quantity,
                        $bizDate,
                        (bool) $addon->apply_taxes,
                        $userId,
                        $addon->catalogItem,
                        $quantity,
                        $addon->postingKey($bizDate),
                    );
                }
            }

            // 2. Mark unarrived confirmed bookings as no_show and release inventory + room_nights
            $noShows = Reservation::query()
                ->with('reservationRooms')
                ->where('property_id', $lockedProp->id)
                ->where('status', 'confirmed')
                ->where('check_in_date', '<=', $bizDate)
                ->get();

            $noShowCount = 0;
            foreach ($noShows as $res) {
                $fee = $this->policies->noShowFee($res);
                $res->status = 'no_show';
                $res->save();
                $noShowCount++;
                $noShowStays[] = $res;

                $posted = $fee > 0
                    ? $this->folioService->postPenaltyFee(
                        $this->folioService->getOrCreatePrimaryFolio($res),
                        'no_show_fee',
                        $fee,
                        $bizDate,
                        "No-show fee ({$res->confirmation_code})",
                        $userId,
                    )
                    : null;

                AuditLog::create([
                    'tenant_id' => $res->tenant_id,
                    'actor_id' => $userId,
                    'action' => 'reservation.no_show',
                    'auditable_type' => Reservation::class,
                    'auditable_id' => $res->id,
                    'metadata' => [
                        'confirmation_code' => $res->confirmation_code,
                        'reason' => 'Night audit',
                        'policy' => $res->policy_snapshot['name'] ?? null,
                        'fee_minor' => $posted ? (int) $posted->amount_minor : 0,
                        'fee_waived' => false,
                    ],
                ]);

                foreach ($res->reservationRooms as $rr) {
                    if ($rr->status !== 'active') {
                        continue;
                    }
                    $rr->status = 'cancelled';
                    $rr->save();

                    RoomNight::query()->where('reservation_room_id', $rr->id)->delete();

                    // Decrement booked_count across stay dates in ascending order
                    $invRows = RoomTypeDailyInventory::query()
                        ->where('property_id', $lockedProp->id)
                        ->where('room_type_id', $rr->room_type_id)
                        ->where('stay_date', '>=', $rr->check_in_date->toDateString())
                        ->where('stay_date', '<', $rr->check_out_date->toDateString())
                        ->orderBy('stay_date', 'asc')
                        ->lockForUpdate()
                        ->get();

                    foreach ($invRows as $inv) {
                        $inv->booked_count = max(0, $inv->booked_count - 1);
                        $inv->save();
                    }
                }
            }

            // 3. Record run & advance business date
            $run = NightAuditRun::create([
                'tenant_id' => $lockedProp->tenant_id,
                'property_id' => $lockedProp->id,
                'business_date' => $bizDate,
                'run_by_user_id' => $userId,
                'mode' => $mode,
                'room_nights_posted' => $postedNights,
                'no_shows_marked' => $noShowCount,
                'completed_at' => now(),
            ]);

            $nextDate = CarbonImmutable::parse($bizDate)->addDay()->toDateString();
            $lockedProp->current_business_date = $nextDate;
            $lockedProp->save();

            AuditLog::create([
                'tenant_id' => $lockedProp->tenant_id,
                'actor_id' => $userId,
                'action' => 'night_audit.completed',
                'auditable_type' => NightAuditRun::class,
                'auditable_id' => $run->id,
                'metadata' => [
                    'business_date' => $bizDate,
                    'next_business_date' => $nextDate,
                    'room_nights_posted' => $postedNights,
                    'no_shows_marked' => $noShowCount,
                ],
            ]);

            return $run;
        });

        // The new business day starts with its cleaning list. A failure here must not undo the audit:
        // the desk can build the list again from the housekeeping board.
        try {
            $this->housekeeping->plan($property, CarbonImmutable::parse($run->business_date)->addDay()->toDateString());
        } catch (\Throwable $e) {
            Log::warning('Daily housekeeping list was not built after the night audit', ['property_id' => $property->id, 'error' => $e->getMessage()]);
        }

        // After the commit, as for a manual no-show: the gateway is called outside the audit's locks,
        // and a refusal there must not undo the audit (links still open are reported to staff).
        foreach ($noShowStays as $stay) {
            $result = $this->paymentLinks->cancelPendingForReservation($stay, 'no_show', $userId);
            array_push($run->openLinkReferences, ...$result['failed']);
        }

        return $run;
    }
}
