<?php

declare(strict_types=1);

namespace Modules\Sales\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class CustomerDisplayUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string,mixed>|null  $payload
     */
    public function __construct(
        public readonly int $merchantId,
        public readonly int $posDeviceId,
        public readonly string $eventType,
        public readonly ?array $payload = null,
    ) {}

    /**
     * @param  array<string,mixed>  $payload
     */
    public static function snapshot(int $merchantId, int $posDeviceId, array $payload): self
    {
        return new self(
            merchantId: $merchantId,
            posDeviceId: $posDeviceId,
            eventType: 'snapshot',
            payload: $payload,
        );
    }

    public static function disconnected(int $merchantId, int $posDeviceId): self
    {
        return new self(
            merchantId: $merchantId,
            posDeviceId: $posDeviceId,
            eventType: 'disconnected',
            payload: null,
        );
    }

    public static function channelName(int $merchantId, int $posDeviceId): string
    {
        return "cfd.merchant.{$merchantId}.device.{$posDeviceId}";
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(self::channelName($this->merchantId, $this->posDeviceId)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'customer-display.updated';
    }

    /**
     * @return array<string,mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'type' => $this->eventType,
            'payload' => $this->payload,
            'sent_at' => now()->toIso8601String(),
        ];
    }
}
