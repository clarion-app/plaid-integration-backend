<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * What ConsentSteps::claimConfirmation() hands the completion: a refusal
 * (409 body), an outcome that needs no Plaid call, or a claim to confirm with
 * the attempt that fences the finish, the claim time, the owner's keys and
 * the access token. The token is never logged and never serialised: var_dump
 * hides it and serialize() refuses.
 */
final class ConsentClaim
{
    private function __construct(
        public readonly ?array $refusal,
        public readonly ?string $outcome,
        public readonly ?string $attemptId,
        public readonly ?Carbon $askedAt,
        public readonly ?PlaidCredential $credential,
        private readonly ?string $accessToken,
    ) {
    }

    public static function refused(array $body): self
    {
        return new self($body, null, null, null, null, null);
    }

    public static function answered(string $outcome): self
    {
        return new self(null, $outcome, null, null, null, null);
    }

    public static function claimed(string $attemptId, Carbon $askedAt, PlaidCredential $credential, string $accessToken): self
    {
        return new self(null, null, $attemptId, $askedAt, $credential, $accessToken);
    }

    public function accessToken(): string
    {
        return (string) $this->accessToken;
    }

    public function __debugInfo(): array
    {
        return ['attemptId' => $this->attemptId, 'outcome' => $this->outcome];
    }

    public function __serialize(): array
    {
        throw new LogicException('A consent claim holds an access token and is never serialised.');
    }
}
