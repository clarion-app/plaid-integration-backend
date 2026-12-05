<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/** STUB (spec 142 T006-T013): shape only; the R8 table comes in T018. */
class OnDemandCatalog
{
    public const ACTION_BANK_FETCH = 'bank_fetch';

    public const ACTION_REALTIME_BALANCE = 'realtime_balance';

    /** @return array{kind: string, message: ?string} */
    public static function classify(PlaidError $error, string $action): array
    {
        return ['kind' => 'temporary', 'message' => null];
    }
}
