<?php

namespace ClarionApp\PlaidIntegration\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A link's investment check was recorded, broadcast on private-User.{user_id}.
 * The payload is {item_id} only: no holding or security value, so the screen
 * refetches its own owner-scoped view.
 *
 * Fire it through Sync\InvestmentBroadcast, which wraps event() in a try/catch.
 */
class PlaidInvestmentsChanged implements ShouldBroadcastNow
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
