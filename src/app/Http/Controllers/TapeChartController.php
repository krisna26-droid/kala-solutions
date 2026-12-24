<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\Guest;
use App\Models\MaintenanceTicket;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Room;
use App\Services\Booking\ReservationBookingService;
use App\Services\Operations\TapeChartService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Inertia;
use Inertia\Response;

class TapeChartController extends Controller
{
    public function index(Request $request, TapeChartService $tapeChartService): Response
    {
        $property = $this->resolveProperty($request);

        $startDate = (string) $request->query(
            'start_date',
            $property->current_business_date
                ? (is_string($property->current_business_date) ? $property->current_business_date : $property->current_business_date->toDateString())
                : now()->toDateString()
        );
        $days = max(7, min((int) $request->query('days', 14), 90));

        $matrix = $tapeChartService->getMatrix($property, $startDate, $days);

        $openTickets = MaintenanceTicket::query()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->where('status', 'open')
            ->latest('id')
            ->limit(20)
            ->get();

        $recentPayments = PaymentTransaction::query()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->latest('id')
            ->limit(15)
            ->get();

        $channels = ChannelConnection::query()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->orderBy('channel_code')
            ->get();

        $locale = (string) $request->session()->get('locale', App::getLocale() ?: 'id');
        $dictPath = base_path("lang/{$locale}.json");
        $translations = file_exists($dictPath)
            ? json_decode((string) file_get_contents($dictPath), true) ?? []
            : [];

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
            'openTickets' => $openTickets,
            'recentPayments' => $recentPayments,
            'channels' => $channels,
            'locale' => $locale,
            'translations' => $translations,
        ]);
    }

    public function move(Request $request, TapeChartService $tapeChartService): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'reservation_room_id' => ['required', 'integer', 'min:1'],
            'target_room_id' => ['required', 'integer', 'min:1'],
        ]);

        $property = $this->resolveProperty($request);

        try {
            $result = $tapeChartService->moveReservationRoom(
                $property,
                (int) $validated['reservation_room_id'],
                (int) $validated['target_room_id']
            );
        } catch (DomainException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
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
        $room = Room::withoutGlobalScopes()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->findOrFail($data['room_id']);

        $guest = Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => trim($data['first_name']),
            'last_name' => trim($data['last_name']),
            'email' => $data['email'] ?: null,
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
