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

    /** The investments product: the memo's action, the consent step's product and the consent start's classification. */
    public const ACTION_INVESTMENTS = 'investments';

    /** One request of an investments check: the holdings call. */
    public const ACTION_INVESTMENT_HOLDINGS = 'investment_holdings';

    /** One request of an investments check: a page of investment transactions. */
    public const ACTION_INVESTMENT_TRANSACTIONS = 'investment_transactions';

    /** The statements product: the memo's action, the consent step's product and the consent start's classification. */
    public const ACTION_STATEMENTS = 'statements';

    /** One check of a statements link: the list call. */
    public const ACTION_STATEMENTS_LIST = 'statements_list';

    /** One check of a statements link: the on-demand refresh call. */
    public const ACTION_STATEMENTS_REFRESH = 'statements_refresh';

    /** One statement document's download. */
    public const ACTION_STATEMENT_DOWNLOAD = 'statement_download';

    public const KIND_NOT_READY = 'not_ready';

    public const KIND_UNAVAILABLE = 'unavailable';

    public const KIND_LINK = 'link';

    public const KIND_ACCOUNT_MISSING = 'account_missing';

    public const KIND_KEYS = 'keys';

    public const KIND_TEMPORARY = 'temporary';

    /** Liabilities and the investments parts: the link has no account Plaid can report on. */
    public const KIND_NO_ACCOUNTS = 'no_accounts';

    public const REASON_PLAN = 'plan';

    public const REASON_INSTITUTION = 'institution';

    /** Liabilities only: the link has not granted the product to Plaid. */
    public const REASON_CONSENT = 'consent';

    /** Keyed by action, so a later product's consent sentence is one more entry. */
    public const CONSENT_MESSAGES = [
        self::ACTION_LIABILITIES => 'This link has not granted liability details. Use Add liability details to grant them.',
        self::ACTION_INVESTMENTS => 'This link has not granted investment details. Use Add investment details to grant them.',
        self::ACTION_STATEMENTS => 'This link has not granted statements. Use Add statements to grant them.',
    ];

    public const PLAN_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Your Plaid account does not include fetching from the bank on demand. Ask Plaid to enable Transactions Refresh, or wait for the automatic download.',
        self::ACTION_REALTIME_BALANCE => 'Your Plaid account does not include real-time balance. Ask Plaid to enable it, or use the cached balance.',
        self::ACTION_RECURRING_STREAMS => 'Your Plaid account does not include recurring transactions. Ask Plaid to enable it.',
        self::ACTION_LIABILITIES      => 'Your Plaid account does not include liability details. Ask Plaid to enable it.',
        self::ACTION_INVESTMENTS => 'Your Plaid account does not include investment details. Ask Plaid to enable it.',
        self::ACTION_INVESTMENT_HOLDINGS => 'Your Plaid account does not include investment details. Ask Plaid to enable it.',
        self::ACTION_INVESTMENT_TRANSACTIONS => 'Your Plaid account does not include investment details. Ask Plaid to enable it.',
        self::ACTION_STATEMENTS => 'Your Plaid account does not include statements. Ask Plaid to enable it.',
        self::ACTION_STATEMENTS_LIST => 'Your Plaid account does not include statements. Ask Plaid to enable it.',
        self::ACTION_STATEMENTS_REFRESH => 'Your Plaid account does not include statements. Ask Plaid to enable it.',
        self::ACTION_STATEMENT_DOWNLOAD => 'Your Plaid account does not include statements. Ask Plaid to enable it.',
    ];

    public const INSTITUTION_UNSUPPORTED_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'This institution does not support fetching from the bank on demand. Clarion will keep downloading it automatically.',
        self::ACTION_REALTIME_BALANCE => 'This institution does not support real-time balance. The cached balance is shown.',
        self::ACTION_RECURRING_STREAMS => 'This institution does not support recurring transactions.',
        self::ACTION_LIABILITIES      => 'This institution does not offer liability details.',
        self::ACTION_INVESTMENTS => 'This institution does not offer investment details.',
        self::ACTION_INVESTMENT_HOLDINGS => 'This institution does not offer investment details.',
        self::ACTION_INVESTMENT_TRANSACTIONS => 'This institution does not offer investment details.',
        self::ACTION_STATEMENTS => 'This institution does not offer statements through Plaid.',
        self::ACTION_STATEMENTS_LIST => 'This institution does not offer statements through Plaid.',
        self::ACTION_STATEMENTS_REFRESH => 'This institution does not offer statements through Plaid.',
        self::ACTION_STATEMENT_DOWNLOAD => 'This institution does not offer statements through Plaid.',
    ];

    public const ACCOUNT_MISSING_MESSAGE = 'This account is no longer shared by the link, so its balance could not be read.';

    public const KEYS_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Plaid did not accept your Plaid keys, so the fetch from the bank did not complete. Check your keys in Plaid settings.',
        self::ACTION_REALTIME_BALANCE => 'Plaid did not accept your Plaid keys, so the real-time balance reading did not complete. Check your keys in Plaid settings.',
        self::ACTION_RECURRING_STREAMS => 'Plaid did not accept your Plaid keys, so recurring payments could not be updated. Check your keys in Plaid settings.',
        self::ACTION_LIABILITIES      => 'Plaid did not accept your Plaid keys, so liability details could not be updated. Check your keys in Plaid settings.',
        self::ACTION_INVESTMENTS => 'Plaid did not accept your Plaid keys, so investment details could not be updated. Check your keys in Plaid settings.',
        self::ACTION_INVESTMENT_HOLDINGS => 'Plaid did not accept your Plaid keys, so holdings could not be updated. Check your keys in Plaid settings.',
        self::ACTION_INVESTMENT_TRANSACTIONS => 'Plaid did not accept your Plaid keys, so investment transactions could not be updated. Check your keys in Plaid settings.',
        self::ACTION_STATEMENTS => 'Plaid did not accept your Plaid keys, so statements could not be updated. Check your keys in Plaid settings.',
        self::ACTION_STATEMENTS_LIST => 'Plaid did not accept your Plaid keys, so statements could not be updated. Check your keys in Plaid settings.',
        self::ACTION_STATEMENTS_REFRESH => 'Plaid did not accept your Plaid keys, so statements could not be updated. Check your keys in Plaid settings.',
        self::ACTION_STATEMENT_DOWNLOAD => 'Plaid did not accept your Plaid keys, so a statement could not be downloaded. Check your keys in Plaid settings.',
    ];

    public const RATE_LIMIT_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Plaid asked Clarion to slow down, so the fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'Plaid asked Clarion to slow down, so the real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Plaid asked Clarion to slow down, so recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Plaid asked Clarion to slow down, so liability details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENTS => 'Plaid asked Clarion to slow down, so investment details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_HOLDINGS => 'Plaid asked Clarion to slow down, so holdings could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_TRANSACTIONS => 'Plaid asked Clarion to slow down, so investment transactions could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS => 'Plaid asked Clarion to slow down, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_LIST => 'Plaid asked Clarion to slow down, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_REFRESH => 'Plaid asked Clarion to slow down, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENT_DOWNLOAD => 'Plaid asked Clarion to slow down, so a statement could not be downloaded yet. Clarion will try again later.',
    ];

    public const INSTITUTION_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Your institution did not respond, so the fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'Your institution did not respond, so the real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Your institution did not respond, so recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Your institution did not respond, so liability details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENTS => 'Your institution did not respond, so investment details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_HOLDINGS => 'Your institution did not respond, so holdings could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_TRANSACTIONS => 'Your institution did not respond, so investment transactions could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS => 'Your institution did not respond, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_LIST => 'Your institution did not respond, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_REFRESH => 'Your institution did not respond, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENT_DOWNLOAD => 'Your institution did not respond, so a statement could not be downloaded yet. Clarion will try again later.',
    ];

    public const UNREACHABLE_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'Clarion could not reach Plaid, so the fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'Clarion could not reach Plaid, so the real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Clarion could not reach Plaid, so recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Clarion could not reach Plaid, so liability details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENTS => 'Clarion could not reach Plaid, so investment details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_HOLDINGS => 'Clarion could not reach Plaid, so holdings could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_TRANSACTIONS => 'Clarion could not reach Plaid, so investment transactions could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS => 'Clarion could not reach Plaid, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_LIST => 'Clarion could not reach Plaid, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_REFRESH => 'Clarion could not reach Plaid, so statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENT_DOWNLOAD => 'Clarion could not reach Plaid, so a statement could not be downloaded yet. Clarion will try again later.',
    ];

    public const PLAIN_MESSAGES = [
        self::ACTION_BANK_FETCH       => 'The fetch from the bank did not complete. You can try again later.',
        self::ACTION_REALTIME_BALANCE => 'The real-time balance reading did not complete. You can try again later.',
        self::ACTION_RECURRING_STREAMS => 'Recurring payments could not be updated. Clarion will try again later.',
        self::ACTION_LIABILITIES      => 'Liability details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENTS => 'Investment details could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_HOLDINGS => 'Holdings could not be updated. Clarion will try again later.',
        self::ACTION_INVESTMENT_TRANSACTIONS => 'Investment transactions could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS => 'Statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_LIST => 'Statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENTS_REFRESH => 'Statements could not be updated. Clarion will try again later.',
        self::ACTION_STATEMENT_DOWNLOAD => 'This statement will be downloaded again later.',
    ];

    /** Recurring streams not ready yet (R7 rule 0); also the "waiting" sentence of the screen. */
    public const NOT_YET_MESSAGE = "Recurring payments are not available yet. They will appear after this link's transactions have downloaded.";

    /** Plaid is still collecting a link's statements (the list and download parts). */
    private const STATEMENTS_NOT_READY_MESSAGE = "Plaid is still collecting this link's statements. Clarion will check again later.";

    /** Plaid is still extracting the first data: the sentence, by the action that asked. */
    public const NOT_READY_MESSAGES = [
        self::ACTION_RECURRING_STREAMS      => self::NOT_YET_MESSAGE,
        self::ACTION_INVESTMENT_HOLDINGS    => "Plaid is still preparing this link's investment history. Clarion will check again later.",
        self::ACTION_INVESTMENT_TRANSACTIONS => "Plaid is still preparing this link's investment history. Clarion will check again later.",
        self::ACTION_STATEMENTS_LIST        => self::STATEMENTS_NOT_READY_MESSAGE,
        self::ACTION_STATEMENT_DOWNLOAD     => self::STATEMENTS_NOT_READY_MESSAGE,
    ];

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

    /** The product an action belongs to: the investments and statements parts map to their product, every other action is its own. */
    public static function productOf(string $action): string
    {
        return match ($action) {
            self::ACTION_INVESTMENT_HOLDINGS, self::ACTION_INVESTMENT_TRANSACTIONS => self::ACTION_INVESTMENTS,
            self::ACTION_STATEMENTS_LIST, self::ACTION_STATEMENTS_REFRESH, self::ACTION_STATEMENT_DOWNLOAD => self::ACTION_STATEMENTS,
            default => $action,
        };
    }

    /**
     * How long an "unavailable" answer for a product is remembered, in hours,
     * by reason. Read from the product's own config keys, never a literal.
     */
    public static function productMemoHours(string $product, string $reason): int
    {
        if ($reason === self::REASON_INSTITUTION) {
            return (int) config("plaid-integration.{$product}_institution_unavailable_days", 7) * 24;
        }

        return (int) config("plaid-integration.{$product}_plan_unavailable_hours", 24);
    }

    /**
     * How long an "unavailable" answer for liabilities is remembered, in
     * hours, by reason. Read from config, never a literal.
     */
    public static function liabilityMemoHours(string $reason): int
    {
        return self::productMemoHours(self::ACTION_LIABILITIES, $reason);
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

        // Rules S1 and S2 (the statements list and download parts only).
        if ($action === self::ACTION_STATEMENTS_LIST || $action === self::ACTION_STATEMENT_DOWNLOAD) {
            if ($code === 'ADDITIONAL_CONSENT_REQUIRED') {
                return ['kind' => self::KIND_UNAVAILABLE, 'reason' => self::REASON_CONSENT, 'message' => self::CONSENT_MESSAGES[self::ACTION_STATEMENTS]];
            }
        }

        // Rule 0 (recurring streams) and rule I2 (the investments parts): the product's first data is not ready.
        if ($code === 'PRODUCT_NOT_READY' && isset(self::NOT_READY_MESSAGES[$action])) {
            return ['kind' => self::KIND_NOT_READY, 'message' => self::NOT_READY_MESSAGES[$action]];
        }

        // Rules I0 and I1 (the investments parts only).
        if ($action === self::ACTION_INVESTMENT_HOLDINGS || $action === self::ACTION_INVESTMENT_TRANSACTIONS) {
            if ($code === 'NO_INVESTMENT_ACCOUNTS') {
                return ['kind' => self::KIND_NO_ACCOUNTS];
            }
            if ($code === 'ADDITIONAL_CONSENT_REQUIRED') {
                return ['kind' => self::KIND_UNAVAILABLE, 'reason' => self::REASON_CONSENT, 'message' => self::CONSENT_MESSAGES[self::ACTION_INVESTMENTS]];
            }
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
