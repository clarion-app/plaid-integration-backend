<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use LogicException;

/**
 * What a successful StatementDownloadClaims::claim() hands the job: the attempt
 * that fences the record step, the link, the statement to fetch, the owner's
 * keys and the access token. The token is never logged and never serialised:
 * var_dump hides it and serialize() refuses.
 */
final class StatementDownloadClaim
{
    public function __construct(
        public readonly string $attemptId,
        public readonly PlaidItem $item,
        public readonly string $statementId,
        public readonly string $plaidStatementId,
        public readonly PlaidCredential $credential,
        private readonly string $accessToken,
    ) {
    }

    public function accessToken(): string
    {
        return $this->accessToken;
    }

    /** The name of the file this attempt writes. */
    public function fileName(): string
    {
        return $this->attemptId.'.cps';
    }

    public function __debugInfo(): array
    {
        return ['attemptId' => $this->attemptId, 'itemId' => $this->item->id, 'statementId' => $this->statementId];
    }

    public function __serialize(): array
    {
        throw new LogicException('A statement download claim holds an access token and is never serialised.');
    }
}
