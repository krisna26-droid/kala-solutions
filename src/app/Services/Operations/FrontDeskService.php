<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\HousekeepingTask;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Services\Booking\ReadCommittedTransaction;
use App\Services\Finance\FolioService;

final class FrontDeskService
{
    public function __construct(private readonly FolioService $folioService) {}

    public function checkIn(Reservation $reservation, int $actorId): Reservation
    {
        return ReadCommittedTransaction::run(function () use ($reservation, $actorId): Reservation {
            $locked = Reservation::query()
                ->with('reservationRooms.room')
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new \RuntimeException("Only confirmed reservations can check in (current: {$locked->status}).");
            }

            foreach ($locked->reservationRooms as $rr) {
                if ($rr->status !== 'active') {
                    continue;
                }
                if ($rr->room_id === null || $rr->room === null) {
                    throw new \RuntimeException('Assign a physical room before check-in.');
                }
                if (! in_array($rr->room->housekeeping_status, ['clean', 'inspected'], true)) {
                    throw new \RuntimeException("Room {$rr->room->room_number} is {$rr->room->housekeeping_status} and not ready for check-in.");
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
                'metadata' => ['confirmation_code' => $locked->confirmation_code],
            ]);

            return $locked->fresh(['reservationRooms.room']);
        });
    }

    public function checkOut(Reservation $reservation, int $actorId): Reservation
    {
        return ReadCommittedTransaction::run(function () use ($reservation, $actorId): Reservation {
            $locked = Reservation::query()
                ->with('reservationRooms.room')
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'checked_in') {
                throw new \RuntimeException("Only checked-in reservations can check out (current: {$locked->status}).");
            }

            $folio = $this->folioService->getOrCreatePrimaryFolio($locked);
            $balance = $folio->balanceMinor();

            if ($balance !== 0) {
                throw new \RuntimeException("Cannot check out with unpaid folio balance ({$locked->currency_code} {$balance}).");
            }

            $property = Property::query()->findOrFail($locked->property_id);
            $bizDate = $property->current_business_date->toDateString();

            $locked->status = 'checked_out';
            $locked->save();

            $folio->status = 'closed';
            $folio->save();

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
                'metadata' => ['confirmation_code' => $locked->confirmation_code],
            ]);

            return $locked->fresh(['reservationRooms.room']);
        });
    }
}
