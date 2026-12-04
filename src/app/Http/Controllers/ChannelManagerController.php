<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\ChannelSyncLog;
use App\Models\Property;
use App\Services\Channels\ChannelManagerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ChannelManagerController extends Controller
{
    public function index(Request $request): Response
    {
        $property = Property::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->firstOrFail();

        $mappingCounts = DB::table('channel_room_mappings')
            ->where('property_id', $property->id)
            ->select('channel_connection_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('channel_connection_id')
            ->pluck('cnt', 'channel_connection_id');

        $connections = ChannelConnection::query()
            ->where('property_id', $property->id)
            ->orderBy('id')
            ->get()
            ->map(fn (ChannelConnection $c): array => [
                'id' => $c->id,
                'channel_code' => $c->channel_code,
                'name' => $c->name ?? strtoupper($c->channel_code),
                'is_active' => (bool) $c->is_active,
                'room_mappings_count' => (int) ($mappingCounts[$c->id] ?? 0),
                'last_synced_at' => $c->last_synced_at?->toDateTimeString(),
            ])
            ->values();

        $logs = ChannelSyncLog::query()
            ->where('property_id', $property->id)
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (ChannelSyncLog $l): array => [
                'id' => $l->id,
                'channel_connection_id' => $l->channel_connection_id,
                'direction' => $l->direction,
                'external_event_id' => $l->external_event_id,
                'status' => $l->status,
                'processed_at' => $l->processed_at?->toDateTimeString(),
            ])
            ->values();

        return Inertia::render('Channels/Index', [
            'property' => [
                'id' => $property->id,
                'name' => $property->name,
                'current_business_date' => $property->current_business_date->toDateString(),
            ],
            'connections' => $connections,
            'logs' => $logs,
        ]);
    }

    public function pushAri(int $connection, Request $request, ChannelManagerService $cm): RedirectResponse
    {
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        $property = Property::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->firstOrFail();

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

            return back()->with('success', "ARI berhasil disinkronkan ({$result['items_pushed']} item, Batch: {$result['batch_id']}).");
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}