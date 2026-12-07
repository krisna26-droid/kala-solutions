<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\DailyRate;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomTypeDailyInventory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

final class ReservationBookingService
{
    public function __construct(private readonly InventoryHorizonService $inventory) {}

    /**
     * Create a single-room or multi-room reservation (assigned room_id OR room-type-level unassigned).
     *
     * @param array<int, array{room_type_id: int, room_id?: int|null}> $roomRequests
     */
    public function createReservation(
        Property $property,
        Guest $primaryGuest,
        CarbonInterface $checkIn,
        CarbonInterface $checkOut,
        array $roomRequests,
        string $source = 'direct',
        ?string $notes = null
    ): Reservation {
        if (empty($roomRequests)) {
            throw new \InvalidArgumentException('At least one room request is required.');
        }

        $dates = $this->inventory->expandNights($checkIn, $checkOut);

        // Count requested units per room_type_id
        $neededPerType = [];
        foreach ($roomRequests as $req) {
            $rtId = (int) $req['room_type_id'];
            $neededPerType[$rtId] = ($neededPerType[$rtId] ?? 0) + 1;
        }
        ksort($neededPerType);

        // Deterministic sort of room requests for room_nights inserts: (room_id ASC, stay_date ASC)
        usort($roomRequests, static fn (array $a, array $b): int => ((int) ($a['room_id'] ?? 0)) <=> ((int) ($b['room_id'] ?? 0)));

        return ReadCommittedTransaction::run(function () use (
            $property,
            $primaryGuest,
            $checkIn,
            $checkOut,
            $dates,
            $neededPerType,
            $roomRequests,
            $source,
            $notes
        ): Reservation {
            $estimatedTotalMinor = 0;

            // 1. Lock room_type_daily_inventory in ascending (room_type_id, stay_date) order
            foreach ($neededPerType as $roomTypeId => $neededQty) {
                $invRows = RoomTypeDailyInventory::query()
                    ->where('property_id', $property->id)
                    ->where('room_type_id', $roomTypeId)
                    ->whereIn('stay_date', $dates)
                    ->orderBy('stay_date', 'asc')
                    ->lockForUpdate()
                    ->get();

                if ($invRows->count() !== count($dates)) {
                    throw new BookingHorizonException(
                        'Requested dates fall outside the pre-generated 18-month booking horizon.'
                    );
                }

                foreach ($invRows as $inv) {
                    $available = $inv->total_rooms - $inv->ooo_rooms - $inv->booked_count;
                    if ($available < $neededQty) {
                        throw new BookingConflictException(
                            "Insufficient inventory for room_type_id={$roomTypeId} on {$inv->stay_date->toDateString()}."
                        );
                    }
                    $inv->booked_count += $neededQty;
                    $inv->save();
                }

                $rateSum = (int) DailyRate::query()
                    ->where('property_id', $property->id)
                    ->where('room_type_id', $roomTypeId)
                    ->whereIn('stay_date', $dates)
                    ->sum('rate_minor');

                $estimatedTotalMinor += ($rateSum * $neededQty);
            }

            // 2. Create reservation header + primary guest link
            $reservation = Reservation::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'confirmation_code' => strtoupper($property->code . '-' . Str::random(8)),
                'primary_guest_id' => $primaryGuest->id,
                'status' => 'confirmed',
                'check_in_date' => CarbonImmutable::parse($checkIn)->toDateString(),
                'check_out_date' => CarbonImmutable::parse($checkOut)->toDateString(),
                'currency_code' => $property->currency_code,
                'estimated_total_minor' => $estimatedTotalMinor,
                'source' => $source,
                'notes' => $notes,
            ]);

            // 3. Create reservation_rooms + deterministic room_nights rows
            $firstResRoomId = null;
            foreach ($roomRequests as $req) {
                $roomId = isset($req['room_id']) ? (int) $req['room_id'] : null;

                if ($roomId !== null) {
                    $room = Room::query()
                        ->where('property_id', $property->id)
                        ->where('id', $roomId)
                        ->where('room_type_id', (int) $req['room_type_id'])
                        ->where('is_active', true)
                        ->first();

                    if ($room === null) {
                        throw new BookingConflictException("Room ID {$roomId} is invalid or inactive.");
                    }
                }

                $resRoom = ReservationRoom::create([
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'reservation_id' => $reservation->id,
                    'room_type_id' => (int) $req['room_type_id'],
                    'room_id' => $roomId,
                    'check_in_date' => $reservation->check_in_date->toDateString(),
                    'check_out_date' => $reservation->check_out_date->toDateString(),
                    'status' => 'active',
                ]);

                $firstResRoomId ??= $resRoom->id;

                if ($roomId !== null) {
                    foreach ($dates as $dateStr) {
                        RoomNight::create([
                            'tenant_id' => $property->tenant_id,
                            'property_id' => $property->id,
                            'room_id' => $roomId,
                            'stay_date' => $dateStr,
                            'block_type' => 'reservation',
                            'reservation_room_id' => $resRoom->id,
                        ]);
                    }
                }
            }

            ReservationGuest::create([
                'tenant_id' => $property->tenant_id,
                'reservation_id' => $reservation->id,
                'reservation_room_id' => $firstResRoomId,
                'guest_id' => $primaryGuest->id,
                'is_primary' => true,
            ]);

            return $reservation->load('reservationRooms');
        });
    }

    /**
     * Move a reservation room to a different physical room (same or different room type).
     */
    public function moveRoom(ReservationRoom $resRoom, Room $targetRoom): ReservationRoom
    {
        if ($resRoom->property_id !== $targetRoom->property_id || ! $targetRoom->is_active) {
            throw new BookingConflictException('Target room must be active within the same property.');
        }

        $dates = $this->inventory->expandNights($resRoom->check_in_date, $resRoom->check_out_date);

        return ReadCommittedTransaction::run(function () use ($resRoom, $targetRoom, $dates): ReservationRoom {
            $resRoom->refresh();

            // If switching room types, lock both room types in ascending room_type_id order
            if ($resRoom->room_type_id !== $targetRoom->room_type_id) {
                $typeIds = [$resRoom->room_type_id, $targetRoom->room_type_id];
                sort($typeIds);

                foreach ($typeIds as $rtId) {
                    $rows = RoomTypeDailyInventory::query()
                        ->where('property_id', $resRoom->property_id)
                        ->where('room_type_id', $rtId)
                        ->whereIn('stay_date', $dates)
                        ->orderBy('stay_date', 'asc')
                        ->lockForUpdate()
                        ->get();

                    if ($rows->count() !== count($dates)) {
                        throw new BookingHorizonException('Room move falls outside the pre-generated booking horizon.');
                    }

                    foreach ($rows as $row) {
                        if ($rtId === $targetRoom->room_type_id) {
                            if (($row->total_rooms - $row->ooo_rooms - $row->booked_count) < 1) {
                                throw new BookingConflictException(
                                    "Target room type has no availability on {$row->stay_date->toDateString()}."
                                );
                            }
                            $row->booked_count += 1;
                        } else {
                            $row->booked_count = max(0, $row->booked_count - 1);
                        }
                        $row->save();
                    }
                }
            }

            // Release old room_nights and insert new target room_nights
            RoomNight::query()->where('reservation_room_id', $resRoom->id)->delete();

            foreach ($dates as $dateStr) {
                RoomNight::create([
                    'tenant_id' => $resRoom->tenant_id,
                    'property_id' => $resRoom->property_id,
                    'room_id' => $targetRoom->id,
                    'stay_date' => $dateStr,
                    'block_type' => 'reservation',
                    'reservation_room_id' => $resRoom->id,
                ]);
            }

            $resRoom->room_type_id = $targetRoom->room_type_id;
            $resRoom->room_id = $targetRoom->id;
            $resRoom->save();

            return $resRoom->fresh();
        });
    }

    /**
     * Extend a reservation room stay to a later check_out_date.
     */
    public function extendStay(ReservationRoom $resRoom, CarbonInterface $newCheckOut): ReservationRoom
    {
        $oldOut = CarbonImmutable::parse($resRoom->check_out_date)->startOfDay();
        $newOut = CarbonImmutable::parse($newCheckOut)->startOfDay();

        if ($newOut->lte($oldOut)) {
            throw new \InvalidArgumentException('newCheckOut must be strictly after current check_out_date.');
        }

        $extraDates = $this->inventory->expandNights($oldOut, $newOut);

        return ReadCommittedTransaction::run(function () use ($resRoom, $newOut, $extraDates): ReservationRoom {
            $resRoom->refresh();

            $invRows = RoomTypeDailyInventory::query()
                ->where('property_id', $resRoom->property_id)
                ->where('room_type_id', $resRoom->room_type_id)
                ->whereIn('stay_date', $extraDates)
                ->orderBy('stay_date', 'asc')
                ->lockForUpdate()
                ->get();

            if ($invRows->count() !== count($extraDates)) {
                throw new BookingHorizonException('Extended stay falls outside the 18-month booking horizon.');
            }

            foreach ($invRows as $inv) {
                if (($inv->total_rooms - $inv->ooo_rooms - $inv->booked_count) < 1) {
                    throw new BookingConflictException(
                        "Cannot extend stay: no availability on {$inv->stay_date->toDateString()}."
                    );
                }
                $inv->booked_count += 1;
                $inv->save();
            }

            if ($resRoom->room_id !== null) {
                foreach ($extraDates as $dateStr) {
                    RoomNight::create([
                        'tenant_id' => $resRoom->tenant_id,
                        'property_id' => $resRoom->property_id,
                        'room_id' => $resRoom->room_id,
                        'stay_date' => $dateStr,
                        'block_type' => 'reservation',
                        'reservation_room_id' => $resRoom->id,
                    ]);
                }
            }

            $extraRate = (int) DailyRate::query()
                ->where('property_id', $resRoom->property_id)
                ->where('room_type_id', $resRoom->room_type_id)
                ->whereIn('stay_date', $extraDates)
                ->sum('rate_minor');

            $resRoom->check_out_date = $newOut->toDateString();
            $resRoom->save();

            $reservation = $resRoom->reservation;
            if ($newOut->gt($reservation->check_out_date)) {
                $reservation->check_out_date = $newOut->toDateString();
            }
            $reservation->estimated_total_minor += $extraRate;
            $reservation->save();

            return $resRoom->fresh();
        });
    }
}
