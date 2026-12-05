<?php

namespace App\Services\Channels;

use App\Events\TapeChartUpdated;
use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\ChannelSyncLog;
use App\Models\Property;
use App\Models\RateRestriction;
use Carbon\CarbonPeriod;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ChannelManagerService
{
    public function __construct(
        private readonly ChannelAdapterInterface $adapter = new StandardOtaChannelAdapter(),
    ) {}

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
        $ratePlanIds = $mappings->pluck('rate_plan_id')->unique()->values()->all();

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

        // Rate restrictions indexed by rate_plan_id & stay_date
        $restrictions = RateRestriction::query()
            ->whereIn('rate_plan_id', $ratePlanIds)
            ->where('stay_date', '>=', $startDate)
            ->where('stay_date', '<', $endDate)
            ->get();

        $restrictionMap = [];
        foreach ($restrictions as $r) {
            $restrictionMap[$r->rate_plan_id][$r->stay_date->toDateString()] = $r;
        }

        $updates = [];

        foreach ($mappings as $mapping) {
            $totalRooms = (int) ($roomCountsByType[$mapping->room_type_id] ?? 0);
            $ratePlan = $mapping->ratePlan;

            foreach ($dates as $date) {
                $blocked = $blockedMap[$mapping->room_type_id][$date] ?? 0;
                $available = max(0, $totalRooms - $blocked);
                $rule = $restrictionMap[$mapping->rate_plan_id][$date] ?? null;

                $rateMinor = ($rule && $rule->rate_override_minor !== null)
                    ? $rule->rate_override_minor
                    : ($ratePlan?->base_rate_minor ?? 0);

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
     * Ingest an inbound OTA reservation idempotently, allocate an available physical room,
     * lock room_nights atomically, and broadcast a live TapeChartUpdated event.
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

        $result = DB::transaction(function () use ($property, $connection, $otaBooking, $externalBookingId) {
            // 1. Idempotency check
            $existingLog = ChannelSyncLog::withoutGlobalScopes()
                ->where('tenant_id', $property->tenant_id)
                ->where('channel_connection_id', $connection->id)
                ->where('direction', 'pull_reservation')
                ->where('external_event_id', $externalBookingId)
                ->lockForUpdate()
                ->first();

            if ($existingLog) {
                return [
                    'idempotent_skip' => true,
                    'status' => 'already_ingested',
                    'external_booking_id' => $externalBookingId,
                ];
            }

            // 2. Resolve OTA room/rate mapping
            $extRoomId = (string) ($otaBooking['external_room_id'] ?? '');
            $extRateId = (string) ($otaBooking['external_rate_id'] ?? '');

            $mapping = ChannelRoomMapping::query()
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->where('channel_connection_id', $connection->id)
                ->where('external_room_id', $extRoomId)
                ->where('external_rate_id', $extRateId)
                ->where('is_active', true)
                ->first();

            if (! $mapping) {
                throw new DomainException("Unmapped OTA room/rate ({$extRoomId} / {$extRateId}) for {$connection->channel_code}.");
            }

            // 3. Expand stay dates [check_in, check_out)
            $checkIn = (string) $otaBooking['check_in'];
            $checkOut = (string) $otaBooking['check_out'];
            $period = CarbonPeriod::create($checkIn, '1 day', $checkOut)->excludeEndDate();
            $stayDates = [];
            foreach ($period as $day) {
                $stayDates[] = $day->toDateString();
            }

            if (empty($stayDates)) {
                throw new DomainException('OTA reservation check-out date must be after check-in date.');
            }

            // 4. Find an available physical room of the mapped room_type with zero conflicts
            $candidateRooms = DB::table('rooms')
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->where('room_type_id', $mapping->room_type_id)
                ->orderBy('room_number')
                ->lockForUpdate()
                ->get();

            $allocatedRoom = null;
            foreach ($candidateRooms as $candidate) {
                $hasConflict = DB::table('room_nights')
                    ->where('room_id', $candidate->id)
                    ->whereIn('stay_date', $stayDates)
                    ->lockForUpdate()
                    ->exists();

                if (! $hasConflict) {
                    $allocatedRoom = $candidate;
                    break;
                }
            }

            if (! $allocatedRoom) {
                throw new DomainException("OTA overbooking conflict: no available rooms for {$extRoomId} ({$checkIn} to {$checkOut}).");
            }

            // 5. Create or insert Guest record (schema-adaptive)
            $guestData = $otaBooking['guest'] ?? [];
            $firstName = (string) ($guestData['first_name'] ?? 'OTA');
            $lastName = (string) ($guestData['last_name'] ?? 'Guest');
            $guestCols = Schema::getColumnListing('guests');
            $guestInsert = $this->filterColumns($guestCols, [
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'uuid' => (string) Str::uuid(),
                'full_name' => trim("{$firstName} {$lastName}"),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $guestData['email'] ?? null,
                'phone' => $guestData['phone'] ?? null,
                'nationality_code' => $guestData['nationality_code'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $guestId = DB::table('guests')->insertGetId($guestInsert);

            // 6. Create Reservation & ReservationRoom records (schema-adaptive)
            $totalMinor = (int) ($otaBooking['total_minor'] ?? 0);
            $nightsCount = count($stayDates);
            $perNightMinor = $nightsCount > 0 ? intdiv($totalMinor, $nightsCount) : 0;
            $resCode = 'OTA-' . strtoupper($connection->channel_code) . '-' . Str::upper(Str::random(6));

            $resCols = Schema::getColumnListing('reservations');
            $resInsert = $this->filterColumns($resCols, [
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'uuid' => (string) Str::uuid(),
                'confirmation_code' => $resCode,
                'code' => $resCode,
                'currency_code' => strtoupper((string) ($otaBooking['currency'] ?? 'IDR')),
                'booking_code' => $resCode,
                'reservation_number' => $resCode,
                'guest_id' => $guestId,
                'primary_guest_id' => $guestId,
                'status' => 'confirmed',
                'source' => $connection->channel_code,
                'channel' => $connection->channel_code,
                'external_reference' => $externalBookingId,
                'check_in' => $checkIn,
                'check_in_date' => $checkIn,
                'check_out' => $checkOut,
                'check_out_date' => $checkOut,
                'nights' => $nightsCount,
                'adults' => (int) ($otaBooking['adults'] ?? 2),
                'children' => (int) ($otaBooking['children'] ?? 0),
                'currency' => strtoupper((string) ($otaBooking['currency'] ?? 'IDR')),
                'subtotal_minor' => $totalMinor,
                'tax_minor' => 0,
                'total_minor' => $totalMinor,
                'total_amount_minor' => $totalMinor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $reservationId = DB::table('reservations')->insertGetId($resInsert);

            $resRoomCols = Schema::getColumnListing('reservation_rooms');
            $resRoomInsert = $this->filterColumns($resRoomCols, [
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'reservation_id' => $reservationId,
                'room_type_id' => $mapping->room_type_id,
                'room_id' => $allocatedRoom->id,
                'rate_plan_id' => $mapping->rate_plan_id,
                'check_in' => $checkIn,
                'check_in_date' => $checkIn,
                'check_out' => $checkOut,
                'check_out_date' => $checkOut,
                'adults' => (int) ($otaBooking['adults'] ?? 2),
                'children' => (int) ($otaBooking['children'] ?? 0),
                'uuid' => (string) Str::uuid(),
                'rate_per_night_minor' => $perNightMinor,
                'nightly_rate_minor' => $perNightMinor,
                'room_rate_minor' => $perNightMinor,
                'base_rate_minor' => $perNightMinor,
                'currency_code' => strtoupper((string) ($otaBooking['currency'] ?? 'IDR')),
                'total_minor' => $totalMinor,
                'total_amount_minor' => $totalMinor,
                'status' => 'confirmed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $reservationRoomId = DB::table('reservation_rooms')->insertGetId($resRoomInsert);

            // 7. Lock room_nights atomically
            $now = now();
            $nightRows = [];
            foreach ($stayDates as $date) {
                $nightRows[] = [
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'room_id' => $allocatedRoom->id,
                    'stay_date' => $date,
                    'block_type' => 'reservation',
                    'reservation_room_id' => $reservationRoomId,
                    'maintenance_ticket_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('room_nights')->insert($nightRows);

            // 8. Record idempotency sync log
            ChannelSyncLog::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'channel_connection_id' => $connection->id,
                'direction' => 'pull_reservation',
                'external_event_id' => $externalBookingId,
                'status' => 'success',
                'payload_snapshot' => $otaBooking,
                'processed_at' => now(),
            ]);

            return [
                'idempotent_skip' => false,
                'status' => 'ingested',
                'external_booking_id' => $externalBookingId,
                'reservation_id' => $reservationId,
                'reservation_room_id' => $reservationRoomId,
                'room_id' => (int) $allocatedRoom->id,
                'room_number' => $allocatedRoom->room_number,
                'dates' => $stayDates,
            ];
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
     * @param  array<int, string>  $columns
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function filterColumns(array $columns, array $values): array
    {
        return array_intersect_key($values, array_flip($columns));
    }
}
