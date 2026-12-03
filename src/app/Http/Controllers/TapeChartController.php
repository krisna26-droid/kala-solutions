<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\MaintenanceTicket;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Services\Operations\TapeChartService;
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
        $days = max(7, min((int) $request->query('days', 30), 90));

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

            return back()->withErrors(['move' => $e->getMessage()]);
        }

        if ($request->wantsJson()) {
            return response()->json($result);
        }

        return back()->with('success', 'Reservation room moved successfully.');
    }

    private function resolveProperty(Request $request): Property
    {
        $user = $request->user();
        $query = Property::withoutGlobalScopes();

        if ($user && ! empty($user->tenant_id)) {
            $query->where('tenant_id', $user->tenant_id);
        }

        $property = $query->orderBy('id')->first();
        abort_if(! $property, 404, 'No active property found for this tenant.');

        return $property;
    }
}
