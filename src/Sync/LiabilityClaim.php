<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use LogicException;

/**
 * What a successful LiabilityCheckClaims::claim() hands the command: the
 * attempt that fences the record step, the link (id and owner), the owner's
 * keys and the access token. The token is never logged and never serialised:
 * var_dump hides it and serialize() refuses.
 */
final class LiabilityClaim
{
    public function __construct(
        public readonly string $attemptId,
        public readonly PlaidItem $item,
        public readonly PlaidCredential $credential,
        private readonly string $accessToken,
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
        throw new LogicException('A liability claim holds an access token and is never serialised.');
    }
}
