<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use Illuminate\Support\Carbon;

/**
 * SHAPE-ONLY STUB (spec 142 Phase 4 tests; replaced by T055). The claim of a
 * real-time reading (research R5 step 1): it will lock, refuse, write the
 * `queued` row and queue the ONLY ReadRealtimeBalanceJob. Today it answers
 * "accepted" without writing or queuing anything.
 */
class RealtimeBalanceRequests
{
    public const ACCEPTED = 'accepted';
    public const REFUSED = 'refused';

    /** @return array{result: string, refusal?: array} */
    public function request(PlaidAccount $account, Carbon $now): array
    {
        return ['result' => self::ACCEPTED];
    }
}
