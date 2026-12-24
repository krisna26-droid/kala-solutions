<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\LocalTime;
use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\ChannelSyncLog;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RoomType;
use App\Services\Channels\ChannelManagerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ChannelManagerController extends Controller
{
    public function index(Request $request): Response
    {
        $property = Property::activeOrFail();

        $connectionsRaw = ChannelConnection::query()
            ->where('property_id', $property->id)
            ->with(['mappings.roomType:id,code,name', 'mappings.ratePlan:id,code,name'])
            ->orderBy('id')
            ->get();

        $connections = $connectionsRaw
            ->map(fn (ChannelConnection $c): array => [
                'id' => $c->id,
                'channel_code' => $c->channel_code,
                'name' => $c->name ?? strtoupper($c->channel_code),
                'is_active' => (bool) $c->is_active,
                'has_webhook_secret' => ! empty($c->webhook_secret_encrypted),
                'webhook_url' => url("/webhooks/ota/{$c->channel_code}/{$property->code}"),
                'room_mappings_count' => $c->mappings->count(),
                'mappings' => $c->mappings->map(fn (ChannelRoomMapping $m): array => [
                    'id' => $m->id,
                    'room_type_id' => $m->room_type_id,
                    'room_type_code' => $m->roomType?->code ?? '-',
                    'room_type_name' => $m->roomType?->name ?? '-',
                    'rate_plan_id' => $m->rate_plan_id,
                    'rate_plan_code' => $m->ratePlan?->code ?? '-',
                    'external_room_id' => $m->external_room_id,
                    'external_rate_id' => $m->external_rate_id,
                    'is_active' => (bool) $m->is_active,
                ])->values()->all(),
                'last_synced_at' => LocalTime::format($c->last_synced_at, $property),
            ])
            ->values();

        $logs = ChannelSyncLog::query()
            ->where('property_id', $property->id)
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (ChannelSyncLog $l): array => [
                'id' => $l->id,
                'channel_connection_id' => $l->channel_connection_id,
                'direction' => $l->direction,
                'external_event_id' => $l->external_event_id,
                'status' => $l->status,
                'processed_at' => LocalTime::format($l->processed_at, $property),
            ])
            ->values();

        $roomTypes = RoomType::query()
            ->where('property_id', $property->id)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (RoomType $rt) => ['id' => $rt->id, 'code' => $rt->code, 'name' => $rt->name])
            ->values();

        $ratePlans = RatePlan::query()
            ->where('property_id', $property->id)
            ->orderBy('code')
            ->get(['id', 'room_type_id', 'code', 'name'])
            ->map(fn (RatePlan $rp) => [
                'id' => $rp->id,
                'room_type_id' => $rp->room_type_id,
                'code' => $rp->code,
                'name' => $rp->name,
            ])
            ->values();

        return Inertia::render('Channels/Index', [
            'property' => [
                'id' => $property->id,
                'name' => $property->name,
                'code' => $property->code,
                'current_business_date' => $property->current_business_date->toDateString(),
            ],
            'connections' => $connections,
            'logs' => $logs,
            'roomTypes' => $roomTypes,
            'ratePlans' => $ratePlans,
        ]);
    }

    public function storeConnection(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'channel_code' => ['required', 'in:booking_com,agoda,expedia,airbnb,channex'],
            'name' => ['required', 'string', 'max:120'],
            'webhook_secret' => ['nullable', 'string', 'min:12', 'max:255'],
            'is_active' => ['boolean'],
        ]);

        $conn = ChannelConnection::query()->firstOrNew([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'channel_code' => $data['channel_code'],
        ]);

        $conn->name = trim($data['name']);
        $conn->is_active = (bool) ($data['is_active'] ?? true);

        if (! empty($data['webhook_secret'])) {
            $conn->webhook_secret_encrypted = trim($data['webhook_secret']);
        } elseif (! $conn->exists && empty($conn->webhook_secret_encrypted)) {
            $conn->webhook_secret_encrypted = 'kala_ota_' . Str::random(32);
        }

        $conn->save();

        return back()->with('success', __('flash.channel_saved', ['name' => $conn->name, 'channel' => $conn->channel_code, 'code' => $property->code]));
    }

    public function updateWebhookSecret(int $connection, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $conn = ChannelConnection::query()
            ->where('property_id', $property->id)
            ->findOrFail($connection);

        $data = $request->validate([
            'webhook_secret' => ['required', 'string', 'min:12', 'max:255'],
        ]);

        $conn->update([
            'webhook_secret_encrypted' => trim($data['webhook_secret']),
        ]);

        return back()->with('success', __('flash.channel_secret_updated', ['name' => $conn->name]));
    }

    public function storeMapping(int $connection, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $conn = ChannelConnection::query()
            ->where('property_id', $property->id)
            ->findOrFail($connection);

        $data = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'rate_plan_id' => ['required', 'integer'],
            'external_room_id' => ['required', 'string', 'max:80'],
            'external_rate_id' => ['required', 'string', 'max:80'],
        ]);

        $roomType = RoomType::query()
            ->where('property_id', $property->id)
            ->findOrFail((int) $data['room_type_id']);

        $ratePlan = RatePlan::query()
            ->where('property_id', $property->id)
            ->findOrFail((int) $data['rate_plan_id']);

        ChannelRoomMapping::updateOrCreate(
            [
                'channel_connection_id' => $conn->id,
                'external_room_id' => trim($data['external_room_id']),
                'external_rate_id' => trim($data['external_rate_id']),
            ],
            [
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'room_type_id' => $roomType->id,
                'rate_plan_id' => $ratePlan->id,
                'is_active' => true,
            ]
        );

        return back()->with('success', __('flash.channel_mapping_saved', ['room' => $data['external_room_id'], 'rate' => $data['external_rate_id']]));
    }

    public function pushAri(int $connection, Request $request, ChannelManagerService $cm): RedirectResponse
    {
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        $property = Property::activeOrFail();

        $conn = ChannelConnection::query()
            ->where('property_id', $property->id)
            ->findOrFail($connection);

        try {
            $result = $cm->pushAri(
                $property,
                $conn,
                $property->current_business_date->toDateString(),
                (int) ($data['days'] ?? 14)
            );

            return back()->with('success', __('flash.channel_ari_pushed', ['items' => $result['items_pushed'], 'batch' => $result['batch_id']]));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
