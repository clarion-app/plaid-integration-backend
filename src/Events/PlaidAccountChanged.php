<?php

namespace ClarionApp\PlaidIntegration\Events;

use ClarionApp\PlaidIntegration\Http\Resources\AccountResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One account's live update on private-User.{user_id} (contracts/api.md,
 * research R12): queued, started and ended readings.
 *
 * ShouldBroadcastNow: it is fired from inside the queued reading job. The
 * payload is the Account resource resolved fresh plus `item_id`, the same
 * projection GET /items uses, so a pushed account cannot disagree with a
 * fetched one. It holds no secret, attempt id or baseline.
 *
 * Fire it through Sync\AccountBroadcast, which wraps event() in a try/catch.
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
        $account = AccountResource::fresh($this->account);

        return AccountResource::make($account)->resolve() + ['item_id' => (string) $account->plaid_item_id];
    }
}
