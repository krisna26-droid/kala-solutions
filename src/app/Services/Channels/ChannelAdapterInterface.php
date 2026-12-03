<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;

interface ChannelAdapterInterface
{
    /**
     * Dispatch normalized ARI (Availability, Rates, Restrictions) updates to the OTA / Channel Manager.
     *
     * @param  array<int, array<string, mixed>>  $ariUpdates
     * @return array{accepted: bool, batch_id: string, items_count: int}
     */
    public function pushAriBatch(ChannelConnection $connection, array $ariUpdates): array;
}
