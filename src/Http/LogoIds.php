<?php

namespace ClarionApp\PlaidIntegration\Http;

/**
 * Shape-only stub (spec 141 T071 implements it).
 */
class LogoIds
{
    /**
     * @param iterable<\ClarionApp\PlaidIntegration\Models\PlaidTransaction> $transactions
     * @return array<string, string> transaction id => served logo id
     */
    public function forTransactions(iterable $transactions): array
    {
        return [];
    }
}
