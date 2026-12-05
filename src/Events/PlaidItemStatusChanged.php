<?php

namespace ClarionApp\PlaidIntegration\Events;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A link's status, broadcast on private-User.{user_id} when the link is
 * created, when a sync starts or ends, and when its status changes
 * (contracts/api.md §Broadcast).
 *
 * ShouldBroadcastNow: it is fired from inside the queued sync job. The
 * payload is the Item resource without accounts, the same projection GET
 * /items uses, so a pushed item cannot disagree with a fetched one. It holds
 * no secret, cursor or token.
 *
 * Fire it through Sync\ItemStatusBroadcast, which wraps event() in a
 * try/catch.
 */
class PlaidItemStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(private readonly PlaidItem $item)
    {
    }

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('User.'.$this->item->user_id)];
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        $item = $this->item->fresh(['syncState', 'bankFetch', 'actionMemos']) ?? $this->item;

        return ItemResource::make($item)->withoutAccounts()->resolve();
    }
}
