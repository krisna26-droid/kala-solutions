<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\Allotment;
use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\MaintenanceTicket;
use App\Models\MarketSegment;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationAddon;
use App\Models\ReservationGuest;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\User;
use App\Services\Booking\AllotmentHolds;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Booking\RoomMoveRules;
use App\Services\Finance\FolioService;
use App\Services\Operations\FrontDeskService;
use App\Services\Payments\PaymentLinkCanceller;
use App\Services\Operations\TapeChartService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use App\Support\ReservationTotals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReservationController extends Controller
{
    private const DATE_CHANGEABLE_STATUSES = ['confirmed', 'checked_in'];

    /**
     * Moves, shortens or extends a stay (C1.2a). Confirmed bookings may change both dates;
     * in-house guests only their departure. Inventory, room blocks and price follow the new nights.
     */
    public function changeDates(int $reservation, Request $request, ReservationBookingService $booking): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        $data = $request->validate([
            'check_in_date' => ['required', 'date_format:Y-m-d'],
            'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
        ]);

        $newIn = CarbonImmutable::parse($data['check_in_date'])->startOfDay();
        $newOut = CarbonImmutable::parse($data['check_out_date'])->startOfDay();
        $currentIn = CarbonImmutable::parse($model->check_in_date)->startOfDay();
        $currentOut = CarbonImmutable::parse($model->check_out_date)->startOfDay();
        $businessDate = $this->businessDate($property);
        $reject = fn (string $message): RedirectResponse => back()->withErrors(['dates' => $message]);

        if (! in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true)) {
            return $reject(__('errors.dates_change_not_allowed'));
        }

        if ($model->status === 'checked_in') {
            if (! $newIn->equalTo($currentIn)) {
                return $reject(__('errors.in_house_departure_only'));
            }
            if (! $newOut->gt($businessDate)) {
                return $reject(__('errors.check_out_after_business_date', ['date' => $businessDate->toDateString()]));
            }
        } elseif ($newIn->lt($businessDate)) {
            return $reject(__('errors.check_in_before_business_date', ['date' => $businessDate->toDateString()]));
        }

        if ($newIn->equalTo($currentIn) && $newOut->equalTo($currentOut)) {
            return back()->with('success', __('flash.dates_unchanged'));
        }

        $previousTotal = (int) $model->estimated_total_minor;

        try {
            $updated = $booking->changeDates($model, $newIn, $newOut);
        } catch (BookingConflictException|BookingHorizonException|\DomainException|\InvalidArgumentException $e) {
            return $reject($e->getMessage());
        }

        AuditLog::create([
            'tenant_id' => $model->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'reservation.dates_changed',
            'auditable_type' => Reservation::class,
            'auditable_id' => $model->id,
            'metadata' => [
                'from' => ['check_in_date' => $currentIn->toDateString(), 'check_out_date' => $currentOut->toDateString()],
                'to' => ['check_in_date' => $newIn->toDateString(), 'check_out_date' => $newOut->toDateString()],
                'estimated_total_minor' => ['from' => $previousTotal, 'to' => (int) $updated->estimated_total_minor],
            ],
        ]);

        return back()->with('success', __('flash.dates_changed', ['code' => $model->confirmation_code, 'from' => $newIn->toDateString(), 'to' => $newOut->toDateString()]));
    }

    /**
     * Moves one booked room to another free room (C1.2b), within or across room types.
     * rate_policy "keep" keeps the agreed price (upgrade); "reprice" recalculates from daily rates.
     * In-house guests can only change room on their arrival day; mid-stay moves need a stay split.
     */
    public function moveRoom(int $reservation, int $reservationRoom, Request $request, TapeChartService $tapeChart, ReservationBookingService $booking): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);
        /** @var ReservationRoom $roomStay */
        $roomStay = ReservationRoom::query()
            ->with(['room', 'roomType'])
            ->where('reservation_id', $model->id)
            ->findOrFail($reservationRoom);

        $data = $request->validate([
            'target_room_id' => ['required', 'integer', 'min:1'],
            'rate_policy' => ['required', 'in:keep,reprice'],
        ]);
        $reject = fn (string $message): RedirectResponse => back()->withErrors(['room' => $message]);

        if (! $this->canMoveRooms($model, $property)) {
            return $reject(RoomMoveRules::refusal($model));
        }

        $target = Room::query()->with('roomType')->where('property_id', $property->id)->find((int) $data['target_room_id']);
        if ($target === null) {
            return $reject(__('errors.target_room_not_found'));
        }

        if ((int) $roomStay->room_id === (int) $target->id) {
            return back()->with('success', __('flash.room_unchanged'));
        }

        if (in_array((int) $target->id, MaintenanceTicket::outOfServiceRoomIds($property->id), true)) {
            return $reject(__('errors.target_out_of_service', ['room' => $target->room_number]));
        }

        $from = ['room_number' => $roomStay->room?->room_number, 'room_type' => $roomStay->roomType?->name];
        $previousTotal = (int) $model->estimated_total_minor;

        try {
            DB::transaction(function () use ($tapeChart, $booking, $property, $roomStay, $target, $model, $data): void {
                $tapeChart->moveReservationRoom($property, $roomStay->id, $target->id);

                if ($data['rate_policy'] === 'reprice') {
                    $booking->repriceFromDailyRates($model->refresh());
                }
            });
        } catch (\DomainException|BookingConflictException|BookingHorizonException $e) {
            return $reject($e->getMessage());
        }

        $model->refresh();

        AuditLog::create([
            'tenant_id' => $model->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'reservation.room_moved',
            'auditable_type' => Reservation::class,
            'auditable_id' => $model->id,
            'metadata' => [
                'from' => $from,
                'to' => ['room_number' => $target->room_number, 'room_type' => $target->roomType?->name],
                'rate_policy' => $data['rate_policy'],
                'estimated_total_minor' => ['from' => $previousTotal, 'to' => (int) $model->estimated_total_minor],
            ],
        ]);

        return back()->with('success', __('flash.room_moved', ['code' => $model->confirmation_code, 'room' => $target->room_number]));
    }

    /**
     * Occupancy, source and internal notes (C1.3). Once a stay is closed only the notes can change.
     */
    public function updateDetails(int $reservation, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        $data = $request->validate([
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['required', 'integer', 'min:0', 'max:20'],
            'source' => ['required', 'string', Rule::in(array_values(array_unique(array_merge(Reservation::SOURCE_OPTIONS, [(string) $model->source]))))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'group_name' => ['nullable', 'string', 'max:120'],
            // A switched-off segment cannot be picked anew, but the one the booking already has stays valid.
            'market_segment_id' => ['nullable', 'integer', $this->segmentRule($property, $model->market_segment_id)],
        ]);
        $data['notes'] = filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null;
        // Older forms do not send the group name: leave it as it is.
        $data['group_name'] = $request->has('group_name')
            ? (filled($data['group_name'] ?? null) ? trim((string) $data['group_name']) : null)
            : $model->group_name;
        // Older forms do not send the segment either.
        $data['market_segment_id'] = $request->has('market_segment_id')
            ? (filled($data['market_segment_id'] ?? null) ? (int) $data['market_segment_id'] : null)
            : ($model->market_segment_id === null ? null : (int) $model->market_segment_id);

        $changes = [];
        foreach (['adults', 'children', 'source', 'group_name', 'notes'] as $field) {
            $before = $field === 'adults' || $field === 'children' ? (int) $model->{$field} : $model->{$field};
            $after = $field === 'adults' || $field === 'children' ? (int) $data[$field] : $data[$field];
            if ($before !== $after) {
                // Notes often hold guest-personal details: audit that they changed, not their content.
                $changes[$field] = $field === 'notes' ? ['changed' => true] : ['from' => $before, 'to' => $after];
            }
        }
        $segmentBefore = $model->market_segment_id === null ? null : (int) $model->market_segment_id;
        if ($segmentBefore !== $data['market_segment_id']) {
            // Recorded by code: ids mean nothing to someone reading the log.
            $codes = MarketSegment::query()->whereIn('id', array_filter([$segmentBefore, $data['market_segment_id']]))->pluck('code', 'id');
            $changes['market_segment'] = [
                'from' => $segmentBefore === null ? null : ($codes[$segmentBefore] ?? null),
                'to' => $data['market_segment_id'] === null ? null : ($codes[$data['market_segment_id']] ?? null),
            ];
        }

        if ($changes === []) {
            return back()->with('success', __('flash.nothing_changed'));
        }

        if (! in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true) && array_diff(array_keys($changes), ['notes']) !== []) {
            return back()->withErrors(['details' => __('errors.closed_notes_only')]);
        }

        if (isset($changes['adults']) || isset($changes['children'])) {
            $capacity = (int) ReservationRoom::query()
                ->where('reservation_id', $model->id)
                ->where('status', 'active')
                ->join('room_types', 'room_types.id', '=', 'reservation_rooms.room_type_id')
                ->sum('room_types.max_occupancy');

            if ($capacity > 0 && ((int) $data['adults'] + (int) $data['children']) > $capacity) {
                return back()->withErrors(['adults' => __('errors.over_capacity', ['capacity' => $capacity])]);
            }
        }

        $model->forceFill([
            'adults' => (int) $data['adults'],
            'children' => (int) $data['children'],
            'source' => $data['source'],
            'group_name' => $data['group_name'],
            'market_segment_id' => $data['market_segment_id'],
            'notes' => $data['notes'],
        ])->save();

        $this->auditReservation($model, $request, 'reservation.details_updated', ['changes' => $changes]);

        return back()->with('success', __('flash.details_updated'));
    }

    /** Corrects the primary guest's name and contact. Audit records which fields changed, never their values. */
    public function updatePrimaryGuest(int $reservation, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        if (! in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true)) {
            return back()->withErrors(['guests' => __('errors.guests_edit_not_allowed')]);
        }

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $guest = Guest::query()->findOrFail($model->primary_guest_id);
        $changed = [];
        foreach (['first_name', 'last_name', 'email', 'phone'] as $field) {
            $value = filled($data[$field] ?? null) ? trim((string) $data[$field]) : null;
            if ($guest->{$field} !== $value) {
                $changed[] = $field;
                $guest->{$field} = $value;
            }
        }

        if ($changed === []) {
            return back()->with('success', __('flash.nothing_changed'));
        }

        $guest->save();
        $this->auditReservation($model, $request, 'reservation.guest_updated', ['guest_id' => $guest->id, 'fields' => $changed]);

        return back()->with('success', __('flash.guest_updated'));
    }

    public function addGuest(int $reservation, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        if (! in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true)) {
            return back()->withErrors(['guests' => __('errors.guests_add_not_allowed')]);
        }

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $guest = DB::transaction(function () use ($model, $data): Guest {
            $guest = Guest::create([
                'tenant_id' => $model->tenant_id,
                'first_name' => trim($data['first_name']),
                'last_name' => trim($data['last_name']),
                'email' => filled($data['email'] ?? null) ? trim((string) $data['email']) : null,
                'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
            ]);

            ReservationGuest::create([
                'tenant_id' => $model->tenant_id,
                'reservation_id' => $model->id,
                'reservation_room_id' => ReservationRoom::query()
                    ->where('reservation_id', $model->id)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->value('id'),
                'guest_id' => $guest->id,
                'is_primary' => false,
            ]);

            return $guest;
        });

        $this->auditReservation($model, $request, 'reservation.guest_added', ['guest_id' => $guest->id]);

        return back()->with('success', __('flash.companion_added'));
    }

    /** Detaches an accompanying guest; the guest profile itself is kept. */
    public function removeGuest(int $reservation, int $guest, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);
        $link = ReservationGuest::query()->where('reservation_id', $model->id)->where('guest_id', $guest)->firstOrFail();

        if (! in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true)) {
            return back()->withErrors(['guests' => __('errors.guests_change_not_allowed')]);
        }

        if ($link->is_primary || (int) $model->primary_guest_id === $guest) {
            return back()->withErrors(['guests' => __('errors.primary_guest_stays')]);
        }

        $link->delete();
        $this->auditReservation($model, $request, 'reservation.guest_removed', ['guest_id' => $guest]);

        return back()->with('success', __('flash.companion_removed'));
    }

    /** @param  array<string, mixed>  $metadata */
    private function auditReservation(Reservation $reservation, Request $request, string $action, array $metadata): void
    {
        AuditLog::create([
            'tenant_id' => $reservation->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => $action,
            'auditable_type' => Reservation::class,
            'auditable_id' => $reservation->id,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Adds a room to the reservation for its whole stay (group bookings, C1.6b). A custom nightly
     * price (group rate) is a revenue decision and needs manage_rates.
     */
    public function addRoom(int $reservation, Request $request, ReservationBookingService $booking, FolioService $folioService): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        $data = $request->validate([
            'room_type_id' => ['required', 'integer', 'min:1'],
            'room_id' => ['nullable', 'integer', 'min:1'],
            'rate_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
        ]);

        if (! $this->canMoveRooms($model, $property)) {
            return back()->withErrors(['rooms' => __('errors.rooms_add_not_allowed')]);
        }

        $roomType = RoomType::query()->where('property_id', $property->id)->find((int) $data['room_type_id']);
        if ($roomType === null) {
            return back()->withErrors(['rooms' => __('errors.room_type_not_found')]);
        }
        if (! $roomType->is_active) {
            return back()->withErrors(['rooms' => __('errors.room_type_inactive', ['type' => $roomType->name])]);
        }

        $price = isset($data['rate_minor']) ? (int) $data['rate_minor'] : null;
        if ($price !== null && ! $this->canSetRoomRates($request->user())) {
            return back()->withErrors(['rate_minor' => __('errors.custom_price_role')]);
        }

        $before = (int) $model->estimated_total_minor;

        try {
            $added = $booking->addRoom($model, $roomType->id, isset($data['room_id']) ? (int) $data['room_id'] : null, $price);
        } catch (BookingConflictException|BookingHorizonException $e) {
            return back()->withErrors(['rooms' => $e->getMessage()]);
        }

        // A group billed per room keeps billing per room: the new room gets its own folio too.
        if ($folioService->isBilledPerRoom($model)) {
            $folioService->createRoomFolios($model);
        }

        $this->auditReservation($model, $request, 'reservation.room_added', [
            'room_type' => $roomType->name,
            'room_number' => $added->room?->room_number,
            'rate_minor' => $price,
            'estimated_total_minor' => ['from' => $before, 'to' => (int) $model->fresh()->estimated_total_minor],
        ]);

        return back()->with('success', __('flash.room_added', ['type' => $roomType->name, 'code' => $model->confirmation_code]));
    }

    /** Releases one room of a confirmed multi-room reservation; the rest of the booking stays. */
    public function releaseRoom(int $reservation, int $reservationRoom, Request $request, ReservationBookingService $booking): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);
        /** @var ReservationRoom $roomStay */
        $roomStay = ReservationRoom::query()->with(['room', 'roomType'])->where('reservation_id', $model->id)->findOrFail($reservationRoom);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);

        if ($model->status !== 'confirmed') {
            return back()->withErrors(['rooms' => __('errors.rooms_release_not_allowed')]);
        }

        $before = (int) $model->estimated_total_minor;

        try {
            $booking->releaseRoom($roomStay);
        } catch (\DomainException $e) {
            return back()->withErrors(['rooms' => $e->getMessage()]);
        }

        $this->auditReservation($model, $request, 'reservation.room_released', [
            'room_type' => $roomStay->roomType?->name,
            'room_number' => $roomStay->room?->room_number,
            'reason' => filled($data['reason'] ?? null) ? trim((string) $data['reason']) : null,
            'estimated_total_minor' => ['from' => $before, 'to' => (int) $model->fresh()->estimated_total_minor],
        ]);

        return back()->with('success', __('flash.room_released', ['code' => $model->confirmation_code]));
    }

    /**
     * Bills a multi-room reservation per room (C1.6c): each active room gets its own folio and
     * Night Audit posts its nights there. Charges already posted stay on the master folio.
     */
    public function splitFoliosPerRoom(int $reservation, Request $request, FolioService $folioService): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        if (! in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true)) {
            return back()->withErrors(['folios' => __('errors.room_folios_status')]);
        }

        $activeRooms = ReservationRoom::query()->where('reservation_id', $model->id)->where('status', 'active')->count();
        if ($activeRooms < 2) {
            return back()->withErrors(['folios' => __('errors.room_folios_single')]);
        }

        $created = DB::transaction(fn (): array => $folioService->createRoomFolios($model));

        if ($created === []) {
            return back()->with('success', __('flash.room_folios_exist'));
        }

        $this->auditReservation($model, $request, 'reservation.folios_split', [
            'folio_numbers' => array_map(fn (Folio $folio): string => $folio->folio_number, $created),
        ]);

        return back()->with('success', __('flash.room_folios_created'));
    }

    /**
     * The segments staff may pick: this property's active ones, plus the one the booking already has
     * even when it has since been switched off.
     *
     * @return list<array{id: int, code: string, name: string}>
     */
    private function segmentOptions(Property $property, mixed $current = null): array
    {
        return MarketSegment::query()
            ->where('property_id', $property->id)
            ->where(fn ($q) => $q->where('is_active', true)->when($current !== null, fn ($q) => $q->orWhere('id', (int) $current)))
            ->orderBy('name')
            ->get()
            ->map(fn (MarketSegment $segment): array => $segment->option())
            ->values()
            ->all();
    }

    /** A segment id must belong to this property and be active, unless it is the booking's current one. */
    private function segmentRule(Property $property, mixed $current = null): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('market_segments', 'id')
            ->where('property_id', $property->id)
            ->where(fn ($q) => $q->where('is_active', true)->when($current !== null, fn ($q) => $q->orWhere('id', (int) $current)));
    }

    /** Folio pages are finance's (manage_finance); other staff are not sent to them. */
    private function canOpenFolios(?User $user): bool
    {
        return $user !== null && ((bool) $user->is_platform_admin || $user->can('manage_finance'));
    }

    private function canSetRoomRates(?User $user): bool
    {
        return $user !== null && ((bool) $user->is_platform_admin || $user->can('manage_rates'));
    }

    /**
     * Room types the reservation could gain for its whole stay, with how many units are free on
     * every night and which physical rooms are free on all of them.
     *
     * @return list<array{room_type_id: int, room_type: string, base_rate_minor: int, available: int, free_rooms: list<array{id: int, room_number: string}>}>
     */
    private function addRoomOptions(Reservation $reservation, Property $property): array
    {
        $nights = app(InventoryHorizonService::class)->expandNights(
            CarbonImmutable::parse($reservation->check_in_date),
            CarbonImmutable::parse($reservation->check_out_date),
        );

        $inventory = RoomTypeDailyInventory::query()
            ->where('property_id', $property->id)
            ->whereIn('stay_date', $nights)
            ->get()
            ->groupBy('room_type_id');

        $busy = RoomNight::query()
            ->where('property_id', $property->id)
            ->whereIn('stay_date', $nights)
            ->pluck('room_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $freeRooms = Room::query()
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->whereNotIn('id', $busy)
            ->orderBy('room_number')
            ->get(['id', 'room_number', 'room_type_id'])
            ->groupBy('room_type_id');

        return RoomType::query()
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(function (RoomType $type) use ($inventory, $freeRooms, $nights, $property, $reservation): array {
                $rows = $inventory->get($type->id, collect());
                // Allotment holds stay off sale, except those of the contract this booking belongs to.
                $held = app(AllotmentHolds::class)->heldByNight($property, (int) $type->id, $nights,
                    $reservation->allotment_id === null ? null : (int) $reservation->allotment_id);
                $available = $rows->count() === count($nights)
                    ? max(0, (int) $rows->min(fn ($row) => $row->total_rooms - $row->ooo_rooms - $row->booked_count - ($held[CarbonImmutable::parse($row->stay_date)->toDateString()] ?? 0)))
                    : 0;

                return [
                    'room_type_id' => $type->id,
                    'room_type' => $type->name,
                    'base_rate_minor' => (int) $type->base_rate_minor,
                    'available' => $available,
                    'free_rooms' => $available > 0
                        ? $freeRooms->get($type->id, collect())->map(fn (Room $room): array => ['id' => $room->id, 'room_number' => $room->room_number])->values()->all()
                        : [],
                ];
            })
            ->values()
            ->all();
    }

    private function canMoveRooms(Reservation $reservation, Property $property): bool
    {
        return RoomMoveRules::allows($reservation, $this->businessDate($property));
    }

    /**
     * Active rooms that are free on every night of the stay (excluding the stay's own room).
     *
     * @return list<array{id: int, room_number: string, room_type: string|null, same_type: bool}>
     */
    private function moveCandidates(ReservationRoom $roomStay, Property $property): array
    {
        $nights = app(InventoryHorizonService::class)->expandNights(
            CarbonImmutable::parse($roomStay->check_in_date),
            CarbonImmutable::parse($roomStay->check_out_date),
        );

        $busy = RoomNight::query()
            ->where('property_id', $property->id)
            ->whereIn('stay_date', $nights)
            ->pluck('room_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        return Room::query()
            ->with('roomType')
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->whereNotIn('id', array_merge($busy, array_filter([(int) $roomStay->room_id]), MaintenanceTicket::outOfServiceRoomIds($property->id)))
            ->orderBy('room_number')
            ->get()
            ->map(fn (Room $room): array => [
                'id' => $room->id,
                'room_number' => $room->room_number,
                'room_type' => $room->roomType?->name,
                'same_type' => (int) $room->room_type_id === (int) $roomStay->room_type_id,
            ])
            ->values()
            ->all();
    }

    private function businessDate(Property $property): CarbonImmutable
    {
        return $property->current_business_date !== null
            ? CarbonImmutable::parse($property->current_business_date)->startOfDay()
            : CarbonImmutable::today();
    }

    /** One place for a reservation: guest, stay, folios, payments and history. Read-only. */
    public function show(int $reservation, BookingPolicyService $policyService): Response
    {
        $property = Property::activeOrFail();

        /** @var Reservation $model */
        $model = Reservation::query()
            ->where('property_id', $property->id)
            ->with(['primaryGuest', 'reservationRooms.room', 'reservationRooms.roomType', 'reservationRooms.rates', 'reservationGuests.guest', 'marketSegment', 'allotment'])
            ->findOrFail($reservation);

        $nights = (int) $model->check_in_date->diffInDays($model->check_out_date);
        $guest = $model->primaryGuest;
        $canMoveRooms = $this->canMoveRooms($model, $property);
        $businessDate = $this->businessDate($property);
        $arrived = ! $model->check_in_date->startOfDay()->greaterThan($businessDate);

        // Existing folios only: viewing a reservation must never create one.
        $folios = Folio::query()
            ->where('reservation_id', $model->id)
            ->where('property_id', $property->id)
            ->orderBy('id')
            ->get();

        $payments = $folios->isEmpty() ? collect() : PaymentTransaction::query()
            ->where('property_id', $property->id)
            ->whereIn('folio_id', $folios->pluck('id'))
            ->latest('id')
            ->get();

        $audit = AuditLog::query()
            ->where('auditable_type', Reservation::class)
            ->where('auditable_id', $model->id)
            ->orderBy('id')
            ->get();
        $actorNames = User::query()
            ->whereIn('id', $audit->pluck('actor_id')->filter()->unique())
            ->pluck('name', 'id');

        $history = collect([[
            'action' => 'reservation.created',
            'actor_name' => null,
            'at' => $model->created_at?->toIso8601String(),
            'details' => ['source' => $model->source],
        ]])->concat($audit->map(fn (AuditLog $log): array => [
            'action' => $log->action,
            'actor_name' => $log->actor_id ? ($actorNames[$log->actor_id] ?? null) : null,
            'at' => $log->created_at?->toIso8601String(),
            'details' => array_intersect_key((array) $log->metadata, array_flip(['reason', 'from', 'to', 'rate_policy', 'fee_minor', 'fee_waived', 'waived_fee_minor'])),
        ]));

        return Inertia::render('Reservations/Show', [
            'reservation' => [
                'id' => $model->id,
                'confirmation_code' => $model->confirmation_code,
                'status' => $model->status,
                'source' => $model->source,
                'notes' => $model->notes,
                'check_in_date' => $model->check_in_date->toDateString(),
                'check_out_date' => $model->check_out_date->toDateString(),
                'nights' => $nights,
                'group_name' => $model->group_name,
                'market_segment' => $model->marketSegment?->option(),
                'allotment' => $model->allotment?->option(),
                'adults' => (int) $model->adults,
                'children' => (int) $model->children,
                'currency_code' => $model->currency_code,
                'estimated_total_minor' => (int) $model->estimated_total_minor,
                'created_at' => $model->created_at?->toIso8601String(),
            ],
            'guest' => $guest === null ? null : [
                'id' => $guest->id,
                'full_name' => trim($guest->first_name . ' ' . $guest->last_name),
                'first_name' => $guest->first_name,
                'last_name' => $guest->last_name,
                'email' => $guest->email,
                'phone' => $guest->phone,
                'doc_type' => $guest->doc_type,
                'issuing_country' => $guest->issuing_country,
                'has_id_document' => filled($guest->id_number_hash) || filled($guest->getRawOriginal('id_number_encrypted')),
                'is_vip' => (bool) $guest->is_vip,
                'is_blacklisted' => (bool) $guest->is_blacklisted,
                'blacklist_reason' => $guest->blacklist_reason,
                'preferences' => $guest->preferences,
            ],
            'additional_guests' => $model->reservationGuests
                ->reject(fn ($rg) => (bool) $rg->is_primary || $rg->guest === null)
                ->map(fn ($rg): array => ['id' => $rg->guest->id, 'full_name' => trim($rg->guest->first_name . ' ' . $rg->guest->last_name)])
                ->values(),
            'rooms' => $model->reservationRooms->map(fn ($rr): array => [
                'id' => $rr->id,
                'move_candidates' => $rr->status === 'active' && $canMoveRooms ? $this->moveCandidates($rr, $property) : [],
                'room_type' => $rr->roomType?->name,
                'room_number' => $rr->room?->room_number,
                'status' => $rr->status,
                'check_in_date' => $rr->check_in_date?->toDateString(),
                'check_out_date' => $rr->check_out_date?->toDateString(),
                'nights' => $rr->check_in_date && $rr->check_out_date ? (int) $rr->check_in_date->diffInDays($rr->check_out_date) : 0,
                'nightly_rates' => $rr->rates->map(fn ($rate): array => [
                    'date' => $rate->stay_date->toDateString(),
                    'rate_minor' => (int) $rate->rate_minor,
                ])->values(),
            ])->values(),
            'folios' => $folios->map(fn (Folio $folio): array => [
                'id' => $folio->id,
                'folio_number' => $folio->folio_number,
                'room_number' => $folio->reservation_room_id
                    ? ($model->reservationRooms->firstWhere('id', $folio->reservation_room_id)?->room?->room_number
                        ?? $model->reservationRooms->firstWhere('id', $folio->reservation_room_id)?->roomType?->name)
                    : null,
                'status' => $folio->status,
                'currency_code' => $folio->currency_code,
                'balance_minor' => $folio->balanceMinor(),
            ])->values(),
            'payments' => $payments->map(fn (PaymentTransaction $tx): array => [
                'id' => $tx->id,
                'external_reference' => $tx->external_reference,
                'provider' => $tx->provider,
                'status' => $tx->status,
                'purpose' => $tx->purpose,
                'capture_method' => $tx->capture_method,
                'currency' => $tx->currency,
                'amount_minor' => (int) $tx->amount_minor,
                'authorized_amount_minor' => (int) $tx->authorized_amount_minor,
                'captured_amount_minor' => (int) $tx->captured_amount_minor,
                'refunded_amount_minor' => (int) $tx->refunded_amount_minor,
                'authorization_expires_at' => $tx->authorization_expires_at?->toIso8601String(),
                'created_at' => $tx->created_at?->toIso8601String(),
            ])->values(),
            'history' => $history->values(),
            'emails' => GuestEmailController::forReservation($model, $property),
            'can_send_confirmation' => GuestEmailController::canSendConfirmation($model),
            'policy' => is_array($model->policy_snapshot) ? [
                'name' => $model->policy_snapshot['name'] ?? null,
                'description' => $model->policy_snapshot['description'] ?? null,
                'free_cancellation_days' => $model->policy_snapshot['free_cancellation_days'] ?? null,
                'cancellation_penalty_type' => $model->policy_snapshot['cancellation_penalty_type'] ?? 'none',
                'cancellation_penalty_percent' => $model->policy_snapshot['cancellation_penalty_percent'] ?? null,
                'no_show_penalty_type' => $model->policy_snapshot['no_show_penalty_type'] ?? 'none',
                'no_show_penalty_percent' => $model->policy_snapshot['no_show_penalty_percent'] ?? null,
            ] : null,
            'promo' => is_array($model->promo_snapshot) ? [
                'code' => $model->promo_snapshot['code'] ?? null,
                'name' => $model->promo_snapshot['name'] ?? null,
                'discount_type' => $model->promo_snapshot['discount_type'] ?? null,
                'discount_value' => $model->promo_snapshot['discount_value'] ?? null,
                'discount_minor' => (int) ($model->promo_snapshot['discount_minor'] ?? 0),
            ] : null,
            'addons' => ReservationAddon::summariesFor($model),
            'deposit' => is_array($model->policy_snapshot) ? (function () use ($model, $folios, $policyService): array {
                $required = $policyService->depositDueFor($model);
                // Money kept: payments less refunds, with reversed payments and refunds left out.
                $paid = $folios->isEmpty() ? 0 : max(0, FolioEntry::totals(FolioEntry::query()
                    ->whereIn('folio_id', $folios->pluck('id'))
                    ->get(['id', 'entry_type', 'amount_minor', 'reversed_entry_id']))['payments']);

                return ['required_minor' => $required, 'paid_minor' => $paid, 'is_met' => $paid >= $required];
            })() : null,
            'fees' => $model->status === 'confirmed' ? [
                'cancellation' => array_intersect_key(
                    $policyService->cancellationFee($model, $this->businessDate($property)),
                    array_flip(['amount_minor', 'free']),
                ),
                'no_show' => ['amount_minor' => $policyService->noShowFee($model)],
            ] : null,
            'business_date' => $this->businessDate($property)->toDateString(),
            'add_room_options' => $canMoveRooms ? $this->addRoomOptions($model, $property) : [],
            'source_options' => array_values(array_unique(array_merge(Reservation::SOURCE_OPTIONS, [(string) $model->source]))),
            'segment_options' => $this->segmentOptions($property, $model->market_segment_id),
            // What the stay costs now: nights still to come plus everything charged, extras included.
            'totals' => array_intersect_key(ReservationTotals::for($model), array_flip(['total_minor', 'paid_minor'])),
            'actions' => [
                'can_change_dates' => in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true),
                'can_move_rooms' => $canMoveRooms,
                'can_add_rooms' => $canMoveRooms,
                'can_release_rooms' => $model->status === 'confirmed'
                    && $model->reservationRooms->where('status', 'active')->count() > 1,
                'can_set_room_rate' => $this->canSetRoomRates(request()->user()),
                'can_split_folios_per_room' => in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true)
                    && $model->reservationRooms->where('status', 'active')->count() > 1
                    && $folios->whereNotNull('reservation_room_id')->isEmpty(),
                'can_edit_details' => true,
                'can_edit_occupancy' => in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true),
                'can_edit_guests' => in_array($model->status, self::DATE_CHANGEABLE_STATUSES, true),
                'can_change_check_in' => $model->status === 'confirmed',
                // Arrival actions open on the arrival date; before it the desk can only change or cancel.
                'can_check_in' => $model->status === 'confirmed' && $arrived && $model->check_out_date->startOfDay()->greaterThan($businessDate),
                'can_check_out' => $model->status === 'checked_in',
                'can_cancel' => $model->status === 'confirmed',
                'can_no_show' => $model->status === 'confirmed' && $arrived,
                'can_open_folios' => $this->canOpenFolios(request()->user()),
                'can_waive_fee' => $this->canWaiveFees(request()->user()),
            ],
        ]);
    }

    /** Rows per page of the reservations list. */
    private const LIST_PAGE_SIZE = 50;

    /** Status filters of the reservations list; anything else shows all. */
    private const LIST_STATUSES = ['confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show'];

    /**
     * Reservations list. Read-only (it must not create folios), paged and filtered on the server so
     * it stays fast as bookings accumulate, with each stay's balance summed over all of its folios.
     */
    public function index(Request $request): Response
    {
        $property = Property::activeOrFail();

        $status = in_array($request->query('status'), self::LIST_STATUSES, true) ? (string) $request->query('status') : 'all';
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        // Sources staff pick by hand plus those channel and online bookings came with (booking_com...).
        $filterSources = collect(Reservation::SOURCE_OPTIONS)
            ->merge(Reservation::query()->where('property_id', $property->id)->whereNotNull('source')->distinct()->pluck('source'))
            ->map(fn ($s): string => (string) $s)->filter()->unique()->values()->all();
        // Odd values are ignored rather than refused: the list always opens.
        $source = in_array($request->query('source'), $filterSources, true) ? (string) $request->query('source') : null;
        $roomTypeId = ctype_digit((string) $request->query('room_type_id')) ? (int) $request->query('room_type_id') : null;
        $dateType = in_array($request->query('date_type'), ['arrival', 'departure', 'stay'], true) ? (string) $request->query('date_type') : null;
        $dateOf = fn (string $key): ?string => is_string($request->query($key)) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->query($key)) === 1
            && checkdate((int) substr($request->query($key), 5, 2), (int) substr($request->query($key), 8, 2), (int) substr($request->query($key), 0, 4))
            ? (string) $request->query($key) : null;
        $from = $dateType === null ? null : $dateOf('from');
        $to = $dateType === null ? null : $dateOf('to');

        // Every filter but the status tab; the tabs count against this, the list narrows it further.
        $filtered = Reservation::query()
            ->where('property_id', $property->id)
            ->when($source !== null, fn ($q) => $q->where('source', $source))
            ->when($roomTypeId !== null, fn ($q) => $q->whereHas('reservationRooms', fn ($r) => $r->where('room_type_id', $roomTypeId)))
            ->when($dateType === 'arrival' || $dateType === 'departure', function ($q) use ($dateType, $from, $to): void {
                $column = $dateType === 'arrival' ? 'check_in_date' : 'check_out_date';
                $q->when($from !== null, fn ($q) => $q->whereDate($column, '>=', $from))
                    ->when($to !== null, fn ($q) => $q->whereDate($column, '<=', $to));
            })
            // Staying any night of the range: arrived by its last night and still there after its first.
            ->when($dateType === 'stay', fn ($q) => $q
                ->when($to !== null, fn ($q) => $q->whereDate('check_in_date', '<=', $to))
                ->when($from !== null, fn ($q) => $q->whereDate('check_out_date', '>', $from)))
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
                $q->where(function ($q) use ($like): void {
                    $q->where('confirmation_code', 'like', $like)
                        ->orWhere('group_name', 'like', $like)
                        ->orWhereHas('primaryGuest', fn ($g) => $g
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]))
                        ->orWhereHas('reservationRooms.room', fn ($r) => $r->where('room_number', 'like', $like));
                });
            });

        $counts = (clone $filtered)->toBase()
            ->selectRaw('status, COUNT(*) AS aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $statusCounts = ['all' => (int) $counts->sum()];
        foreach (self::LIST_STATUSES as $listed) {
            $statusCounts[$listed] = (int) $counts->get($listed, 0);
        }

        $page = (clone $filtered)
            ->with(['primaryGuest', 'reservationRooms.room', 'reservationRooms.roomType'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate(self::LIST_PAGE_SIZE)
            ->withQueryString();

        $ids = collect($page->items())->pluck('id');

        // Two grouped queries for the whole page instead of one folio lookup (and write) per row.
        $balances = FolioEntry::query()
            ->join('folios', 'folios.id', '=', 'folio_entries.folio_id')
            ->whereIn('folios.reservation_id', $ids)
            ->groupBy('folios.reservation_id')
            ->selectRaw('folios.reservation_id, SUM(folio_entries.amount_minor) AS balance')
            ->pluck('balance', 'folios.reservation_id');
        $masterFolios = Folio::query()
            ->whereIn('reservation_id', $ids)
            ->whereNull('reservation_room_id')
            ->groupBy('reservation_id')
            ->selectRaw('reservation_id, MIN(id) AS folio_id')
            ->pluck('folio_id', 'reservation_id');

        $businessDate = $this->businessDate($property);
        $reservations = collect($page->items())->map(function (Reservation $r) use ($balances, $masterFolios, $businessDate): array {
            $rr = $r->reservationRooms->first();
            $folioId = $masterFolios->get($r->id);
            $activeRooms = $r->reservationRooms->where('status', 'active')->sortBy('id')->values();

            return [
                'id' => $r->id,
                'confirmation_code' => $r->confirmation_code,
                'group_name' => $r->group_name,
                'rooms_count' => $activeRooms->count(),
                // Room number per active line, null while a line still waits for a room.
                'rooms' => $activeRooms->map(fn ($line) => $line->room?->room_number)->all(),
                'nights' => (int) $r->check_in_date->copy()->startOfDay()->diffInDays($r->check_out_date->copy()->startOfDay()),
                'guest_name' => trim($r->primaryGuest->first_name . ' ' . $r->primaryGuest->last_name),
                'is_vip' => (bool) $r->primaryGuest->is_vip,
                'is_blacklisted' => (bool) $r->primaryGuest->is_blacklisted,
                'status' => $r->status,
                'source' => $r->source,
                'check_in_date' => $r->check_in_date->toDateString(),
                'check_out_date' => $r->check_out_date->toDateString(),
                // Null when no room is assigned yet; the page words it in the staff language.
                'room_number' => $rr?->room?->room_number,
                'room_type' => $rr?->roomType?->name ?? '-',
                'estimated_total_minor' => $r->estimated_total_minor,
                'folio_id' => $folioId === null ? null : (int) $folioId,
                'balance_minor' => (int) $balances->get($r->id, 0),
                'can_check_in' => $r->status === 'confirmed'
                    && ! $r->check_in_date->startOfDay()->greaterThan($businessDate)
                    && $r->check_out_date->startOfDay()->greaterThan($businessDate),
            ];
        })->values();

        $rooms = Room::query()
            ->with('roomType')
            ->where('property_id', $property->id)
            ->where('is_active', true)
            ->orderBy('room_number')
            ->get()
            ->map(fn (Room $r): array => [
                'id' => $r->id,
                'room_type_id' => $r->room_type_id,
                'room_number' => $r->room_number,
                'label' => "{$r->room_number} — {$r->roomType->name}",
            ]);

        return Inertia::render('Reservations/Index', [
            'reservations' => $reservations,
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'statusCounts' => $statusCounts,
            'filters' => [
                'status' => $status, 'q' => $search, 'source' => $source, 'room_type_id' => $roomTypeId,
                'date_type' => $dateType, 'from' => $from, 'to' => $to,
            ],
            'rooms' => $rooms,
            'roomTypes' => RoomType::query()->where('property_id', $property->id)->where('is_active', true)->orderBy('id')->get(['id', 'name', 'base_rate_minor', 'max_occupancy']),
            'sourceOptions' => Reservation::SOURCE_OPTIONS,
            'filterSources' => $filterSources,
            'segmentOptions' => $this->segmentOptions($property),
            'allotmentOptions' => Allotment::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->where('end_date', '>=', $this->businessDate($property)->toDateString())
                ->orderBy('start_date')
                ->get()
                ->map(fn (Allotment $allotment): array => $allotment->option() + [
                    'room_type_id' => (int) $allotment->room_type_id,
                    'start_date' => $allotment->start_date->toDateString(),
                    'end_date' => $allotment->end_date->toDateString(),
                ])
                ->values(),
            'canSetRoomRate' => $this->canSetRoomRates(request()->user()),
            'canOpenFolios' => $this->canOpenFolios(request()->user()),
        ]);
    }

    /**
     * Creates a reservation from the staff form (C1.6d). Rooms come as `lines` (room type, quantity,
     * optional assigned rooms and, for rate managers, a group price per night) or, for older
     * callers, as `room_id` / `room_ids`. Nothing is kept when the booking fails, not even the guest.
     */
    public function store(Request $request, ReservationBookingService $booking): RedirectResponse
    {
        $property = Property::activeOrFail();
        $data = $request->validate([
            // C5.3a: a returning guest is booked on their existing profile; otherwise a new one is made.
            'guest_id' => ['nullable', 'integer'],
            'first_name' => ['required_without:guest_id', 'nullable', 'string', 'max:100'],
            'last_name' => ['required_without:guest_id', 'nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email'],
            'phone' => ['nullable', 'string', 'max:40'],
            'doc_type' => ['nullable', 'string', 'max:32'],
            'issuing_country' => ['nullable', 'string', 'size:2'],
            'id_number' => ['nullable', 'string', 'max:64'],
            'room_id' => ['nullable', 'integer', 'required_without_all:room_ids,lines'],
            'room_ids' => ['nullable', 'array', 'min:1'],
            'room_ids.*' => ['integer'],
            'lines' => ['nullable', 'array', 'min:1', 'max:20'],
            'lines.*.room_type_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'lines.*.room_ids' => ['nullable', 'array'],
            'lines.*.room_ids.*' => ['integer'],
            'lines.*.rate_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'check_in_date' => ['required', 'date'],
            'check_out_date' => ['required', 'date', 'after:check_in_date'],
            'adults' => ['nullable', 'integer', 'min:1', 'max:200'],
            'children' => ['nullable', 'integer', 'min:0', 'max:200'],
            'source' => ['nullable', 'string', Rule::in(Reservation::SOURCE_OPTIONS)],
            'group_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'market_segment_id' => ['nullable', 'integer', $this->segmentRule($property)],
            'allotment_id' => ['nullable', 'integer'],
        ]);

        $checkIn = CarbonImmutable::parse($data['check_in_date']);
        $checkOut = CarbonImmutable::parse($data['check_out_date']);

        $existingGuest = null;
        if (filled($data['guest_id'] ?? null)) {
            $existingGuest = Guest::query()->where('tenant_id', $property->tenant_id)->notAnonymized()->find((int) $data['guest_id']);
            if ($existingGuest === null) {
                return back()->withErrors(['guest_id' => __('errors.guest_not_found_or_anonymized')])->withInput();
            }
        }

        $roomRequests = $this->roomRequestsFrom($data, $property, $checkIn, $checkOut, $request->user());
        if ($roomRequests instanceof RedirectResponse) {
            return $roomRequests;
        }

        // A booking for an allotment's holder must fit the contract: active, its room type, its nights.
        $allotment = null;
        if (filled($data['allotment_id'] ?? null)) {
            $allotment = Allotment::query()->where('property_id', $property->id)->where('is_active', true)->find((int) $data['allotment_id']);
            $fits = $allotment !== null
                && $checkIn->toDateString() >= $allotment->start_date->toDateString()
                && $checkOut->subDay()->toDateString() <= $allotment->end_date->toDateString()
                && collect($roomRequests)->every(fn (array $req): bool => (int) $req['room_type_id'] === (int) $allotment->room_type_id);
            if (! $fits) {
                return back()->withErrors(['allotment_id' => __('errors.allotment_stay_mismatch')])->withInput();
            }
        }

        $adults = (int) ($data['adults'] ?? 2);
        $children = (int) ($data['children'] ?? 0);
        $occupancy = RoomType::query()->where('property_id', $property->id)->pluck('max_occupancy', 'id');
        $capacity = array_sum(array_map(fn (array $req): int => (int) ($occupancy[$req['room_type_id']] ?? 0), $roomRequests));
        // Older callers do not send guest counts: only check capacity when staff entered them.
        $countsGiven = isset($data['adults']) || isset($data['children']);
        if ($countsGiven && $capacity > 0 && $adults + $children > $capacity) {
            return back()->withErrors(['adults' => __('errors.over_booked_capacity', ['capacity' => $capacity])])->withInput();
        }

        // The chosen profile is booked as it is: details typed in the form do not overwrite it.
        // The document type and country come with the form's defaults, so they are only kept with
        // a document number: a guest is never filed as holding an Indonesian ID nobody saw (the
        // APOA report counts guests by that country).
        $idNumber = trim((string) ($data['id_number'] ?? ''));
        $guest = $existingGuest ?? Guest::create([
            'first_name' => trim((string) $data['first_name']),
            'last_name' => trim((string) $data['last_name']),
            'email' => ($data['email'] ?? null) ?: null,
            'phone' => ($data['phone'] ?? null) ?: null,
            'doc_type' => $idNumber === '' ? null : (($data['doc_type'] ?? null) ?: null),
            'issuing_country' => $idNumber === '' ? null : (filled($data['issuing_country'] ?? null) ? strtoupper((string) $data['issuing_country']) : null),
            'id_number_encrypted' => $idNumber === '' ? null : $idNumber,
        ]);

        try {
            $res = $booking->createReservation(
                $property,
                $guest,
                $checkIn,
                $checkOut,
                $roomRequests,
                $data['source'] ?? 'direct',
                filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                allotment: $allotment,
            );
        } catch (BookingConflictException|BookingHorizonException|\DomainException|\InvalidArgumentException $e) {
            // A guest created only for this booking must not stay behind; a returning guest stays.
            if ($existingGuest === null) {
                $guest->delete();
            }

            return back()->withErrors(['booking' => $e->getMessage()])->withInput();
        }

        $res->forceFill([
            'adults' => $adults,
            'children' => $children,
            'group_name' => filled($data['group_name'] ?? null) ? trim((string) $data['group_name']) : null,
            'market_segment_id' => filled($data['market_segment_id'] ?? null) ? (int) $data['market_segment_id'] : null,
        ])->save();

        return redirect("/reservations/{$res->id}")->with('success', __('flash.reservation_created', ['code' => $res->confirmation_code]));
    }

    /**
     * C5.3a: returning guests for the booking form, at most ten, newest first. Erased guests are
     * never offered and the identity number never leaves the server.
     */
    /**
     * Rooms already taken (booked or out of order) on any night of the dates picked in the new
     * booking form, so its room picker does not offer them.
     */
    public function takenRooms(Request $request): JsonResponse
    {
        $property = Property::activeOrFail();
        $data = $request->validate([
            'check_in_date' => ['required', 'date_format:Y-m-d'],
            'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
        ]);
        $checkIn = CarbonImmutable::parse($data['check_in_date']);
        $checkOut = CarbonImmutable::parse($data['check_out_date']);
        if ($checkIn->diffInDays($checkOut) > 366) {
            return response()->json(['room_ids' => []]);
        }

        $taken = RoomNight::query()
            ->where('property_id', $property->id)
            ->where('stay_date', '>=', $checkIn->toDateString())
            ->where('stay_date', '<', $checkOut->toDateString())
            ->distinct()
            ->pluck('room_id')
            ->map(fn ($id): int => (int) $id)
            ->sort()
            ->values();

        return response()->json(['room_ids' => $taken]);
    }

    public function guestLookup(Request $request): JsonResponse
    {
        $property = Property::activeOrFail();
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        if (mb_strlen($search) < 2) {
            return response()->json(['guests' => []]);
        }

        $guests = Guest::query()
            ->where('tenant_id', $property->tenant_id)
            ->notAnonymized()
            ->matching($search)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (Guest $g): array => [
                'id' => $g->id,
                'full_name' => trim($g->first_name . ' ' . $g->last_name),
                'email' => $g->email,
                'phone' => $g->phone,
                'is_vip' => (bool) $g->is_vip,
                'is_blacklisted' => (bool) $g->is_blacklisted,
                'blacklist_reason' => $g->blacklist_reason,
                'preferences' => $g->preferences,
            ])
            ->values();

        return response()->json(['guests' => $guests]);
    }

    /**
     * Turns the form input into createReservation() room requests, or a redirect with errors.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{room_type_id: int, room_id?: int, nightly_rates?: array<string, int>}>|RedirectResponse
     */
    private function roomRequestsFrom(array $data, Property $property, CarbonImmutable $checkIn, CarbonImmutable $checkOut, ?User $user): array|RedirectResponse
    {
        $fail = fn (string $key, string $message): RedirectResponse => back()->withErrors([$key => $message])->withInput();

        if (empty($data['lines'])) {
            $ids = ! empty($data['room_ids']) ? $data['room_ids'] : [(int) $data['room_id']];
            $rooms = Room::query()->where('property_id', $property->id)->whereIn('id', $ids)->get();
            if ($rooms->isEmpty()) {
                return $fail('booking', __('errors.no_valid_rooms'));
            }

            return $rooms->map(fn (Room $r): array => ['room_type_id' => $r->room_type_id, 'room_id' => $r->id])->values()->all();
        }

        $types = RoomType::query()->where('property_id', $property->id)->get()->keyBy('id');
        $nights = app(InventoryHorizonService::class)->expandNights($checkIn, $checkOut);
        $requests = [];
        $assigned = [];

        foreach ($data['lines'] as $line) {
            $type = $types->get((int) $line['room_type_id']);
            if ($type === null) {
                return $fail('lines', __('errors.room_type_not_found'));
            }
            if (! $type->is_active) {
                return $fail('lines', __('errors.room_type_inactive', ['type' => $type->name]));
            }

            $quantity = (int) $line['quantity'];
            $roomIds = array_values(array_unique(array_map('intval', $line['room_ids'] ?? [])));
            if (count($roomIds) > $quantity) {
                return $fail('lines', __('errors.more_rooms_than_booked', ['type' => $type->name]));
            }

            if ($roomIds !== []) {
                $valid = Room::query()
                    ->where('property_id', $property->id)
                    ->where('room_type_id', $type->id)
                    ->where('is_active', true)
                    ->whereIn('id', $roomIds)
                    ->count();
                if ($valid !== count($roomIds) || array_intersect($roomIds, $assigned) !== []) {
                    return $fail('lines', __('errors.rooms_for_type_invalid', ['type' => $type->name]));
                }
                $assigned = array_merge($assigned, $roomIds);
            }

            $prices = null;
            if (isset($line['rate_minor']) && $line['rate_minor'] !== '') {
                if (! $this->canSetRoomRates($user)) {
                    return $fail('rate_minor', __('errors.custom_price_role'));
                }
                $prices = array_fill_keys($nights, (int) $line['rate_minor']);
            }

            for ($i = 0; $i < $quantity; $i++) {
                $req = ['room_type_id' => $type->id];
                if (isset($roomIds[$i])) {
                    $req['room_id'] = $roomIds[$i];
                }
                if ($prices !== null) {
                    $req['nightly_rates'] = $prices;
                }
                $requests[] = $req;
            }
        }

        if (count($requests) > 50) {
            return $fail('lines', __('errors.max_rooms'));
        }

        return $requests;
    }

    public function cancel(int $reservation, Request $request, FrontDeskService $frontDesk): RedirectResponse
    {
        return $this->closeWithPolicy($reservation, $request, 'cancelled', function (Reservation $model, array $input) use ($frontDesk, $request): string {
            $frontDesk->cancel($model, (int) $request->user()->id, $input['reason'] ?: 'Staff cancelled', $input['waive_fee'], $input['waive_reason']);

            return __('flash.reservation_cancelled', ['code' => $model->confirmation_code]);
        });
    }

    public function noShow(int $reservation, Request $request, FrontDeskService $frontDesk): RedirectResponse
    {
        return $this->closeWithPolicy($reservation, $request, 'no_show', function (Reservation $model, array $input) use ($frontDesk, $request): string {
            $frontDesk->markNoShow($model, (int) $request->user()->id, $input['reason'] ?: 'Guest no-show', $input['waive_fee'], $input['waive_reason']);

            return __('flash.reservation_no_show', ['code' => $model->confirmation_code]);
        });
    }

    /**
     * Shared input handling for cancel and no-show. Waiving a policy fee is a finance decision.
     *
     * @param  callable(Reservation, array{reason: string, waive_fee: bool, waive_reason: ?string}): string  $close
     */
    private function closeWithPolicy(int $reservation, Request $request, string $targetStatus, callable $close): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->findOrFail($reservation);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:250'],
            'waive_fee' => ['sometimes', 'boolean'],
            'waive_reason' => ['nullable', 'string', 'max:250'],
        ]);
        $waive = (bool) ($data['waive_fee'] ?? false);

        if ($waive) {
            if (! $this->canWaiveFees($request->user())) {
                return back()->withErrors(['fee' => __('errors.waive_role')]);
            }
            if (blank($data['waive_reason'] ?? null)) {
                return back()->withErrors(['waive_reason' => __('errors.waive_reason_required')]);
            }
        }

        try {
            $message = $close($model, [
                'reason' => trim((string) ($data['reason'] ?? '')),
                'waive_fee' => $waive,
                'waive_reason' => $waive ? trim((string) $data['waive_reason']) : null,
            ]);
            $message .= PaymentLinkCanceller::openLinksWarning(app(PaymentLinkCanceller::class)->pendingReferences($model));

            return back()->with('success', $message);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }
    }

    private function canWaiveFees(?User $user): bool
    {
        return $user !== null && ((bool) $user->is_platform_admin || $user->can('manage_finance'));
    }
}
