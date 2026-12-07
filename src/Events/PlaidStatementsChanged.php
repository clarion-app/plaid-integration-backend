<?php

namespace ClarionApp\PlaidIntegration\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A link's statements, or the status shown for them, changed; broadcast on
 * private-User.{user_id}. The payload is {item_id} only: no statement, period
 * or document value, so the screen refetches its own owner-scoped view.
 *
 * Fire it through Sync\StatementBroadcast, which wraps event() in a try/catch.
 */
class PlaidStatementsChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(private readonly string $userId, private readonly string $itemId)
    {
    }

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('User.'.$this->userId)];
    }

    /** @return array<string, string> */
    public function broadcastWith(): array
    {
        return ['item_id' => $this->itemId];
    }
}
