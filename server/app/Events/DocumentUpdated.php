<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells the customer's order page to reload. The channel name carries the order's random
 * channel key, which only the session that placed the order knows; nothing else is sent.
 */
class DocumentUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly string $channelKey) {}

    public function broadcastOn(): Channel
    {
        return new Channel("order.{$this->channelKey}");
    }

    public function broadcastAs(): string
    {
        return 'DocumentUpdated';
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
