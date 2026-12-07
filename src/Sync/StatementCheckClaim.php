<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use LogicException;

/**
 * What a successful StatementCheckClaims::claim() hands the command: the
 * attempt that fences every record step, the link, the owner's keys, the
 * access token and whether a refresh may follow the list (never on a link's
 * first completed check).
 * The token is never logged and never serialised: var_dump hides it and
 * serialize() refuses.
 */
final class StatementCheckClaim
{
    public function __construct(
        public readonly string $attemptId,
        public readonly PlaidItem $item,
        public readonly PlaidCredential $credential,
        private readonly string $accessToken,
        public readonly bool $refreshAllowed = false,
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
        throw new LogicException('A statements claim holds an access token and is never serialised.');
    }
}
