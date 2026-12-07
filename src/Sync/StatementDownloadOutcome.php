<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Plaid\PlaidError;

/**
 * How one document download ended, as the record step reads it. Exactly one of
 * the named constructors is used per attempt.
 */
final class StatementDownloadOutcome
{
    public const ACCEPTED = 'accepted';
    public const REFUSED = 'refused';
    public const ERROR = 'error';
    public const FAILED = 'failed';

    private function __construct(
        public readonly string $kind,
        public readonly ?int $plaintextBytes = null,
        public readonly ?int $fileBytes = null,
        public readonly ?string $verdict = null,
        public readonly ?PlaidError $error = null,
    ) {
    }

    /** A complete, valid document is in the file named by the attempt. */
    public static function accepted(int $plaintextBytes, int $fileBytes): self
    {
        return new self(self::ACCEPTED, $plaintextBytes, $fileBytes);
    }

    /** The sink refused the body for good: `too_large` or `not_pdf`. */
    public static function refused(string $verdict): self
    {
        return new self(self::REFUSED, verdict: $verdict);
    }

    /** Plaid, or the transport, answered with an error. */
    public static function error(PlaidError $error): self
    {
        return new self(self::ERROR, error: $error);
    }

    /** A temporary failure of Clarion's own: a hash mismatch, a failed disk write, no answer. */
    public static function failed(string $reason): self
    {
        return new self(self::FAILED, verdict: $reason);
    }
}
