<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use LogicException;

/**
 * How a failed fetch-from-the-bank or real-time-balance call is classified
 * (spec 142 research R8, D8).
 *
 * This is NOT the download's link-state mapping: rules 1 and 2 run before
 * ErrorCatalog is consulted, so a missing Plaid add-on never turns a working
 * link into transactions_unavailable (FR-020). Every sentence is a constant of
 * this class (or ErrorCatalog's own for a link error): no Plaid text is ever
 * returned, and none is longer than 255 characters.
 */
class OnDemandCatalog
{
    public const ACTION_BANK_FETCH = 'bank_fetch';

    public const ACTION_REALTIME_BALANCE = 'realtime_balance';

    public const ACTION_RECURRING_STREAMS = 'recurring_streams';

    public const ACTION_LIABILITIES = 'liabilities';

    public const KIND_NOT_READY = 'not_ready';

    public const KIND_UNAVAILABLE = 'unavailable';

    public const KIND_LINK = 'link';

    public const KIND_ACCOUNT_MISSING = 'account_missing';

    public const KIND_KEYS = 'keys';

    public const KIND_TEMPORARY = 'temporary';

    /** Liabilities only: the link has no card or loan account Plaid can report on. */
    public const KIND_NO_ACCOUNTS = 'no_accounts';

    public const REASON_PLAN = 'plan';

    public const REASON_INSTITUTION = 'institution';

    /** Liabilities only: the link has not granted the product to Plaid. */
    public const REASON_CONSENT = 'consent';

    /** Keyed by action, so a later product's consent sentence is one more entry. */
    public const CONSENT_MESSAGES = [
        self::ACTION_LIABILITIES => 'This link has not granted liability details. Use Add liability details to grant them.',
    ];

    public const PLAN_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Your Plaid account does not include fetching from the bank on demand. Ask Plaid to enable Transactions Refresh, or wait for the automatic download.',
        self::ACTION_REALTIME_BALANCE => 'Your Plaid account does not include real-time balance. Ask Plaid to enable it, or use the cached balance.',
        self::ACTION_RECURRING_STREAMS => 'Your Plaid account does not include recurring transactions. Ask Plaid to enable it.',
        self::ACTION_LIABILITIES      => 'Your Plaid account does not include liability details. Ask Plaid to enable it.',
    ];

    public const INSTITUTION_UNSUPPORTED_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'This institution does not support fetching from the bank on demand. Clarion will keep downloading it automatically.',
        self::ACTION_REALTIME_BALANCE => 'This institution does not support real-time balance. The cached balance is shown.',
        self::ACTION_RECURRING_STREAMS => 'This institution does not support recurring transactions.',
        self::ACTION_LIABILITIES      => 'This institution does not offer liability details.',
    ];

    public const ACCOUNT_MISSING_MESSAGE = 'This account is no longer shared by the link, so its balance could not be read.';

    public const KEYS_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Plaid did not accept your Plaid keys, so the fetch from the bank did not complete. Check your keys in Plaid settings.',
        self::ACTION_REALTIME_BALANCE => 'Plaid did not accept your Plaid keys, so the real-time balance reading did not complete. Check your keys in Plaid settings.',
        self::ACTION_RECURRING_STREAMS => 'Plaid did not accept your Plaid keys, so recurring payments could not be updated. Check your keys in Plaid settings.',
        self::ACTION_LIABILITIES      => 'Plaid did not accept your Plaid keys, so liability details could not be updated. Check your keys in Plaid settings.',
    ];

    public const RATE_LIMIT_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Plaid asked Clarion to slow down, so the fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'Plaid asked Clarion to slow down, so the real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Plaid asked Clarion to slow down, so recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Plaid asked Clarion to slow down, so liability details could not be updated. Clarion will try again later.',
    ];

    public const INSTITUTION_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Your institution did not respond, so the fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'Your institution did not respond, so the real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Your institution did not respond, so recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Your institution did not respond, so liability details could not be updated. Clarion will try again later.',
    ];

    public const UNREACHABLE_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Clarion could not reach Plaid, so the fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'Clarion could not reach Plaid, so the real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Clarion could not reach Plaid, so recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Clarion could not reach Plaid, so liability details could not be updated. Clarion will try again later.',
    ];

    public const PLAIN_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'The fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'The real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Liability details could not be updated. Clarion will try again later.',
    ];

    /** Recurring streams not ready yet (R7 rule 0); also the "waiting" sentence of the screen. */
    public const NOT_YET_MESSAGE = "Recurring payments are not available yet. They will appear after this link's transactions have downloaded.";

    /** A reading that ended past its progress limit (API 409/expired sentence). */
    public const EXPIRED_MESSAGE = 'The real-time balance did not complete. You can ask again.';

    private const PLAN_CODES = ['INVALID_PRODUCT', 'PRODUCT_NOT_ENABLED'];

    private const KEYS_CODES = ['INVALID_API_KEYS', 'UNAUTHORIZED_ENVIRONMENT'];

    private const RATE_LIMIT_CODES = [
        PlaidError::CODE_RATE_LIMITED,
        'RATE_LIMIT_EXCEEDED',
        'BALANCE_LIMIT',
        'TRANSACTIONS_LIMIT',
    ];

    private const INSTITUTION_CODES = [
        'INSTITUTION_DOWN',
        'INSTITUTION_NOT_RESPONDING',
        'INSTITUTION_NOT_AVAILABLE',
        'INSTITUTION_NO_LONGER_SUPPORTED',
    ];

    private const UNREACHABLE_CODES = [
        PlaidError::CODE_NETWORK,
        PlaidError::CODE_SERVER,
        'INTERNAL_SERVER_ERROR',
        'PLANNED_MAINTENANCE',
    ];

    /**
     * How long an "unavailable" answer for liabilities is remembered, in
     * hours, by reason. Read from config, never a literal.
     */
    public static function liabilityMemoHours(string $reason): int
    {
        if ($reason === self::REASON_INSTITUTION) {
            return (int) config('plaid-integration.liabilities_institution_unavailable_days', 7) * 24;
        }

        return (int) config('plaid-integration.liabilities_plan_unavailable_hours', 24);
    }

    /**
     * @return array{kind: string, message?: string, reason?: string, outcome?: string}
     *         `reason` (plan|institution|consent) for unavailable, `outcome`
     *         (ErrorCatalog attention|disconnect) for link. `no_accounts` has
     *         no message: there is nothing to say.
     */
    public static function classify(PlaidError $error, string $action): array
    {
        $code = $error->errorCode;

        // Rule 0 (recurring streams only): the product's first data is not ready.
        if ($action === self::ACTION_RECURRING_STREAMS && $code === 'PRODUCT_NOT_READY') {
            return ['kind' => self::KIND_NOT_READY, 'message' => self::NOT_YET_MESSAGE];
        }

        // Rules L0 and L1 (liabilities only).
        if ($action === self::ACTION_LIABILITIES) {
            if ($code === 'NO_LIABILITY_ACCOUNTS') {
                return ['kind' => self::KIND_NO_ACCOUNTS];
            }
            if ($code === 'ADDITIONAL_CONSENT_REQUIRED') {
                return ['kind' => self::KIND_UNAVAILABLE, 'reason' => self::REASON_CONSENT, 'message' => self::CONSENT_MESSAGES[$action]];
            }
        }

        // Rules 1 and 2 come before ErrorCatalog, which maps the same codes to
        // OUTCOME_UNAVAILABLE (a link-wide stop).
        if (in_array($code, self::PLAN_CODES, true)) {
            return ['kind' => self::KIND_UNAVAILABLE, 'reason' => self::REASON_PLAN, 'message' => self::PLAN_MESSAGES[$action]];
        }
        if ($code === 'PRODUCTS_NOT_SUPPORTED') {
            return ['kind' => self::KIND_UNAVAILABLE, 'reason' => self::REASON_INSTITUTION, 'message' => self::INSTITUTION_UNSUPPORTED_MESSAGES[$action]];
        }

        // Rule 3.
        $outcome = ErrorCatalog::outcome($error);
        if ($outcome === ErrorCatalog::OUTCOME_UNAVAILABLE) {
            throw new LogicException('An unavailable code must be classified before ErrorCatalog is consulted.');
        }
        if ($outcome === ErrorCatalog::OUTCOME_ATTENTION || $outcome === ErrorCatalog::OUTCOME_DISCONNECT) {
            return ['kind' => self::KIND_LINK, 'outcome' => $outcome, 'message' => ErrorCatalog::message($error)];
        }

        if ($code === 'INVALID_ACCOUNT_ID' && $action === self::ACTION_REALTIME_BALANCE) {
            return ['kind' => self::KIND_ACCOUNT_MISSING, 'message' => self::ACCOUNT_MISSING_MESSAGE];
        }

        if (in_array($code, self::KEYS_CODES, true)) {
            return ['kind' => self::KIND_KEYS, 'message' => self::KEYS_MESSAGES[$action]];
        }

        if (in_array($code, self::RATE_LIMIT_CODES, true) || $error->errorType === 'RATE_LIMIT_EXCEEDED') {
            return ['kind' => self::KIND_TEMPORARY, 'message' => self::RATE_LIMIT_MESSAGES[$action]];
        }
        if (in_array($code, self::INSTITUTION_CODES, true)) {
            return ['kind' => self::KIND_TEMPORARY, 'message' => self::INSTITUTION_MESSAGES[$action]];
        }
        if (in_array($code, self::UNREACHABLE_CODES, true)) {
            return ['kind' => self::KIND_TEMPORARY, 'message' => self::UNREACHABLE_MESSAGES[$action]];
        }

        return ['kind' => self::KIND_TEMPORARY, 'message' => self::PLAIN_MESSAGES[$action]];
    }
}
