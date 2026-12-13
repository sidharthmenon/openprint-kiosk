<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells a shop's agent to fetch jobs and refresh its dashboard now instead of at the next 30 s tick.
 */
class ShopChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly string $machineId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("shop.{$this->machineId}");
    }

    public function broadcastAs(): string
    {
        return 'ShopChanged';
    }

    /** @return array{} */
    public function broadcastWith(): array
    {
        return [];
    }

    public function broadcastQueue(): string
    {
        return 'realtime';
    }
}
