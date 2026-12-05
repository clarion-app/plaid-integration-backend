<?php

namespace ClarionApp\PlaidIntegration\Events;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * SHAPE-ONLY STUB (spec 142 Phase 4 tests; payload added by T060). One
 * account's live update on private-User.{user_id}. Fire it through
 * Sync\AccountBroadcast. Today the payload is empty.
 */
class PlaidAccountChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(private readonly PlaidAccount $account)
    {
    }

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('User.'.$this->account->user_id)];
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [];
    }
}
