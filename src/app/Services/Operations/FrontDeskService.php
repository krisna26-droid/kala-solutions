<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\HousekeepingTask;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomTypeDailyInventory;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReadCommittedTransaction;
use App\Services\Finance\FolioService;
use App\Services\Payments\PaymentLinkCanceller;
use Carbon\CarbonImmutable;

final class FrontDeskService
{
    public function __construct(
        private readonly FolioService $folioService,
        private readonly BookingPolicyService $policies,
        private readonly PaymentLinkCanceller $paymentLinks,
    ) {}

    /** @param  array<string, mixed>  $auditDetails  extra, non-personal details for the check-in audit entry */
    public function checkIn(Reservation $reservation, int $actorId, array $auditDetails = []): Reservation
    {
        return ReadCommittedTransaction::run(function () use ($reservation, $actorId, $auditDetails): Reservation {
            $locked = Reservation::query()
                ->with('reservationRooms.room')
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new \RuntimeException(__('errors.svc_check_in_status', ['status' => $locked->status]));
            }

            // Guests arrive on (or, if Night Audit has not run yet, after) their arrival date, never before it.
            $businessDate = CarbonImmutable::parse(Property::query()->whereKey($locked->property_id)->value('current_business_date'))->startOfDay();
            if (CarbonImmutable::parse($locked->check_in_date)->startOfDay()->greaterThan($businessDate)) {
                throw new \RuntimeException(__('errors.svc_check_in_not_yet', ['date' => $locked->check_in_date->toDateString()]));
            }
            if (CarbonImmutable::parse($locked->check_out_date)->startOfDay()->lessThanOrEqualTo($businessDate)) {
                throw new \RuntimeException(__('errors.svc_stay_ended'));
            }

            foreach ($locked->reservationRooms as $rr) {
                if ($rr->status !== 'active') {
                    continue;
                }
                if ($rr->room_id === null || $rr->room === null) {
                    throw new \RuntimeException(__('errors.svc_assign_room'));
                }
                if (! in_array($rr->room->housekeeping_status, ['clean', 'inspected'], true)) {
                    throw new \RuntimeException(__('errors.svc_room_not_ready', ['room' => $rr->room->room_number, 'status' => $rr->room->housekeeping_status]));
                }
            }

            $this->folioService->getOrCreatePrimaryFolio($locked);

            $locked->status = 'checked_in';
            $locked->save();

            AuditLog::create([
                'tenant_id' => $locked->tenant_id,
                'actor_id' => $actorId,
                'action' => 'reservation.checked_in',
                'auditable_type' => Reservation::class,
                'auditable_id' => $locked->id,
                'metadata' => ['confirmation_code' => $locked->confirmation_code] + $auditDetails,
            ]);

            return $locked->fresh(['reservationRooms.room']);
        });
    }

    /** @param  array<string, mixed>  $auditDetails  extra details for the check-out audit entry */
    public function checkOut(Reservation $reservation, int $actorId, array $auditDetails = []): Reservation
    {
        $checkedOut = ReadCommittedTransaction::run(function () use ($reservation, $actorId, $auditDetails): Reservation {
            $locked = Reservation::query()
                ->with('reservationRooms.room')
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'checked_in') {
                throw new \RuntimeException(__('errors.svc_check_out_status', ['status' => $locked->status]));
            }

            // Every folio of the stay must be settled: the master and, for groups billed per room, each room folio.
            $this->folioService->getOrCreatePrimaryFolio($locked);
            $folios = Folio::query()->where('reservation_id', $locked->id)->orderBy('id')->lockForUpdate()->get();

            // A card still held for this stay must be charged or released before the folio closes,
            // or the guest's money stays blocked and a later capture lands on a closed folio.
            $liveHolds = PaymentTransaction::query()
                ->whereIn('folio_id', $folios->pluck('id'))
                ->where('capture_method', 'manual')
                ->where('status', PaymentTransaction::STATUS_AUTHORIZED)
                ->get()
                ->filter(fn (PaymentTransaction $tx): bool => $tx->isLiveAuthorization());
            if ($liveHolds->isNotEmpty()) {
                $references = $liveHolds->pluck('external_reference')->implode(', ');
                throw new \RuntimeException(__('errors.svc_open_card_hold', ['refs' => $references]));
            }

            $unsettled = $folios->filter(fn (Folio $f): bool => $f->balanceMinor() !== 0);

            if ($unsettled->isNotEmpty()) {
                $owed = $unsettled->filter(fn (Folio $f): bool => $f->balanceMinor() > 0);
                if ($owed->isNotEmpty()) {
                    $balance = $owed->sum(fn (Folio $f): int => $f->balanceMinor());
                    $numbers = $owed->pluck('folio_number')->implode(', ');
                    throw new \RuntimeException(__('errors.svc_unpaid_balance', ['currency' => $locked->currency_code, 'amount' => $balance, 'folios' => $numbers]));
                }
                // Only credits left: the guest is owed money, which must be handed back first.
                $credit = -$unsettled->sum(fn (Folio $f): int => $f->balanceMinor());
                $numbers = $unsettled->pluck('folio_number')->implode(', ');
                throw new \RuntimeException(__('errors.svc_credit_left', ['currency' => $locked->currency_code, 'amount' => $credit, 'folios' => $numbers]));
            }

            $property = Property::query()->findOrFail($locked->property_id);
            $bizDate = $property->current_business_date->toDateString();

            $locked->status = 'checked_out';
            $locked->save();

            foreach ($folios as $folio) {
                $folio->status = 'closed';
                $folio->save();
            }

            foreach ($locked->reservationRooms as $rr) {
                if ($rr->room_id === null) {
                    continue;
                }
                $room = Room::query()->whereKey($rr->room_id)->lockForUpdate()->first();
                if ($room !== null) {
                    $room->housekeeping_status = 'dirty';
                    $room->save();

                    HousekeepingTask::create([
                        'tenant_id' => $locked->tenant_id,
                        'property_id' => $locked->property_id,
                        'room_id' => $room->id,
                        'reservation_id' => $locked->id,
                        'task_type' => HousekeepingTask::TYPE_TURNOVER,
                        'business_date' => $bizDate,
                        'status' => 'pending',
                        'notes' => "Checkout turnover ({$locked->confirmation_code})",
                    ]);
                }
            }

            AuditLog::create([
                'tenant_id' => $locked->tenant_id,
                'actor_id' => $actorId,
                'action' => 'reservation.checked_out',
                'auditable_type' => Reservation::class,
                'auditable_id' => $locked->id,
                'metadata' => ['confirmation_code' => $locked->confirmation_code] + $auditDetails,
            ]);

            return $locked->fresh(['reservationRooms.room']);
        });

        // After the commit: the gateway is called outside the stay's locks, and a refusal there
        // must not undo the check-out (links still open are reported to staff by the caller).
        $this->paymentLinks->cancelPendingForReservation($checkedOut, 'checked_out', $actorId);

        return $checkedOut;
    }

    /**
     * Cancels a confirmed booking and posts the cancellation fee its terms call for,
     * unless the fee is waived (the caller checks who may waive).
     */
    public function cancel(
        Reservation $reservation,
        ?int $actorId,
        string $reason = 'Guest requested cancellation',
        bool $waiveFee = false,
        ?string $waiveReason = null
    ): Reservation {
        $cancelled = $this->releaseAndTransition($reservation, 'cancelled', $actorId, $reason, $waiveFee, $waiveReason);
        $this->paymentLinks->cancelPendingForReservation($cancelled, 'cancelled', $actorId);

        return $cancelled;
    }

    public function markNoShow(
        Reservation $reservation,
        int $actorId,
        string $reason = 'Guest did not arrive',
        bool $waiveFee = false,
        ?string $waiveReason = null
    ): Reservation {
        $noShow = $this->releaseAndTransition($reservation, 'no_show', $actorId, $reason, $waiveFee, $waiveReason);
        $this->paymentLinks->cancelPendingForReservation($noShow, 'no_show', $actorId);

        return $noShow;
    }

    private function releaseAndTransition(
        Reservation $reservation,
        string $targetStatus,
        ?int $actorId,
        string $reason,
        bool $waiveFee,
        ?string $waiveReason
    ): Reservation {
        return ReadCommittedTransaction::run(function () use ($reservation, $targetStatus, $actorId, $reason, $waiveFee, $waiveReason): Reservation {
            $locked = Reservation::query()
                ->with('reservationRooms')
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new \RuntimeException(__('errors.svc_mark_status', ['target' => $targetStatus, 'status' => $locked->status]));
            }

            // A guest can only fail to arrive once their arrival date has come.
            if ($targetStatus === 'no_show') {
                $businessDate = CarbonImmutable::parse(Property::query()->whereKey($locked->property_id)->value('current_business_date'))->startOfDay();
                if (CarbonImmutable::parse($locked->check_in_date)->startOfDay()->greaterThan($businessDate)) {
                    throw new \RuntimeException(__('errors.svc_no_show_not_yet', ['date' => $locked->check_in_date->toDateString()]));
                }
            }

            /** @var InventoryHorizonService $inventory */
            $inventory = app(InventoryHorizonService::class);
            $dates = $inventory->expandNights($locked->check_in_date, $locked->check_out_date);

            $releasePerType = [];
            foreach ($locked->reservationRooms as $rr) {
                if ($rr->status !== 'active') {
                    continue;
                }
                $releasePerType[$rr->room_type_id] = ($releasePerType[$rr->room_type_id] ?? 0) + 1;
                RoomNight::query()->where('reservation_room_id', $rr->id)->delete();
                $rr->status = $targetStatus;
                $rr->save();
            }

            ksort($releasePerType);
            foreach ($releasePerType as $rtId => $qty) {
                $invRows = RoomTypeDailyInventory::query()
                    ->where('property_id', $locked->property_id)
                    ->where('room_type_id', $rtId)
                    ->whereIn('stay_date', $dates)
                    ->orderBy('stay_date', 'asc')
                    ->lockForUpdate()
                    ->get();

                foreach ($invRows as $inv) {
                    $inv->booked_count = max(0, $inv->booked_count - $qty);
                    $inv->save();
                }
            }

            $businessDate = CarbonImmutable::parse(Property::query()->whereKey($locked->property_id)->value('current_business_date'));
            $fee = $targetStatus === 'cancelled'
                ? $this->policies->cancellationFee($locked, $businessDate)['amount_minor']
                : $this->policies->noShowFee($locked);

            $locked->status = $targetStatus;
            $locked->save();

            $posted = 0;
            if ($fee > 0 && ! $waiveFee) {
                $entry = $this->folioService->postPenaltyFee(
                    $this->folioService->getOrCreatePrimaryFolio($locked),
                    $targetStatus === 'cancelled' ? 'cancellation_fee' : 'no_show_fee',
                    $fee,
                    $businessDate->toDateString(),
                    ($targetStatus === 'cancelled' ? 'Cancellation fee' : 'No-show fee') . " ({$locked->confirmation_code})",
                    $actorId,
                );
                $posted = $entry ? (int) $entry->amount_minor : 0;
            }

            $metadata = [
                'confirmation_code' => $locked->confirmation_code,
                'reason' => $reason,
                'policy' => $locked->policy_snapshot['name'] ?? null,
                'fee_minor' => $posted,
                'fee_waived' => $waiveFee && $fee > 0,
            ];
            if ($waiveFee && $fee > 0) {
                $metadata['waived_fee_minor'] = $fee;
                $metadata['waive_reason'] = $waiveReason;
            }

            AuditLog::create([
                'tenant_id' => $locked->tenant_id,
                'actor_id' => $actorId,
                'action' => "reservation.{$targetStatus}",
                'auditable_type' => Reservation::class,
                'auditable_id' => $locked->id,
                'metadata' => $metadata,
            ]);

            return $locked->fresh(['reservationRooms']);
        });
    }
}
