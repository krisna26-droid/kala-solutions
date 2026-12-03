<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;
use Illuminate\Support\Str;

class StandardOtaChannelAdapter implements ChannelAdapterInterface
{
    public function pushAriBatch(ChannelConnection $connection, array $ariUpdates): array
    {
        return [
            'accepted' => true,
            'batch_id' => strtoupper($connection->channel_code) . '-ARI-' . Str::upper(Str::random(10)),
            'items_count' => count($ariUpdates),
        ];
    }
}
