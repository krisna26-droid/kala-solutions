<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ChannelConnection;
use App\Models\Guest;
use App\Models\MaintenanceTicket;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Services\Booking\ReservationBookingService;
use App\Services\Booking\RoomAvailability;
use App\Services\Booking\RoomMoveRules;
use App\Services\Operations\TapeChartService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TapeChartController extends Controller
{
    public function index(Request $request, TapeChartService $tapeChartService, RoomAvailability $availability): Response
    {
        $property = $this->resolveProperty($request);

        $businessDate = $property->current_business_date
            ? CarbonImmutable::parse($property->current_business_date)->toDateString()
            : now()->toDateString();
        // A date typed into the address bar that is not a real day falls back to today.
        $startDate = RoomAvailability::dateOr($request->query('start_date'), $businessDate);
        $days = max(7, min((int) $request->query('days', 14), 90));

        $matrix = $tapeChartService->getMatrix($property, $startDate, $days);
        $availability = $availability->grid($property, $matrix['dates'])['totals'];

        $openTickets = MaintenanceTicket::query()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->where('status', 'open')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (MaintenanceTicket $ticket): array => [
                'id' => $ticket->id,
                'room_id' => $ticket->room_id,
                'title' => $ticket->title,
                'priority' => $ticket->priority,
                'out_of_service' => (bool) $ticket->out_of_service,
            ])
            ->values();

        // Payment links are finance data: the desk sees none, and finance never gets the checkout
        // address, gateway ids or metadata through this page.
        $user = $request->user();
        $seesPayments = (bool) $user?->is_platform_admin || (bool) $user?->can('manage_finance');
        $recentPayments = $seesPayments
            ? PaymentTransaction::query()
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->latest('id')
                ->limit(15)
                ->get()
                ->map(fn (PaymentTransaction $p): array => [
                    'id' => $p->id,
                    'provider' => $p->provider,
                    'status' => $p->status,
                    'purpose' => $p->purpose,
                    'amount_minor' => (int) $p->amount_minor,
                    'currency' => $p->currency,
                    'created_at' => $p->created_at?->toIso8601String(),
                ])
                ->values()
            : [];

        $channels = ChannelConnection::query()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->orderBy('channel_code')
            ->get()
            ->map(fn (ChannelConnection $c): array => [
                'id' => $c->id,
                'channel_code' => $c->channel_code,
                'name' => $c->name,
                'is_active' => (bool) $c->is_active,
            ])
            ->values();

        return Inertia::render('Operations/TapeChart', [
            'property' => [
                'id' => $property->id,
                'tenant_id' => $property->tenant_id,
                'name' => $property->name,
                'code' => $property->code,
                'currency_code' => $property->currency_code ?? 'IDR',
                'current_business_date' => is_string($property->current_business_date)
                    ? $property->current_business_date
                    : $property->current_business_date->toDateString(),
            ],
            'matrix' => $matrix,
            // Free rooms per night, counted as on the room calendar (allotment holds included).
            'availability' => $availability,
            'openTickets' => $openTickets,
            'recentPayments' => $recentPayments,
            'channels' => $channels,
            'outOfService' => MaintenanceTicket::outOfServiceRoomIds($property->id),
            'canOpenFolios' => $seesPayments,
        ]);
    }

    public function move(Request $request, TapeChartService $tapeChartService): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'reservation_room_id' => ['required', 'integer', 'min:1'],
            'target_room_id' => ['required', 'integer', 'min:1'],
        ]);

        $property = $this->resolveProperty($request);
        $refuse = fn (string $message): RedirectResponse|JsonResponse => $request->wantsJson()
            ? response()->json(['message' => $message], 422)
            : back()->with('error', $message);

        // The same rules as the reservation page: the stay must allow a move and the target room
        // must not be out of service.
        $line = ReservationRoom::query()
            ->with(['reservation', 'room', 'roomType'])
            ->where('property_id', $property->id)
            ->find((int) $validated['reservation_room_id']);
        if ($line === null || $line->reservation === null) {
            return $refuse(__('errors.stay_room_not_found'));
        }

        $reservation = $line->reservation;
        $businessDate = CarbonImmutable::parse($property->current_business_date ?? now()->toDateString())->startOfDay();
        if (! RoomMoveRules::allows($reservation, $businessDate)) {
            return $refuse(RoomMoveRules::refusal($reservation));
        }

        $target = Room::query()->with('roomType')->where('property_id', $property->id)->find((int) $validated['target_room_id']);
        if ($target !== null && in_array((int) $target->id, MaintenanceTicket::outOfServiceRoomIds($property->id), true)) {
            return $refuse(__('errors.target_out_of_service', ['room' => $target->room_number]));
        }

        $from = ['room_number' => $line->room?->room_number, 'room_type' => $line->roomType?->name];

        try {
            $result = $tapeChartService->moveReservationRoom(
                $property,
                (int) $validated['reservation_room_id'],
                (int) $validated['target_room_id']
            );
        } catch (DomainException $e) {
            return $refuse($e->getMessage());
        }

        if ($result['moved'] && $target !== null) {
            $total = (int) $reservation->estimated_total_minor;
            AuditLog::create([
                'tenant_id' => $reservation->tenant_id,
                'actor_id' => $request->user()->id,
                'action' => 'reservation.room_moved',
                'auditable_type' => Reservation::class,
                'auditable_id' => $reservation->id,
                'metadata' => [
                    'from' => $from,
                    'to' => ['room_number' => $target->room_number, 'room_type' => $target->roomType?->name],
                    'rate_policy' => 'keep',
                    'estimated_total_minor' => ['from' => $total, 'to' => $total],
                    'via' => 'tape_chart',
                ],
            ]);
        }

        if ($request->wantsJson()) {
            return response()->json($result);
        }

        return back()->with('success', __('flash.tape_chart_moved'));
    }

    public function quickBook(Request $request, ReservationBookingService $booking): RedirectResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email'],
            'room_id' => ['required', 'integer'],
            'check_in_date' => ['required', 'date'],
            'check_out_date' => ['required', 'date', 'after:check_in_date'],
        ]);

        $property = $this->resolveProperty($request);
        $businessDate = CarbonImmutable::parse($property->current_business_date ?? now()->toDateString())->startOfDay();
        if (CarbonImmutable::parse($data['check_in_date'])->startOfDay()->lt($businessDate)) {
            return back()->withErrors(['check_in_date' => __('errors.check_in_before_business_date', ['date' => $businessDate->toDateString()])]);
        }

        $room = Room::withoutGlobalScopes()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->findOrFail($data['room_id']);

        $guest = Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => trim($data['first_name']),
            'last_name' => trim($data['last_name']),
            'email' => ($data['email'] ?? null) ?: null,
        ]);

        try {
            $res = $booking->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse($data['check_in_date']),
                CarbonImmutable::parse($data['check_out_date']),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]]
            );

            return back()->with('success', __('flash.quick_booking_created', ['code' => $res->confirmation_code, 'room' => $room->room_number]));
        } catch (\Throwable $e) {
            // The guest was created only for this booking: do not leave an orphan profile behind.
            $guest->delete();

            return back()->with('error', $e->getMessage());
        }
    }

    private function resolveProperty(Request $request): Property
    {
        $ctx = app(\App\Tenancy\TenantContext::class);
        if ($ctx->hasTenant()) {
            $active = Property::active();
            if ($active) {
                return $active;
            }
        }

        $tenantId = $ctx->id() ?? $request->user()?->tenant_id;
        abort_if(! $tenantId, 404, 'No active tenant context found.');

        $activeId = $request->hasSession() ? $request->session()->get('active_property_id') : null;
        if ($activeId) {
            $selected = Property::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', (int) $activeId)
                ->first();
            if ($selected) {
                return $selected;
            }
        }

        $property = Property::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->first();

        abort_if(! $property, 404, 'No active property found for this tenant.');

        return $property;
    }
}
