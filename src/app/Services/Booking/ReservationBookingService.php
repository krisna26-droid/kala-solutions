<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\Allotment;
use App\Models\BookingPolicy;
use App\Models\DailyRate;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomTypeDailyInventory;
use App\Models\TaxRule;
use App\Services\Finance\TaxCalculatorService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

final class ReservationBookingService
{
    public function __construct(
        private readonly InventoryHorizonService $inventory,
        private readonly TaxCalculatorService $taxes,
        private readonly AllotmentHolds $holds,
    ) {}

    /**
     * Create a single-room or multi-room reservation (assigned room_id OR room-type-level unassigned).
     * Each night is locked at its price: `nightly_rates` when given (rate plan quote or negotiated
     * rate), otherwise the room type's daily rate.
     *
     * @param array<int, array{room_type_id: int, room_id?: int|null, rate_plan_id?: int|null, nightly_rates?: array<string, int>}> $roomRequests
     */
    public function createReservation(
        Property $property,
        Guest $primaryGuest,
        CarbonInterface $checkIn,
        CarbonInterface $checkOut,
        array $roomRequests,
        string $source = 'direct',
        ?string $notes = null,
        bool $applyPropertyPolicy = true,
        ?BookingPolicy $policy = null,
        ?Allotment $allotment = null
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
            $notes,
            $applyPropertyPolicy,
            $policy,
            $allotment
        ): Reservation {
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
                        __('errors.outside_booking_horizon')
                    );
                }

                // Rooms held by allotments stay off sale, except the holds of the allotment booked for.
                $held = $this->holds->blockingByNight($property, (int) $roomTypeId, $dates, $allotment?->id);

                foreach ($invRows as $inv) {
                    $available = $inv->total_rooms - $inv->ooo_rooms - $inv->booked_count - ($held[$inv->stay_date->toDateString()] ?? 0);
                    if ($available < $neededQty) {
                        throw new BookingConflictException(
                            __('errors.room_type_full_on', ['date' => $inv->stay_date->toDateString()])
                        );
                    }
                    $inv->booked_count += $neededQty;
                    $inv->save();
                }
            }

            // 2. Create reservation header + primary guest link. Direct bookings carry the terms of the
            // plan they were sold on, or the property's current default; channel bookings follow the
            // channel's own policy instead.
            $policy = $applyPropertyPolicy ? ($policy ?? BookingPolicy::defaultFor($property)) : null;

            $reservation = Reservation::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'confirmation_code' => strtoupper($property->code . '-' . Str::random(8)),
                'primary_guest_id' => $primaryGuest->id,
                'status' => 'confirmed',
                'check_in_date' => CarbonImmutable::parse($checkIn)->toDateString(),
                'check_out_date' => CarbonImmutable::parse($checkOut)->toDateString(),
                'currency_code' => $property->currency_code,
                'estimated_total_minor' => 0,
                'source' => $source,
                'notes' => $notes,
                'allotment_id' => $allotment?->id,
                'booking_policy_id' => $policy?->id,
                'policy_snapshot' => $policy?->toSnapshot(),
            ]);

            // 3. Create reservation_rooms + deterministic room_nights rows + locked nightly prices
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
                        throw new BookingConflictException(__('errors.room_not_usable'));
                    }
                }

                $resRoom = ReservationRoom::create([
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'reservation_id' => $reservation->id,
                    'room_type_id' => (int) $req['room_type_id'],
                    'room_id' => $roomId,
                    'rate_plan_id' => isset($req['rate_plan_id']) ? (int) $req['rate_plan_id'] : null,
                    'check_in_date' => $reservation->check_in_date->toDateString(),
                    'check_out_date' => $reservation->check_out_date->toDateString(),
                    'status' => 'active',
                ]);

                $firstResRoomId ??= $resRoom->id;
                $this->lockRates($resRoom, $dates, $req['nightly_rates'] ?? null);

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

            $reservation->forceFill(['estimated_total_minor' => $this->stayTotal($reservation)])->save();

            return $reservation->load('reservationRooms');
        });
    }

    /**
     * Move a reservation room to a different physical room (same or different room type).
     */
    public function moveRoom(ReservationRoom $resRoom, Room $targetRoom): ReservationRoom
    {
        if ($resRoom->property_id !== $targetRoom->property_id || ! $targetRoom->is_active) {
            throw new BookingConflictException(__('errors.room_not_usable'));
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
                        throw new BookingHorizonException(__('errors.outside_booking_horizon'));
                    }

                    $held = $rtId === $targetRoom->room_type_id
                        ? $this->holds->blockingByNight((int) $resRoom->property_id, (int) $rtId, $dates, $this->allotmentOf((int) $resRoom->reservation_id))
                        : [];

                    foreach ($rows as $row) {
                        if ($rtId === $targetRoom->room_type_id) {
                            if (($row->total_rooms - $row->ooo_rooms - $row->booked_count - ($held[$row->stay_date->toDateString()] ?? 0)) < 1) {
                                throw new BookingConflictException(
                                    __('errors.room_type_full_on', ['date' => $row->stay_date->toDateString()])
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
    /**
     * Moves, shortens or extends every active room of a reservation to new dates, atomically.
     *
     * Only the nights that actually change are touched: dropped nights release inventory and
     * room blocks, added nights must be available (room-type inventory and, for assigned rooms,
     * the room itself). The estimated total is recomputed from the daily rates of the new nights.
     * Policy checks (status, business date) belong to the caller.
     *
     * By default nights kept from the old stay keep their price and only added nights are priced
     * at the daily rate. With `$nightlyPrices` for a booked room (keyed by reservation_room_id),
     * every night of its new stay is locked again at the given prices instead.
     *
     * @param  array<int, array<string, int>>|null  $nightlyPrices
     *
     * @throws BookingConflictException  when an added night is sold out or the assigned room is taken
     * @throws BookingHorizonException   when an added night is outside the inventory horizon
     */
    public function changeDates(Reservation $reservation, CarbonInterface $checkIn, CarbonInterface $checkOut, ?array $nightlyPrices = null): Reservation
    {
        $newIn = CarbonImmutable::parse($checkIn)->startOfDay();
        $newOut = CarbonImmutable::parse($checkOut)->startOfDay();

        if (! $newOut->gt($newIn)) {
            throw new \InvalidArgumentException('Check-out must be after check-in.');
        }

        $newNights = $this->inventory->expandNights($newIn, $newOut);

        return ReadCommittedTransaction::run(function () use ($reservation, $newIn, $newOut, $newNights, $nightlyPrices): Reservation {
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            $rooms = ReservationRoom::query()
                ->where('reservation_id', $locked->id)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($rooms->isEmpty()) {
                throw new \DomainException(__('errors.no_active_rooms'));
            }

            // Net change in sold rooms per room type and night.
            $delta = [];
            $plans = [];
            foreach ($rooms as $roomStay) {
                $oldNights = $this->inventory->expandNights(
                    CarbonImmutable::parse($roomStay->check_in_date),
                    CarbonImmutable::parse($roomStay->check_out_date),
                );
                $added = array_values(array_diff($newNights, $oldNights));
                $dropped = array_values(array_diff($oldNights, $newNights));
                $plans[] = [$roomStay, $added, $dropped];

                foreach ($added as $night) {
                    $delta[$roomStay->room_type_id][$night] = ($delta[$roomStay->room_type_id][$night] ?? 0) + 1;
                }
                foreach ($dropped as $night) {
                    $delta[$roomStay->room_type_id][$night] = ($delta[$roomStay->room_type_id][$night] ?? 0) - 1;
                }
            }

            // Lock inventory in the same global order as createReservation: (room_type_id, stay_date).
            ksort($delta);
            foreach ($delta as $roomTypeId => $byNight) {
                $byNight = array_filter($byNight, static fn (int $change): bool => $change !== 0);
                if ($byNight === []) {
                    continue;
                }
                ksort($byNight);

                $rows = RoomTypeDailyInventory::query()
                    ->where('property_id', $locked->property_id)
                    ->where('room_type_id', $roomTypeId)
                    ->whereIn('stay_date', array_keys($byNight))
                    ->orderBy('stay_date')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy(fn ($row) => CarbonImmutable::parse($row->stay_date)->toDateString());

                $held = $this->holds->blockingByNight((int) $locked->property_id, (int) $roomTypeId, array_keys($byNight), $locked->allotment_id === null ? null : (int) $locked->allotment_id);

                foreach ($byNight as $night => $change) {
                    $row = $rows->get($night);

                    if ($row === null) {
                        if ($change > 0) {
                            throw new BookingHorizonException(__('errors.outside_booking_horizon'));
                        }

                        continue;
                    }

                    if ($change > 0 && ($row->total_rooms - $row->ooo_rooms - $row->booked_count - ($held[$night] ?? 0)) < $change) {
                        throw new BookingConflictException(__('errors.room_type_full_on', ['date' => $night]));
                    }

                    $row->booked_count = max(0, (int) $row->booked_count + $change);
                    $row->save();
                }
            }

            foreach ($plans as [$roomStay, $added, $dropped]) {
                if ($roomStay->room_id !== null) {
                    if ($dropped !== []) {
                        RoomNight::query()
                            ->where('reservation_room_id', $roomStay->id)
                            ->whereIn('stay_date', $dropped)
                            ->delete();
                    }

                    // The unique room/night guard turns an occupied room into a BookingConflictException.
                    foreach ($added as $night) {
                        RoomNight::create([
                            'tenant_id' => $roomStay->tenant_id,
                            'property_id' => $roomStay->property_id,
                            'room_id' => $roomStay->room_id,
                            'stay_date' => $night,
                            'block_type' => 'reservation',
                            'reservation_room_id' => $roomStay->id,
                        ]);
                    }
                }

                $roomStay->check_in_date = $newIn->toDateString();
                $roomStay->check_out_date = $newOut->toDateString();
                $roomStay->save();

                if (isset($nightlyPrices[$roomStay->id])) {
                    // Every night of the new stay is priced again (a guest re-quoting on today's prices).
                    ReservationRoomRate::query()->where('reservation_room_id', $roomStay->id)->delete();
                    $this->lockRates($roomStay, $newNights, $nightlyPrices[$roomStay->id]);

                    continue;
                }

                // Nights kept from the old stay keep the price they were sold at; only new nights are priced now.
                if ($dropped !== []) {
                    ReservationRoomRate::query()
                        ->where('reservation_room_id', $roomStay->id)
                        ->whereIn('stay_date', $dropped)
                        ->delete();
                }
                $this->lockRates($roomStay, $added);
            }

            $locked->check_in_date = $newIn->toDateString();
            $locked->check_out_date = $newOut->toDateString();
            $locked->estimated_total_minor = $this->stayTotal($locked);
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Adds one room to an existing reservation for its full stay (group bookings).
     * Books room-type inventory, blocks the room when one is given, and locks each night at
     * `nightlyPrice` (a negotiated group price) or the daily rate.
     *
     * @throws BookingConflictException  when the room type is sold out or the room is taken
     * @throws BookingHorizonException   when a night is outside the inventory horizon
     */
    public function addRoom(Reservation $reservation, int $roomTypeId, ?int $roomId = null, ?int $nightlyPrice = null): ReservationRoom
    {
        return ReadCommittedTransaction::run(function () use ($reservation, $roomTypeId, $roomId, $nightlyPrice): ReservationRoom {
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $nights = $this->inventory->expandNights(
                CarbonImmutable::parse($locked->check_in_date),
                CarbonImmutable::parse($locked->check_out_date),
            );

            $rows = RoomTypeDailyInventory::query()
                ->where('property_id', $locked->property_id)
                ->where('room_type_id', $roomTypeId)
                ->whereIn('stay_date', $nights)
                ->orderBy('stay_date')
                ->lockForUpdate()
                ->get();

            if ($rows->count() !== count($nights)) {
                throw new BookingHorizonException(__('errors.outside_booking_horizon'));
            }

            $held = $this->holds->blockingByNight((int) $locked->property_id, $roomTypeId, $nights, $locked->allotment_id === null ? null : (int) $locked->allotment_id);

            foreach ($rows as $row) {
                if (($row->total_rooms - $row->ooo_rooms - $row->booked_count - ($held[$row->stay_date->toDateString()] ?? 0)) < 1) {
                    throw new BookingConflictException(__('errors.room_type_full_on', ['date' => $row->stay_date->toDateString()]));
                }
                $row->booked_count += 1;
                $row->save();
            }

            if ($roomId !== null) {
                $room = Room::query()
                    ->where('property_id', $locked->property_id)
                    ->where('room_type_id', $roomTypeId)
                    ->where('is_active', true)
                    ->find($roomId);

                if ($room === null) {
                    throw new BookingConflictException(__('errors.room_not_of_type'));
                }
            }

            $roomStay = ReservationRoom::create([
                'tenant_id' => $locked->tenant_id,
                'property_id' => $locked->property_id,
                'reservation_id' => $locked->id,
                'room_type_id' => $roomTypeId,
                'room_id' => $roomId,
                'check_in_date' => CarbonImmutable::parse($locked->check_in_date)->toDateString(),
                'check_out_date' => CarbonImmutable::parse($locked->check_out_date)->toDateString(),
                'status' => 'active',
            ]);

            if ($roomId !== null) {
                // The unique room/night guard turns a taken room into a BookingConflictException.
                foreach ($nights as $night) {
                    RoomNight::create([
                        'tenant_id' => $locked->tenant_id,
                        'property_id' => $locked->property_id,
                        'room_id' => $roomId,
                        'stay_date' => $night,
                        'block_type' => 'reservation',
                        'reservation_room_id' => $roomStay->id,
                    ]);
                }
            }

            $this->lockRates($roomStay, $nights, $nightlyPrice !== null ? array_fill_keys($nights, $nightlyPrice) : null);

            $locked->estimated_total_minor = $this->stayTotal($locked);
            $locked->save();

            return $roomStay->fresh(['room', 'roomType']);
        });
    }

    /**
     * Releases one room of a multi-room reservation: frees its inventory and room blocks and drops
     * it from the total. The reservation itself stays; its last active room cannot be released.
     */
    public function releaseRoom(ReservationRoom $roomStay): ReservationRoom
    {
        return ReadCommittedTransaction::run(function () use ($roomStay): ReservationRoom {
            /** @var Reservation $locked */
            $locked = Reservation::query()->whereKey($roomStay->reservation_id)->lockForUpdate()->firstOrFail();

            /** @var ReservationRoom $current */
            $current = ReservationRoom::query()->whereKey($roomStay->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'active') {
                throw new \DomainException(__('errors.room_line_released'));
            }

            $activeCount = ReservationRoom::query()
                ->where('reservation_id', $locked->id)
                ->where('status', 'active')
                ->count();
            if ($activeCount <= 1) {
                throw new \DomainException(__('errors.last_room'));
            }

            $nights = $this->inventory->expandNights(
                CarbonImmutable::parse($current->check_in_date),
                CarbonImmutable::parse($current->check_out_date),
            );

            $rows = RoomTypeDailyInventory::query()
                ->where('property_id', $current->property_id)
                ->where('room_type_id', $current->room_type_id)
                ->whereIn('stay_date', $nights)
                ->orderBy('stay_date')
                ->lockForUpdate()
                ->get();
            foreach ($rows as $row) {
                $row->booked_count = max(0, (int) $row->booked_count - 1);
                $row->save();
            }

            RoomNight::query()->where('reservation_room_id', $current->id)->delete();

            $current->status = 'cancelled';
            $current->save();

            $locked->estimated_total_minor = $this->stayTotal($locked);
            $locked->save();

            return $current;
        });
    }

    /** Re-locks every active room's nights at today's daily rates (a paid upgrade) and updates the total. */
    public function repriceFromDailyRates(Reservation $reservation): Reservation
    {
        $rooms = ReservationRoom::query()
            ->where('reservation_id', $reservation->id)
            ->where('status', 'active')
            ->get();

        foreach ($rooms as $roomStay) {
            ReservationRoomRate::query()->where('reservation_room_id', $roomStay->id)->delete();
            $this->lockRates($roomStay, $this->inventory->expandNights(
                CarbonImmutable::parse($roomStay->check_in_date),
                CarbonImmutable::parse($roomStay->check_out_date),
            ));
        }

        $reservation->forceFill(['estimated_total_minor' => $this->stayTotal($reservation)])->save();

        return $reservation;
    }

    /**
     * Locks the price of the given nights for one booked room: an explicit price when given,
     * otherwise the room type's daily rate, otherwise its base rate. Nights already locked are kept.
     *
     * @param  list<string>  $nights
     * @param  array<string, int>|null  $prices
     * @return int sum of the prices locked by this call
     */
    public function lockRates(ReservationRoom $roomStay, array $nights, ?array $prices = null): int
    {
        if ($nights === []) {
            return 0;
        }

        $daily = DailyRate::query()
            ->where('property_id', $roomStay->property_id)
            ->where('room_type_id', $roomStay->room_type_id)
            ->whereIn('stay_date', $nights)
            ->get()
            ->mapWithKeys(fn (DailyRate $rate): array => [CarbonImmutable::parse($rate->stay_date)->toDateString() => (int) $rate->rate_minor]);

        $alreadyLocked = ReservationRoomRate::query()
            ->where('reservation_room_id', $roomStay->id)
            ->whereIn('stay_date', $nights)
            ->pluck('stay_date')
            ->map(fn ($date): string => CarbonImmutable::parse($date)->toDateString())
            ->all();

        $baseRate = null;
        $sum = 0;
        foreach ($nights as $night) {
            if (in_array($night, $alreadyLocked, true)) {
                continue;
            }

            if (isset($prices[$night])) {
                $price = (int) $prices[$night];
            } elseif ($daily->has($night)) {
                $price = (int) $daily->get($night);
            } else {
                $baseRate ??= (int) $roomStay->roomType()->value('base_rate_minor');
                $price = $baseRate;
            }

            ReservationRoomRate::create([
                'tenant_id' => $roomStay->tenant_id,
                'property_id' => $roomStay->property_id,
                'reservation_room_id' => $roomStay->id,
                'stay_date' => $night,
                'rate_minor' => max(0, $price),
            ]);
            $sum += max(0, $price);
        }

        return $sum;
    }

    /** Sum of the locked nightly prices of every active room. */
    /**
     * What the stay costs the guest: every active room's locked nightly prices with the property's
     * taxes and service, worked out per night exactly as Night Audit will post them. Cancellation
     * and no-show fees and deposits are taken on this total, however the stay was booked.
     */
    public function stayTotal(Reservation $reservation): int
    {
        $rules = TaxRule::query()
            ->where('property_id', $reservation->property_id)
            ->where('is_active', true)
            ->orderBy('calculation_order')
            ->get();

        $nightly = ReservationRoomRate::query()
            ->whereIn('reservation_room_id', ReservationRoom::query()
                ->where('reservation_id', $reservation->id)
                ->where('status', 'active')
                ->select('id'))
            ->pluck('rate_minor');

        return (int) $nightly->sum(fn ($rate): int => (int) $this->taxes->calculate((int) $rate, $rules)['total_minor']);
    }

    /** The locked room prices alone, without taxes or service. */
    public function lockedTotal(Reservation $reservation): int
    {
        return (int) ReservationRoomRate::query()
            ->whereIn('reservation_room_id', ReservationRoom::query()
                ->where('reservation_id', $reservation->id)
                ->where('status', 'active')
                ->select('id'))
            ->sum('rate_minor');
    }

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
                throw new BookingHorizonException(__('errors.outside_booking_horizon'));
            }

            $held = $this->holds->blockingByNight((int) $resRoom->property_id, (int) $resRoom->room_type_id, $extraDates, $this->allotmentOf((int) $resRoom->reservation_id));

            foreach ($invRows as $inv) {
                if (($inv->total_rooms - $inv->ooo_rooms - $inv->booked_count - ($held[$inv->stay_date->toDateString()] ?? 0)) < 1) {
                    throw new BookingConflictException(
                        __('errors.room_type_full_on', ['date' => $inv->stay_date->toDateString()])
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

            $this->lockRates($resRoom, $extraDates);

            $resRoom->check_out_date = $newOut->toDateString();
            $resRoom->save();

            $reservation = $resRoom->reservation;
            if ($newOut->gt($reservation->check_out_date)) {
                $reservation->check_out_date = $newOut->toDateString();
            }
            $reservation->estimated_total_minor = $this->stayTotal($reservation);
            $reservation->save();

            return $resRoom->fresh();
        });
    }

    /** The allotment a reservation was booked for: its holds are free for that reservation. */
    private function allotmentOf(int $reservationId): ?int
    {
        $id = Reservation::withoutGlobalScopes()->whereKey($reservationId)->value('allotment_id');

        return $id === null ? null : (int) $id;
    }
}
