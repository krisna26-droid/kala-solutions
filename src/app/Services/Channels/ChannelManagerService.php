<?php

namespace App\Services\Channels;

use App\Events\TapeChartUpdated;
use App\Models\AuditLog;
use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\ChannelSyncLog;
use App\Models\Property;
use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\Guest;
use App\Models\Reservation;
use App\Services\Pricing\RateRestrictionService;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Services\Booking\AllotmentHolds;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReadCommittedTransaction;
use App\Services\Booking\ReservationBookingService;
use App\Services\Operations\FrontDeskService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use DomainException;
use Illuminate\Support\Facades\DB;

class ChannelManagerService
{
    public function __construct(
        private readonly ReservationBookingService $bookingService,
        private readonly InventoryHorizonService $horizonService,
        private readonly TenantContext $tenantContext,
        private readonly ChannelAdapterInterface $adapter = new StandardOtaChannelAdapter(),
    ) {}

    /**
     * The guest cancelled on the channel: cancel the stay here through the same path as a
     * front-desk cancellation (rooms, nights and inventory released, open payment links closed;
     * channel bookings carry no property policy, so no fee). Safe to replay. A stay that has
     * already arrived is never cancelled from outside; staff handle it.
     *
     * @return array{status: string, external_booking_id: string, reservation_id: int, confirmation_code: string}
     */
    public function cancelReservation(Property $property, ChannelConnection $connection, string $externalBookingId): array
    {
        if (! $connection->is_active) {
            throw new DomainException("Channel connection [{$connection->channel_code}] is inactive.");
        }

        $tenant = Tenant::query()->findOrFail($property->tenant_id);

        $result = $this->tenantContext->runAs($tenant, function () use ($property, $connection, $externalBookingId): array {
            $reservation = $this->reservationForChannelBooking($property, $connection, $externalBookingId);
            if ($reservation === null) {
                throw new OtaEventRejectedException("Unknown {$connection->channel_code} booking {$externalBookingId}.", 404);
            }

            $answer = [
                'external_booking_id' => $externalBookingId,
                'reservation_id' => (int) $reservation->id,
                'confirmation_code' => (string) $reservation->confirmation_code,
            ];

            $alreadyLogged = ChannelSyncLog::query()
                ->where('channel_connection_id', $connection->id)
                ->where('direction', 'cancel_reservation')
                ->where('external_event_id', $externalBookingId)
                ->exists();
            if ($alreadyLogged || $reservation->status === 'cancelled') {
                $this->logCancellation($property, $connection, $externalBookingId, $reservation, 'duplicate_skipped');

                return ['status' => 'already_cancelled'] + $answer;
            }

            if ($reservation->status !== 'confirmed') {
                throw new OtaEventRejectedException(
                    "Reservation {$reservation->confirmation_code} is {$reservation->status}; a channel cancellation is only applied before arrival.",
                    409,
                );
            }

            $released = $reservation->reservationRooms()->where('status', 'active')->whereNotNull('room_id')->first();
            $dates = $this->horizonService->expandNights($reservation->check_in_date, $reservation->check_out_date);

            app(FrontDeskService::class)->cancel(
                $reservation,
                null,
                "Cancelled on {$connection->channel_code} (booking {$externalBookingId})",
            );
            $this->logCancellation($property, $connection, $externalBookingId, $reservation, 'success');

            return ['status' => 'cancelled'] + $answer + ['_released' => $released === null ? null : [
                'room_id' => (int) $released->room_id,
                'reservation_room_id' => (int) $released->id,
                'dates' => $dates,
            ]];
        });

        $released = $result['_released'] ?? null;
        unset($result['_released']);
        if ($released !== null) {
            // The tape chart frees the room live, as it shows a new channel booking live.
            event(new TapeChartUpdated(
                tenantId: $property->tenant_id,
                propertyId: $property->id,
                action: 'ota_booking_cancelled',
                fromRoomId: $released['room_id'],
                toRoomId: $released['room_id'],
                reservationRoomId: $released['reservation_room_id'],
                dates: $released['dates'],
            ));
        }

        return $result;
    }

    /**
     * The guest changed their booking on the channel: move the stay to the channel's dates (only
     * when every new night is free; otherwise nothing changes), take the corrected guest details
     * and the channel's total. A change of room type is refused for staff to handle. Each distinct
     * change is applied once; a replay is acknowledged as already applied.
     *
     * @param  array<string, mixed>  $otaBooking  the full booking as the channel now has it
     * @return array{status: string, external_booking_id: string, reservation_id: int, confirmation_code: string}
     */
    public function modifyReservation(Property $property, ChannelConnection $connection, array $otaBooking): array
    {
        if (! $connection->is_active) {
            throw new DomainException("Channel connection [{$connection->channel_code}] is inactive.");
        }

        $externalBookingId = (string) ($otaBooking['external_booking_id'] ?? '');
        $tenant = Tenant::query()->findOrFail($property->tenant_id);

        $result = $this->tenantContext->runAs($tenant, function () use ($property, $connection, $otaBooking, $externalBookingId): array {
            $reservation = $this->reservationForChannelBooking($property, $connection, $externalBookingId);
            if ($reservation === null) {
                throw new OtaEventRejectedException("Unknown {$connection->channel_code} booking {$externalBookingId}.", 404);
            }

            $answer = [
                'external_booking_id' => $externalBookingId,
                'reservation_id' => (int) $reservation->id,
                'confirmation_code' => (string) $reservation->confirmation_code,
            ];

            // One log row per distinct version of the booking: the same change sent twice is applied once.
            $eventKey = hash('sha256', $externalBookingId . '|' . json_encode($this->normalised($otaBooking)));
            $alreadyApplied = ChannelSyncLog::query()
                ->where('channel_connection_id', $connection->id)
                ->where('direction', 'modify_reservation')
                ->where('external_event_id', $eventKey)
                ->exists();
            if ($alreadyApplied) {
                return ['status' => 'already_applied'] + $answer;
            }

            if ($reservation->status !== 'confirmed') {
                throw new OtaEventRejectedException(
                    "Reservation {$reservation->confirmation_code} is {$reservation->status}; a channel change is only applied to a confirmed stay before arrival.",
                    409,
                );
            }

            $roomType = $this->mappedRoomType($property, $connection, $otaBooking);
            $stays = $reservation->reservationRooms()->where('status', 'active')->get();
            if ($stays->isEmpty() || $stays->contains(fn ($stay): bool => (int) $stay->room_type_id !== (int) $roomType->id)) {
                throw new OtaEventRejectedException(
                    "The channel moved {$reservation->confirmation_code} to another room type; staff need to move the room from the reservation page.",
                    409,
                );
            }

            $checkIn = CarbonImmutable::parse((string) $otaBooking['check_in'])->startOfDay();
            $checkOut = CarbonImmutable::parse((string) $otaBooking['check_out'])->startOfDay();
            $from = ['check_in' => $reservation->check_in_date->toDateString(), 'check_out' => $reservation->check_out_date->toDateString()];
            $datesChanged = $from['check_in'] !== $checkIn->toDateString() || $from['check_out'] !== $checkOut->toDateString();

            if ($datesChanged) {
                $this->ensureInventoryHorizon($property, $roomType, $checkIn, $this->horizonService->expandNights($checkIn, $checkOut));
                try {
                    // The channel has already sold the new dates: allotment holds do not turn it away.
                    app(AllotmentHolds::class)->ignoring(fn () => $this->bookingService->changeDates($reservation, $checkIn, $checkOut));
                } catch (BookingConflictException|BookingHorizonException $e) {
                    throw new OtaEventRejectedException("Cannot move {$reservation->confirmation_code} to the channel's new dates: {$e->getMessage()}", 409);
                }
            }

            $guestData = array_filter((array) ($otaBooking['guest'] ?? []), fn ($value): bool => $value !== null && $value !== '');
            $guest = Guest::query()->find($reservation->primary_guest_id);
            if ($guest !== null) {
                $guest->fill(array_intersect_key($guestData, array_flip(['first_name', 'last_name', 'email', 'phone'])))->save();
            }

            $reservation->refresh();
            $otaCurrency = strtoupper((string) ($otaBooking['currency'] ?? $property->currency_code));
            if ($otaCurrency === strtoupper((string) $property->currency_code) && isset($otaBooking['total_minor'])) {
                $reservation->forceFill(['estimated_total_minor' => (int) $otaBooking['total_minor']])->save();
            }

            ChannelSyncLog::query()->create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'channel_connection_id' => $connection->id,
                'direction' => 'modify_reservation',
                'external_event_id' => $eventKey,
                'status' => 'success',
                'payload_snapshot' => $otaBooking + ['kala_reservation_id' => $reservation->id],
                'processed_at' => now(),
            ]);
            AuditLog::create([
                'tenant_id' => $reservation->tenant_id,
                'actor_id' => null,
                'action' => 'reservation.modified_by_channel',
                'auditable_type' => Reservation::class,
                'auditable_id' => $reservation->id,
                'metadata' => [
                    'channel' => $connection->channel_code,
                    'external_booking_id' => $externalBookingId,
                    'dates' => ['from' => $from, 'to' => ['check_in' => $checkIn->toDateString(), 'check_out' => $checkOut->toDateString()]],
                    'estimated_total_minor' => (int) $reservation->estimated_total_minor,
                ],
            ]);

            $room = $datesChanged ? $reservation->reservationRooms()->where('status', 'active')->whereNotNull('room_id')->first() : null;

            return ['status' => 'modified'] + $answer + ['_moved' => $room === null ? null : [
                'room_id' => (int) $room->room_id,
                'reservation_room_id' => (int) $room->id,
                'dates' => $this->horizonService->expandNights($checkIn, $checkOut),
            ]];
        });

        $moved = $result['_moved'] ?? null;
        unset($result['_moved']);
        if ($moved !== null) {
            event(new TapeChartUpdated(
                tenantId: $property->tenant_id,
                propertyId: $property->id,
                action: 'ota_booking_modified',
                fromRoomId: $moved['room_id'],
                toRoomId: $moved['room_id'],
                reservationRoomId: $moved['reservation_room_id'],
                dates: $moved['dates'],
            ));
        }

        return $result;
    }

    /** @param  array<string, mixed>  $otaBooking */
    private function mappedRoomType(Property $property, ChannelConnection $connection, array $otaBooking): RoomType
    {
        $mapping = ChannelRoomMapping::query()
            ->where('property_id', $property->id)
            ->where('channel_connection_id', $connection->id)
            ->where('external_room_id', (string) ($otaBooking['external_room_id'] ?? ''))
            ->where('external_rate_id', (string) ($otaBooking['external_rate_id'] ?? ''))
            ->where('is_active', true)
            ->first();
        if ($mapping === null) {
            throw new DomainException(sprintf(
                'Unmapped OTA room/rate (%s / %s) for %s.',
                $otaBooking['external_room_id'] ?? '',
                $otaBooking['external_rate_id'] ?? '',
                $connection->channel_code
            ));
        }

        return RoomType::query()->where('property_id', $property->id)->findOrFail($mapping->room_type_id);
    }

    /**
     * The booking with keys sorted at every level, so the same content always hashes the same.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalised(array $data): array
    {
        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->normalised($value);
            }
        }

        return $data;
    }

    private function reservationForChannelBooking(Property $property, ChannelConnection $connection, string $externalBookingId): ?Reservation
    {
        $ingest = ChannelSyncLog::query()
            ->where('channel_connection_id', $connection->id)
            ->where('direction', 'pull_reservation')
            ->where('external_event_id', $externalBookingId)
            ->first();
        if ($ingest === null) {
            return null;
        }

        $reservationId = (int) ($ingest->payload_snapshot['kala_reservation_id'] ?? 0);
        $query = Reservation::query()->where('property_id', $property->id);

        // Bookings ingested before the link was stored are found by the note written at ingest.
        return $reservationId > 0
            ? $query->whereKey($reservationId)->first()
            : $query->where('source', $connection->channel_code)
                ->where('notes', "OTA {$connection->channel_code} booking {$externalBookingId}")
                ->latest('id')
                ->first();
    }

    private function logCancellation(Property $property, ChannelConnection $connection, string $externalBookingId, Reservation $reservation, string $status): void
    {
        // One row per booking (unique per connection, direction and booking): a replay keeps the first.
        ChannelSyncLog::query()->firstOrCreate(
            [
                'channel_connection_id' => $connection->id,
                'direction' => 'cancel_reservation',
                'external_event_id' => $externalBookingId,
            ],
            [
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'status' => $status,
                'payload_snapshot' => ['external_booking_id' => $externalBookingId, 'status' => 'cancelled', 'kala_reservation_id' => $reservation->id],
                'processed_at' => now(),
            ],
        );
    }

    /**
     * Compute real-time Availability, Rates, and Restrictions (ARI) per mapped OTA room/rate
     * across [startDate, startDate + days) by subtracting both reservations and OOO blocks.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildAriPayload(Property $property, ChannelConnection $connection, string $startDate, int $days = 14): array
    {
        $days = max(1, min($days, 90));
        $endDate = date('Y-m-d', strtotime("{$startDate} +{$days} days"));

        $period = CarbonPeriod::create($startDate, '1 day', $endDate)->excludeEndDate();
        $dates = [];
        foreach ($period as $day) {
            $dates[] = $day->toDateString();
        }

        $mappings = ChannelRoomMapping::query()
            ->with([
                'roomType' => static fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $property->tenant_id),
                'ratePlan' => static fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $property->tenant_id),
            ])
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->where('channel_connection_id', $connection->id)
            ->where('is_active', true)
            ->get();

        if ($mappings->isEmpty()) {
            return [];
        }

        $roomTypeIds = $mappings->pluck('room_type_id')->unique()->values()->all();

        // Total physical rooms per room_type
        $roomCountsByType = DB::table('rooms')
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->whereIn('room_type_id', $roomTypeIds)
            ->select('room_type_id', DB::raw('COUNT(*) as total_rooms'))
            ->groupBy('room_type_id')
            ->pluck('total_rooms', 'room_type_id')
            ->all();

        // Blocked room_nights (reservations + OOO) grouped by room_type_id & stay_date
        $blockedRows = DB::table('room_nights')
            ->join('rooms', 'rooms.id', '=', 'room_nights.room_id')
            ->where('room_nights.tenant_id', $property->tenant_id)
            ->where('room_nights.property_id', $property->id)
            ->whereIn('rooms.room_type_id', $roomTypeIds)
            ->where('room_nights.stay_date', '>=', $startDate)
            ->where('room_nights.stay_date', '<', $endDate)
            ->select('rooms.room_type_id', 'room_nights.stay_date', DB::raw('COUNT(*) as blocked_count'))
            ->groupBy('rooms.room_type_id', 'room_nights.stay_date')
            ->get();

        $blockedMap = [];
        foreach ($blockedRows as $row) {
            $blockedMap[$row->room_type_id][$row->stay_date] = (int) $row->blocked_count;
        }

        // Rooms sold per type and night, including bookings with no room assigned yet, and OOO rooms.
        $inventoryMap = [];
        foreach (DB::table('room_type_daily_inventory')
            ->where('property_id', $property->id)
            ->whereIn('room_type_id', $roomTypeIds)
            ->where('stay_date', '>=', $startDate)
            ->where('stay_date', '<', $endDate)
            ->get(['room_type_id', 'stay_date', 'total_rooms', 'ooo_rooms', 'booked_count']) as $row) {
            $inventoryMap[(int) $row->room_type_id][substr((string) $row->stay_date, 0, 10)]
                = (int) $row->total_rooms - (int) $row->ooo_rooms - (int) $row->booked_count;
        }

        // Rooms held by allotments are not offered to channels until released.
        $heldMap = app(AllotmentHolds::class)->heldByTypeAndNight($property, array_map('intval', $roomTypeIds), $dates);

        // Price and rule per plan and night; derived plans follow their parent (C3.2).
        $pricing = app(RateRestrictionService::class);
        $nightsByPlan = [];
        foreach ($mappings as $mapping) {
            if ($mapping->ratePlan !== null && ! isset($nightsByPlan[$mapping->rate_plan_id])) {
                $nightsByPlan[$mapping->rate_plan_id] = $pricing->effectiveNights($mapping->ratePlan, $dates);
            }
        }

        $updates = [];

        foreach ($mappings as $mapping) {
            $totalRooms = (int) ($roomCountsByType[$mapping->room_type_id] ?? 0);

            foreach ($dates as $date) {
                $blocked = $blockedMap[$mapping->room_type_id][$date] ?? 0;
                // Free physical rooms, capped by what inventory has left to sell: room nights alone
                // miss bookings that have no room assigned yet.
                $free = $totalRooms - $blocked;
                if (isset($inventoryMap[(int) $mapping->room_type_id][$date])) {
                    $free = min($free, $inventoryMap[(int) $mapping->room_type_id][$date]);
                }
                $available = max(0, $free - ($heldMap[(int) $mapping->room_type_id][$date] ?? 0));
                $night = $nightsByPlan[$mapping->rate_plan_id][$date] ?? null;
                $rule = $night['rule'] ?? null;
                $rateMinor = $night['rate_minor'] ?? 0;

                $stopSell = ($rule && $rule->stop_sell) || $available === 0;

                $updates[] = [
                    'external_room_id' => $mapping->external_room_id,
                    'external_rate_id' => $mapping->external_rate_id,
                    'stay_date' => $date,
                    'available_units' => $available,
                    'rate_minor' => $rateMinor,
                    'min_los' => $rule?->min_los ?? 1,
                    'max_los' => $rule?->max_los,
                    'closed_to_arrival' => (bool) ($rule?->closed_to_arrival ?? false),
                    'closed_to_departure' => (bool) ($rule?->closed_to_departure ?? false),
                    'stop_sell' => $stopSell,
                ];
            }
        }

        return $updates;
    }

    /**
     * Push ARI updates to the connected OTA channel and record an audit log.
     *
     * @return array<string, mixed>
     */
    public function pushAri(Property $property, ChannelConnection $connection, string $startDate, int $days = 14): array
    {
        if (! $connection->is_active) {
            throw new DomainException("Channel connection [{$connection->channel_code}] is inactive.");
        }

        $ariItems = $this->buildAriPayload($property, $connection, $startDate, $days);
        $receipt = $this->adapter->pushAriBatch($connection, $ariItems);

        $connection->update(['last_synced_at' => now()]);

        ChannelSyncLog::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'channel_connection_id' => $connection->id,
            'direction' => 'push_ari',
            'external_event_id' => $receipt['batch_id'],
            'status' => 'success',
            'payload_snapshot' => [
                'start_date' => $startDate,
                'days' => $days,
                'items' => $ariItems,
            ],
            'processed_at' => now(),
        ]);

        return [
            'batch_id' => $receipt['batch_id'],
            'items_pushed' => count($ariItems),
            'items' => $ariItems,
        ];
    }

    /**
     * Ingest an inbound OTA reservation idempotently.
     *
     * The booking goes through ReservationBookingService, the same path as front-desk
     * and direct bookings, so room_type_daily_inventory.booked_count, room_nights,
     * reservation_rooms (status "active") and reservation_guests stay consistent and the
     * reservation can be checked in, charged by night audit and cancelled normally.
     *
     * @param  array<string, mixed>  $otaBooking
     * @return array<string, mixed>
     */
    public function ingestReservation(Property $property, ChannelConnection $connection, array $otaBooking): array
    {
        if (! $connection->is_active) {
            throw new DomainException("Channel connection [{$connection->channel_code}] is inactive.");
        }

        $externalBookingId = (string) ($otaBooking['external_booking_id'] ?? '');
        if ($externalBookingId === '') {
            throw new DomainException('OTA booking payload is missing external_booking_id.');
        }

        $tenant = Tenant::query()->findOrFail($property->tenant_id);

        $result = $this->tenantContext->runAs($tenant, function () use ($property, $connection, $otaBooking, $externalBookingId): array {
            $mapping = ChannelRoomMapping::query()
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->where('channel_connection_id', $connection->id)
                ->where('external_room_id', (string) ($otaBooking['external_room_id'] ?? ''))
                ->where('external_rate_id', (string) ($otaBooking['external_rate_id'] ?? ''))
                ->where('is_active', true)
                ->first();

            if (! $mapping) {
                throw new DomainException(sprintf(
                    'Unmapped OTA room/rate (%s / %s) for %s.',
                    $otaBooking['external_room_id'] ?? '',
                    $otaBooking['external_rate_id'] ?? '',
                    $connection->channel_code
                ));
            }

            $roomType = RoomType::query()
                ->where('property_id', $property->id)
                ->findOrFail($mapping->room_type_id);

            $checkIn = CarbonImmutable::parse((string) $otaBooking['check_in'])->startOfDay();
            $checkOut = CarbonImmutable::parse((string) $otaBooking['check_out'])->startOfDay();
            if ($checkOut->lte($checkIn)) {
                throw new DomainException('OTA reservation check-out date must be after check-in date.');
            }
            $stayDates = $this->horizonService->expandNights($checkIn, $checkOut);

            $this->ensureInventoryHorizon($property, $roomType, $checkIn, $stayDates);

            return ReadCommittedTransaction::run(function () use (
                $property,
                $connection,
                $otaBooking,
                $externalBookingId,
                $roomType,
                $checkIn,
                $checkOut,
                $stayDates
            ): array {
                // 1. Idempotency (also guarded by unique channel_sync_idempotency_unique)
                $alreadyIngested = ChannelSyncLog::query()
                    ->where('channel_connection_id', $connection->id)
                    ->where('direction', 'pull_reservation')
                    ->where('external_event_id', $externalBookingId)
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyIngested) {
                    return [
                        'idempotent_skip' => true,
                        'status' => 'already_ingested',
                        'external_booking_id' => $externalBookingId,
                    ];
                }

                // 2. Primary guest
                $guestData = (array) ($otaBooking['guest'] ?? []);
                $guest = Guest::create([
                    'tenant_id' => $property->tenant_id,
                    'first_name' => (string) ($guestData['first_name'] ?? 'OTA'),
                    'last_name' => (string) ($guestData['last_name'] ?? 'Guest'),
                    'email' => $guestData['email'] ?? null,
                    'phone' => $guestData['phone'] ?? null,
                ]);
                if (! empty($guestData['nationality_code'])) {
                    // nationality_code is not mass-assignable on Guest yet.
                    $guest->forceFill(['nationality_code' => strtoupper((string) $guestData['nationality_code'])])->save();
                }

                // 3. Reserve through the shared booking service, trying active rooms in order
                [$reservation, $room] = $this->bookFirstAvailableRoom(
                    $property,
                    $roomType,
                    $guest,
                    $checkIn,
                    $checkOut,
                    $stayDates,
                    $connection->channel_code,
                    "OTA {$connection->channel_code} booking {$externalBookingId}"
                );

                $otaCurrency = strtoupper((string) ($otaBooking['currency'] ?? $property->currency_code));
                if ($otaCurrency === strtoupper((string) $property->currency_code)) {
                    $reservation->estimated_total_minor = (int) ($otaBooking['total_minor'] ?? $reservation->estimated_total_minor);
                    $reservation->save();
                }

                $reservationRoom = $reservation->reservationRooms->first();

                // 4. Idempotency record
                ChannelSyncLog::create([
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'channel_connection_id' => $connection->id,
                    'direction' => 'pull_reservation',
                    'external_event_id' => $externalBookingId,
                    'status' => 'success',
                    // Keeps the link to the stay, so a later cancellation from the channel finds it.
                    'payload_snapshot' => $otaBooking + ['kala_reservation_id' => $reservation->id],
                    'processed_at' => now(),
                ]);

                return [
                    'idempotent_skip' => false,
                    'status' => 'ingested',
                    'external_booking_id' => $externalBookingId,
                    'reservation_id' => $reservation->id,
                    'confirmation_code' => $reservation->confirmation_code,
                    'reservation_room_id' => $reservationRoom->id,
                    'room_id' => (int) $room->id,
                    'room_number' => $room->room_number,
                    'dates' => $stayDates,
                ];
            });
        });

        if (! $result['idempotent_skip']) {
            event(new TapeChartUpdated(
                tenantId: $property->tenant_id,
                propertyId: $property->id,
                action: 'ota_booking_ingested',
                fromRoomId: $result['room_id'],
                toRoomId: $result['room_id'],
                reservationRoomId: $result['reservation_room_id'],
                dates: $result['dates'],
            ));
        }

        return $result;
    }

    /**
     * @param  list<string>  $stayDates
     * @return array{0: \App\Models\Reservation, 1: Room}
     */
    private function bookFirstAvailableRoom(
        Property $property,
        RoomType $roomType,
        Guest $guest,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        array $stayDates,
        string $source,
        string $notes
    ): array {
        $candidateRooms = Room::query()
            ->where('property_id', $property->id)
            ->where('room_type_id', $roomType->id)
            ->where('is_active', true)
            ->whereNotExists(function ($q) use ($stayDates): void {
                $q->select(DB::raw(1))
                    ->from('room_nights')
                    ->whereColumn('room_nights.room_id', 'rooms.id')
                    ->whereIn('room_nights.stay_date', $stayDates);
            })
            ->orderBy('room_number')
            ->get();

        foreach ($candidateRooms as $room) {
            try {
                // The channel has already sold the room: allotment holds do not turn the booking away.
                $reservation = app(AllotmentHolds::class)->ignoring(fn () => $this->bookingService->createReservation(
                    property: $property,
                    primaryGuest: $guest,
                    checkIn: $checkIn,
                    checkOut: $checkOut,
                    roomRequests: [['room_type_id' => $roomType->id, 'room_id' => $room->id]],
                    source: $source,
                    notes: $notes,
                    applyPropertyPolicy: false,
                ));

                return [$reservation, $room];
            } catch (BookingConflictException $e) {
                // Code 409 = this physical room was taken concurrently (room_nights unique key):
                // try the next room. Anything else (room type sold out) applies to every room.
                if ($e->getCode() !== 409) {
                    break;
                }
            }
        }

        throw new DomainException(sprintf(
            'OTA overbooking conflict: no available %s rooms from %s to %s.',
            $roomType->code,
            $checkIn->toDateString(),
            $checkOut->toDateString()
        ));
    }

    /**
     * @param  list<string>  $stayDates
     */
    private function ensureInventoryHorizon(Property $property, RoomType $roomType, CarbonImmutable $checkIn, array $stayDates): void
    {
        $existing = RoomTypeDailyInventory::query()
            ->where('property_id', $property->id)
            ->where('room_type_id', $roomType->id)
            ->whereIn('stay_date', $stayDates)
            ->count();

        if ($existing < count($stayDates)) {
            $this->horizonService->generateHorizonForRoomType(
                $roomType,
                $checkIn,
                (int) config('kala.inventory_horizon_months', 18)
            );
        }
    }
}
