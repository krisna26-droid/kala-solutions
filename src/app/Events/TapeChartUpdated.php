<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TapeChartUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, string>  $dates
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly int $propertyId,
        public readonly string $action,
        public readonly int $fromRoomId,
        public readonly int $toRoomId,
        public readonly ?int $reservationRoomId = null,
        public readonly array $dates = [],
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("tenant.{$this->tenantId}.property.{$this->propertyId}.tape-chart"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'tape-chart.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'property_id' => $this->propertyId,
            'action' => $this->action,
            'from_room_id' => $this->fromRoomId,
            'to_room_id' => $this->toRoomId,
            'reservation_room_id' => $this->reservationRoomId,
            'dates' => $this->dates,
            'updated_at' => now()->toIso8601String(),
        ];
    }
}
