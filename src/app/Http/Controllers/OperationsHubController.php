<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\Folio;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Room;
use App\Services\Channels\ChannelManagerService;
use App\Services\Operations\MaintenanceService;
use App\Services\Payments\PaymentGatewayService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OperationsHubController extends Controller
{
    public function storeTicket(Request $request, MaintenanceService $maintenanceService): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'room_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'priority' => ['nullable', 'string', 'in:low,medium,high,urgent'],
            'blocks_room' => ['boolean'],
            'ooo_start_date' => ['nullable', 'date'],
            'ooo_end_date' => ['nullable', 'date'],
        ]);

        $property = $this->resolveProperty($request);

        $room = Room::withoutGlobalScopes()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->findOrFail((int) $validated['room_id']);

        try {
            $ticket = $maintenanceService->createTicket($room, array_merge($validated, [
                'reported_by' => $request->user()?->id,
            ]));
        } catch (DomainException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['maintenance' => $e->getMessage()]);
        }

        if ($request->wantsJson()) {
            return response()->json(['ticket' => $ticket], 201);
        }

        return back()->with('success', __('flash.ticket_created_plain'));
    }

    public function resolveTicket(
        Request $request,
        MaintenanceTicket $ticket,
        MaintenanceService $maintenanceService
    ): RedirectResponse|JsonResponse {
        $property = $this->resolveProperty($request);
        abort_if($ticket->tenant_id !== $property->tenant_id || $ticket->property_id !== $property->id, 403);

        $resolved = $maintenanceService->resolveTicket($ticket);

        if ($request->wantsJson()) {
            return response()->json(['ticket' => $resolved]);
        }

        return back()->with('success', __('flash.ticket_resolved_room_reopened'));
    }

    public function createPaymentLink(Request $request, PaymentGatewayService $paymentService): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', 'in:xendit,flywire'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency' => ['nullable', 'string', 'size:3'],
            'folio_id' => ['nullable', 'integer', 'min:1'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_email' => ['nullable', 'email', 'max:120'],
        ]);

        $property = $this->resolveProperty($request);

        // Folio wajib milik properti aktif: mencegah payment link (dan settlement webhook-nya)
        // ditautkan ke folio tenant/properti lain lewat ID yang ditebak.
        $folioId = null;
        if (isset($validated['folio_id'])) {
            $folio = Folio::query()
                ->where('property_id', $property->id)
                ->find((int) $validated['folio_id']);

            if ($folio === null) {
                throw ValidationException::withMessages([
                    'folio_id' => 'Folio tidak ditemukan di properti aktif.',
                ]);
            }

            $folioId = $folio->id;
        }

        $tx = $paymentService->createInvoice(
            property: $property,
            provider: $validated['provider'],
            amountMinor: (int) $validated['amount_minor'],
            currency: $validated['currency'] ?? ($validated['provider'] === 'flywire' ? 'USD' : 'IDR'),
            folioId: $folioId,
            customer: array_filter([
                'name' => $validated['customer_name'] ?? null,
                'email' => $validated['customer_email'] ?? null,
            ])
        );

        if ($request->wantsJson()) {
            return response()->json(['transaction' => $tx], 201);
        }

        return back()->with('success', __('flash.link_created', ['provider' => $tx->provider, 'ref' => $tx->external_reference]));
    }

    public function pushChannelAri(
        Request $request,
        ChannelConnection $connection,
        ChannelManagerService $channelService
    ): RedirectResponse|JsonResponse {
        $property = $this->resolveProperty($request);
        abort_if($connection->tenant_id !== $property->tenant_id || $connection->property_id !== $property->id, 403);

        $validated = $request->validate([
            'start_date' => ['nullable', 'date'],
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        $startDate = (string) ($validated['start_date']
            ?? ($property->current_business_date
                ? (is_string($property->current_business_date) ? $property->current_business_date : $property->current_business_date->toDateString())
                : now()->toDateString()));
        $days = (int) ($validated['days'] ?? 14);

        try {
            $result = $channelService->pushAri($property, $connection, $startDate, $days);
        } catch (DomainException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['channel' => $e->getMessage()]);
        }

        if ($request->wantsJson()) {
            return response()->json($result);
        }

        return back()->with('success', __('flash.ari_pushed', ['count' => $result['items_pushed']]));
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
