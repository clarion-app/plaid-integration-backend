<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use LogicException;

/**
 * What a successful InvestmentCheckClaims::claim() hands the command: the
 * attempt that fences every record step, the link (id and owner), the
 * owner's keys, the access token and the transactions window the claim chose.
 * The token is never logged and never serialised: var_dump hides it and
 * serialize() refuses.
 */
final class InvestmentClaim
{
    /**
     * @param array{start: ?string, end: ?string, offset: int} $window the transactions window; empty until the transactions read exists
     */
    public function __construct(
        public readonly string $attemptId,
        public readonly PlaidItem $item,
        public readonly PlaidCredential $credential,
        private readonly string $accessToken,
        public readonly array $window = ['start' => null, 'end' => null, 'offset' => 0],
    ) {
    }

    public function accessToken(): string
    {
        return $this->accessToken;
    }

    public function __debugInfo(): array
    {
        return ['attemptId' => $this->attemptId, 'itemId' => $this->item->id];
    }

    public function __serialize(): array
    {
        throw new LogicException('An investment claim holds an access token and is never serialised.');
    }
}
