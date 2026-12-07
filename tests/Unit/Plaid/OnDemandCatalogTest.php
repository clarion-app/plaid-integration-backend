<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * Research R8 and D8: how a failed fetch-from-the-bank or real-time-balance
 * call is classified, evaluated before ErrorCatalog. Every error is a real
 * PlaidError built from a Plaid error body through PlaidError::fromResponse
 * (or fromGuzzle for no answer at all), never from hand-set fields.
 *
 * classify() returns ['kind' => unavailable|link|account_missing|keys|temporary,
 * 'message' => the fixed sentence], plus 'reason' (plan|institution, the memo
 * kind) for unavailable and 'outcome' (ErrorCatalog's attention|disconnect) for link.
 */
class OnDemandCatalogTest extends TestCase
{
    private const FETCH = OnDemandCatalog::ACTION_BANK_FETCH;
    private const BALANCE = OnDemandCatalog::ACTION_REALTIME_BALANCE;

    private const WORD = [
        self::FETCH   => 'fetch from the bank',
        self::BALANCE => 'real-time balance reading',
    ];

    /** A PlaidError exactly as the client builds it from a Plaid error body. */
    private function plaid(string $type, string $code, int $status = 400): PlaidError
    {
        $answer = PlaidResponses::error($type, $code, 'a display message', $status);

        return PlaidError::fromResponse(new Response($answer['status'], ['Content-Type' => 'application/json'], json_encode($answer['body'])));
    }

    private function noAnswer(): PlaidError
    {
        return PlaidError::fromGuzzle(new ConnectException('refused', new Request('POST', 'https://sandbox.plaid.com/accounts/balance/get')));
    }

    private function notPlaidJson(int $status): PlaidError
    {
        return PlaidError::fromResponse(new Response($status, [], '<html><body>Bad gateway</body></html>'));
    }

    private function slowDown(string $action): string
    {
        return 'Plaid asked Clarion to slow down, so the '.self::WORD[$action].' did not complete. You can try again later.';
    }

    private function institution(string $action): string
    {
        return 'Your institution did not respond, so the '.self::WORD[$action].' did not complete. You can try again later.';
    }

    private function unreachable(string $action): string
    {
        return 'Clarion could not reach Plaid, so the '.self::WORD[$action].' did not complete. You can try again later.';
    }

    private function plain(string $action): string
    {
        return 'The '.self::WORD[$action].' did not complete. You can try again later.';
    }

    private function keys(string $action): string
    {
        return 'Plaid did not accept your Plaid keys, so the '.self::WORD[$action].' did not complete. Check your keys in Plaid settings.';
    }

    /** @return array<string, array{0: string}> */
    public static function actions(): array
    {
        return [
            'the fetch from the bank'      => [self::FETCH],
            'the real-time balance reading' => [self::BALANCE],
        ];
    }

    #[DataProvider('actions')]
    #[Test]
    public function a_missing_plaid_product_is_unavailable_for_the_plan_and_never_a_link_change(string $action): void
    {
        $sentence = $action === self::FETCH
            ? 'Your Plaid account does not include fetching from the bank on demand. Ask Plaid to enable Transactions Refresh, or wait for the automatic download.'
            : 'Your Plaid account does not include real-time balance. Ask Plaid to enable it, or use the cached balance.';

        foreach ([['INVALID_INPUT', 'INVALID_PRODUCT'], ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), $action);

            $this->assertSame('unavailable', $result['kind'], $code);
            $this->assertSame('plan', $result['reason'] ?? null, $code);
            $this->assertSame($sentence, $result['message'], $code);
        }
    }

    #[DataProvider('actions')]
    #[Test]
    public function an_institution_that_does_not_support_the_product_is_unavailable_before_errorcatalog_is_asked(string $action): void
    {
        $error = $this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED');
        $sentence = $action === self::FETCH
            ? 'This institution does not support fetching from the bank on demand. Clarion will keep downloading it automatically.'
            : 'This institution does not support real-time balance. The cached balance is shown.';

        $this->assertSame(ErrorCatalog::OUTCOME_UNAVAILABLE, ErrorCatalog::outcome($error), 'premise: the download catalogue maps it to transactions_unavailable');

        $result = OnDemandCatalog::classify($error, $action);

        $this->assertSame('unavailable', $result['kind']);
        $this->assertSame('institution', $result['reason'] ?? null);
        $this->assertSame($sentence, $result['message']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function linkErrors(): array
    {
        $rows = [];
        foreach ([self::FETCH, self::BALANCE] as $action) {
            foreach ([
                ['ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', ErrorCatalog::OUTCOME_ATTENTION],
                ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN', ErrorCatalog::OUTCOME_DISCONNECT],
                ['ITEM_ERROR', 'ITEM_NOT_FOUND', ErrorCatalog::OUTCOME_DISCONNECT],
            ] as [$type, $code, $outcome]) {
                $rows[$action.' '.$code] = [$action, $type.'/'.$code, $outcome];
            }
        }

        return $rows;
    }

    #[DataProvider('linkErrors')]
    #[Test]
    public function an_error_about_the_link_itself_is_a_link_kind_with_the_downloads_own_sentence(string $action, string $typeAndCode, string $outcome): void
    {
        [$type, $code] = explode('/', $typeAndCode);
        $error = $this->plaid($type, $code);

        $result = OnDemandCatalog::classify($error, $action);

        $this->assertSame('link', $result['kind']);
        $this->assertSame(ErrorCatalog::message($error), $result['message']);
        $this->assertSame($outcome, $result['outcome'] ?? null, 'the writer hands this to LinkErrorRecorder');
    }

    #[Test]
    public function an_account_no_longer_shared_is_account_missing_for_the_balance_action_only(): void
    {
        $error = $this->plaid('INVALID_INPUT', 'INVALID_ACCOUNT_ID');

        $balance = OnDemandCatalog::classify($error, self::BALANCE);
        $this->assertSame('account_missing', $balance['kind']);
        $this->assertSame('This account is no longer shared by the link, so its balance could not be read.', $balance['message']);

        $fetch = OnDemandCatalog::classify($error, self::FETCH);
        $this->assertSame('temporary', $fetch['kind'], 'a fetch names no account');
        $this->assertSame($this->plain(self::FETCH), $fetch['message']);
    }

    /** @return array<string, array{0: string, 1: PlaidError}> */
    private function rateLimitErrors(): array
    {
        $rows = [
            'BALANCE_LIMIT'               => $this->plaid('RATE_LIMIT_EXCEEDED', 'BALANCE_LIMIT', 429),
            'TRANSACTIONS_LIMIT'          => $this->plaid('RATE_LIMIT_EXCEEDED', 'TRANSACTIONS_LIMIT', 429),
            'RATE_LIMIT_EXCEEDED'         => $this->plaid('RATE_LIMIT_EXCEEDED', 'RATE_LIMIT_EXCEEDED', 429),
            'another code of that type'   => $this->plaid('RATE_LIMIT_EXCEEDED', 'ACCOUNTS_LIMIT', 429),
            'a 429 without a Plaid code'  => PlaidError::fromResponse(new Response(429, [], '{}')),
        ];
        $this->assertSame(PlaidError::CODE_RATE_LIMITED, $rows['a 429 without a Plaid code']->errorCode, 'premise');

        return $rows;
    }

    #[DataProvider('actions')]
    #[Test]
    public function every_rate_limit_is_temporary_with_the_slow_down_sentence(string $action): void
    {
        foreach ($this->rateLimitErrors() as $label => $error) {
            $result = OnDemandCatalog::classify($error, $action);

            $this->assertSame('temporary', $result['kind'], $label);
            $this->assertSame($this->slowDown($action), $result['message'], $label);
        }
    }

    #[DataProvider('actions')]
    #[Test]
    public function the_four_institution_codes_are_temporary_with_the_institution_sentence(string $action): void
    {
        foreach (['INSTITUTION_DOWN', 'INSTITUTION_NOT_RESPONDING', 'INSTITUTION_NOT_AVAILABLE', 'INSTITUTION_NO_LONGER_SUPPORTED'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('INSTITUTION_ERROR', $code, 400), $action);

            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->institution($action), $result['message'], $code);
        }
    }

    #[DataProvider('actions')]
    #[Test]
    public function no_answer_a_server_failure_and_maintenance_are_temporary_with_the_could_not_reach_sentence(string $action): void
    {
        $cases = [
            'network'               => $this->noAnswer(),
            'server (not Plaid json)' => $this->notPlaidJson(502),
            'INTERNAL_SERVER_ERROR' => $this->plaid('API_ERROR', 'INTERNAL_SERVER_ERROR', 500),
            'PLANNED_MAINTENANCE'   => $this->plaid('API_ERROR', 'PLANNED_MAINTENANCE', 503),
        ];
        $this->assertSame(PlaidError::CODE_NETWORK, $cases['network']->errorCode, 'premise: the real failure path');
        $this->assertSame(PlaidError::CODE_SERVER, $cases['server (not Plaid json)']->errorCode, 'premise: the real failure path');

        foreach ($cases as $label => $error) {
            $result = OnDemandCatalog::classify($error, $action);

            $this->assertSame('temporary', $result['kind'], $label);
            $this->assertSame($this->unreachable($action), $result['message'], $label);
        }
    }

    #[DataProvider('actions')]
    #[Test]
    public function rejected_plaid_keys_are_the_keys_kind_with_the_per_action_sentence(string $action): void
    {
        foreach ([$this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), $this->plaid('INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT', 400)] as $error) {
            $result = OnDemandCatalog::classify($error, $action);

            $this->assertSame('keys', $result['kind'], $error->errorCode);
            $this->assertSame($this->keys($action), $result['message'], $error->errorCode);
            $this->assertNotContains($result['kind'], ['temporary', 'unavailable', 'link'], 'never the retry, plan or link sentence');
        }
    }

    #[DataProvider('actions')]
    #[Test]
    public function any_other_code_is_temporary_with_the_plain_sentence(string $action): void
    {
        $cases = [
            'INVALID_FIELD' => $this->plaid('INVALID_REQUEST', 'INVALID_FIELD'),
            'unknown'       => PlaidError::fromResponse(new Response(400, [], '{}')),
            'a code of its own' => $this->plaid('API_ERROR', 'SOMETHING_NEW'),
        ];
        $this->assertSame(PlaidError::CODE_UNKNOWN, $cases['unknown']->errorCode, 'premise');

        foreach ($cases as $label => $error) {
            $result = OnDemandCatalog::classify($error, $action);

            $this->assertSame('temporary', $result['kind'], $label);
            $this->assertSame($this->plain($action), $result['message'], $label);
        }
    }

    #[Test]
    public function the_two_codes_errorcatalog_calls_unavailable_are_never_classified_link(): void
    {
        $unavailable = (new ReflectionClass(ErrorCatalog::class))->getConstant('UNAVAILABLE');
        $this->assertSame(['PRODUCTS_NOT_SUPPORTED', 'PRODUCT_NOT_ENABLED'], $unavailable, 'premise');

        foreach ($unavailable as $code) {
            foreach ([self::FETCH, self::BALANCE] as $action) {
                $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', $code), $action);

                $this->assertNotSame('link', $result['kind'], "{$code} must never touch the link ({$action})");
                $this->assertSame('unavailable', $result['kind'], "{$code} ({$action})");
            }
        }
    }

    #[Test]
    public function every_sentence_the_catalogue_can_give_is_a_constant_within_255_characters_with_no_placeholder(): void
    {
        $errors = [
            $this->plaid('INVALID_INPUT', 'INVALID_PRODUCT'),
            $this->plaid('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'),
            $this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'),
            $this->plaid('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'),
            $this->plaid('INVALID_INPUT', 'INVALID_ACCESS_TOKEN'),
            $this->plaid('ITEM_ERROR', 'ITEM_NOT_FOUND'),
            $this->plaid('INVALID_INPUT', 'INVALID_ACCOUNT_ID'),
            $this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401),
            $this->plaid('RATE_LIMIT_EXCEEDED', 'BALANCE_LIMIT', 429),
            $this->plaid('INSTITUTION_ERROR', 'INSTITUTION_DOWN'),
            $this->noAnswer(),
            $this->notPlaidJson(500),
            $this->plaid('INVALID_REQUEST', 'INVALID_FIELD'),
        ];

        $sentences = [];
        foreach ([self::FETCH, self::BALANCE] as $action) {
            foreach ($errors as $error) {
                $message = OnDemandCatalog::classify($error, $action)['message'];

                $this->assertIsString($message, "{$action}: {$error->errorCode} has a sentence");
                $this->assertNotSame('', $message);
                $this->assertLessThanOrEqual(255, mb_strlen($message), $message);
                $this->assertStringNotContainsString('{action}', $message);
                $this->assertStringNotContainsString('{', $message, 'no placeholder of any kind');
                $this->assertSame($message, OnDemandCatalog::classify($error, $action)['message'], 'a constant: the same answer every time');
                $sentences[$message] = true;
            }
        }
        $this->assertGreaterThanOrEqual(14, count($sentences), 'the table has distinct sentences, not one for everything');
    }

    #[Test]
    public function the_catalogues_own_constants_are_short_fixed_sentences(): void
    {
        $constants = (new ReflectionClass(OnDemandCatalog::class))->getConstants();
        $strings = [];
        array_walk_recursive($constants, function ($value, $key) use (&$strings) {
            if (is_string($value)) {
                $strings[] = $value;
            }
        });

        $sentences = array_filter($strings, fn (string $s) => str_contains($s, ' '));
        $this->assertNotEmpty($sentences, 'the sentences are constants of the class');
        foreach ($sentences as $sentence) {
            $this->assertLessThanOrEqual(255, mb_strlen($sentence), $sentence);
            $this->assertStringNotContainsString('{action}', $sentence);
        }
    }

    // ---- Spec 143 (research R7, D7): the third action, recurring streams ----

    private const RECURRING = OnDemandCatalog::ACTION_RECURRING_STREAMS;

    private const RECURRING_NOT_YET = "Recurring payments are not available yet. They will appear after this link's transactions have downloaded.";
    private const RECURRING_PLAN = 'Your Plaid account does not include recurring transactions. Ask Plaid to enable it.';
    private const RECURRING_INSTITUTION = 'This institution does not support recurring transactions.';
    private const RECURRING_KEYS = 'Plaid did not accept your Plaid keys, so recurring payments could not be updated. Check your keys in Plaid settings.';
    private const RECURRING_SLOW_DOWN = 'Plaid asked Clarion to slow down, so recurring payments could not be updated. Clarion will try again later.';
    private const RECURRING_INSTITUTION_DOWN = 'Your institution did not respond, so recurring payments could not be updated. Clarion will try again later.';
    private const RECURRING_UNREACHABLE = 'Clarion could not reach Plaid, so recurring payments could not be updated. Clarion will try again later.';
    private const RECURRING_PLAIN = 'Recurring payments could not be updated. Clarion will try again later.';

    #[Test]
    public function product_not_ready_is_the_not_ready_kind_for_recurring_streams_only(): void
    {
        $error = $this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY');

        $result = OnDemandCatalog::classify($error, self::RECURRING);

        $this->assertSame('not_ready', $result['kind']);
        $this->assertSame(self::RECURRING_NOT_YET, $result['message']);
        $this->assertArrayNotHasKey('outcome', $result, 'no link change');
        $this->assertArrayNotHasKey('reason', $result, 'no memo');

        foreach ([self::FETCH, self::BALANCE] as $action) {
            $other = OnDemandCatalog::classify($error, $action);

            $this->assertSame('temporary', $other['kind'], "{$action}: classified exactly as before spec 143");
            $this->assertSame($this->plain($action), $other['message'], $action);
        }
    }

    #[Test]
    public function a_missing_plaid_product_is_unavailable_for_the_plan_for_recurring_streams(): void
    {
        foreach ([['INVALID_INPUT', 'INVALID_PRODUCT'], ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), self::RECURRING);

            $this->assertSame('unavailable', $result['kind'], $code);
            $this->assertSame('plan', $result['reason'] ?? null, $code);
            $this->assertSame(self::RECURRING_PLAN, $result['message'], $code);
        }
    }

    #[Test]
    public function an_institution_without_recurring_support_is_unavailable_before_errorcatalog_is_asked(): void
    {
        $error = $this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED');
        $this->assertSame(ErrorCatalog::OUTCOME_UNAVAILABLE, ErrorCatalog::outcome($error), 'premise: the download catalogue would stop the whole link');

        $result = OnDemandCatalog::classify($error, self::RECURRING);

        $this->assertSame('unavailable', $result['kind']);
        $this->assertSame('institution', $result['reason'] ?? null);
        $this->assertSame(self::RECURRING_INSTITUTION, $result['message']);
        $this->assertArrayNotHasKey('outcome', $result, 'never a link change (FR-017)');
    }

    #[Test]
    public function an_error_about_the_link_itself_is_a_link_kind_for_recurring_streams_with_the_downloads_sentence(): void
    {
        foreach ([
            ['ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', ErrorCatalog::OUTCOME_ATTENTION],
            ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN', ErrorCatalog::OUTCOME_DISCONNECT],
            ['ITEM_ERROR', 'ITEM_NOT_FOUND', ErrorCatalog::OUTCOME_DISCONNECT],
        ] as [$type, $code, $outcome]) {
            $error = $this->plaid($type, $code);

            $result = OnDemandCatalog::classify($error, self::RECURRING);

            $this->assertSame('link', $result['kind'], $code);
            $this->assertSame(ErrorCatalog::message($error), $result['message'], $code);
            $this->assertSame($outcome, $result['outcome'] ?? null, $code);
        }
    }

    #[Test]
    public function rejected_plaid_keys_are_the_keys_kind_for_recurring_streams(): void
    {
        foreach ([$this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), $this->plaid('INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT', 400)] as $error) {
            $result = OnDemandCatalog::classify($error, self::RECURRING);

            $this->assertSame('keys', $result['kind'], $error->errorCode);
            $this->assertSame(self::RECURRING_KEYS, $result['message'], $error->errorCode);
        }
    }

    #[Test]
    public function every_rate_limit_is_temporary_for_recurring_streams_with_the_slow_down_sentence(): void
    {
        foreach ($this->rateLimitErrors() as $label => $error) {
            $result = OnDemandCatalog::classify($error, self::RECURRING);

            $this->assertSame('temporary', $result['kind'], $label);
            $this->assertSame(self::RECURRING_SLOW_DOWN, $result['message'], $label);
        }
    }

    #[Test]
    public function the_institution_codes_are_temporary_for_recurring_streams_with_the_institution_sentence(): void
    {
        foreach (['INSTITUTION_DOWN', 'INSTITUTION_NOT_RESPONDING', 'INSTITUTION_NOT_AVAILABLE', 'INSTITUTION_NO_LONGER_SUPPORTED'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('INSTITUTION_ERROR', $code), self::RECURRING);

            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame(self::RECURRING_INSTITUTION_DOWN, $result['message'], $code);
        }
    }

    #[Test]
    public function no_answer_a_server_failure_and_maintenance_are_temporary_for_recurring_streams_with_the_could_not_reach_sentence(): void
    {
        $cases = [
            'network'               => $this->noAnswer(),
            'server (not Plaid json)' => $this->notPlaidJson(502),
            'INTERNAL_SERVER_ERROR' => $this->plaid('API_ERROR', 'INTERNAL_SERVER_ERROR', 500),
            'PLANNED_MAINTENANCE'   => $this->plaid('API_ERROR', 'PLANNED_MAINTENANCE', 503),
        ];

        foreach ($cases as $label => $error) {
            $result = OnDemandCatalog::classify($error, self::RECURRING);

            $this->assertSame('temporary', $result['kind'], $label);
            $this->assertSame(self::RECURRING_UNREACHABLE, $result['message'], $label);
        }
    }

    #[Test]
    public function any_other_code_is_temporary_for_recurring_streams_with_the_plain_sentence(): void
    {
        $cases = [
            'ADDITIONAL_CONSENT_REQUIRED' => $this->plaid('ITEM_ERROR', 'ADDITIONAL_CONSENT_REQUIRED'),
            'INVALID_FIELD'               => $this->plaid('INVALID_REQUEST', 'INVALID_FIELD'),
            'INVALID_ACCOUNT_ID'          => $this->plaid('INVALID_INPUT', 'INVALID_ACCOUNT_ID'),
            'unknown'                     => PlaidError::fromResponse(new Response(400, [], '{}')),
            'a code of its own'           => $this->plaid('API_ERROR', 'SOMETHING_NEW'),
        ];

        foreach ($cases as $label => $error) {
            $result = OnDemandCatalog::classify($error, self::RECURRING);

            $this->assertSame('temporary', $result['kind'], $label);
            $this->assertSame(self::RECURRING_PLAIN, $result['message'], $label);
        }
    }

    #[Test]
    public function the_two_codes_errorcatalog_calls_unavailable_are_never_a_link_kind_for_recurring_streams(): void
    {
        foreach (['PRODUCTS_NOT_SUPPORTED', 'PRODUCT_NOT_ENABLED'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', $code), self::RECURRING);

            $this->assertSame('unavailable', $result['kind'], $code);
            $this->assertContains($result['message'], [self::RECURRING_PLAN, self::RECURRING_INSTITUTION], "{$code}: the recurring sentence, never the download's");
            $this->assertArrayNotHasKey('outcome', $result, "{$code} must never touch the link");
        }
    }

    #[Test]
    public function every_recurring_sentence_is_a_distinct_constant_within_255_characters_with_no_placeholder(): void
    {
        $errors = [
            $this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'),
            $this->plaid('INVALID_INPUT', 'INVALID_PRODUCT'),
            $this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'),
            $this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401),
            $this->plaid('RATE_LIMIT_EXCEEDED', 'TRANSACTIONS_LIMIT', 429),
            $this->plaid('INSTITUTION_ERROR', 'INSTITUTION_DOWN'),
            $this->noAnswer(),
            $this->plaid('INVALID_REQUEST', 'INVALID_FIELD'),
        ];

        $sentences = [];
        foreach ($errors as $error) {
            $message = OnDemandCatalog::classify($error, self::RECURRING)['message'];

            $this->assertIsString($message);
            $this->assertNotSame('', $message);
            $this->assertLessThanOrEqual(255, mb_strlen($message), $message);
            $this->assertStringNotContainsString('{', $message, 'no placeholder of any kind');
            $this->assertSame($message, OnDemandCatalog::classify($error, self::RECURRING)['message'], 'a constant: the same answer every time');
            $sentences[$message] = true;
        }
        $this->assertCount(8, $sentences, 'eight different situations, eight different sentences');
    }

    // ---- The fourth action, liabilities ----

    private const LIABILITIES = 'liabilities';

    private const LIABILITY_CONSENT = 'This link has not granted liability details. Use Add liability details to grant them.';
    private const LIABILITY_PLAN = 'Your Plaid account does not include liability details. Ask Plaid to enable it.';
    private const LIABILITY_INSTITUTION = 'This institution does not offer liability details.';
    private const LIABILITY_KEYS = 'Plaid did not accept your Plaid keys, so liability details could not be updated. Check your keys in Plaid settings.';
    private const LIABILITY_SLOW_DOWN = 'Plaid asked Clarion to slow down, so liability details could not be updated. Clarion will try again later.';
    private const LIABILITY_INSTITUTION_DOWN = 'Your institution did not respond, so liability details could not be updated. Clarion will try again later.';
    private const LIABILITY_UNREACHABLE = 'Clarion could not reach Plaid, so liability details could not be updated. Clarion will try again later.';
    private const LIABILITY_PLAIN = 'Liability details could not be updated. Clarion will try again later.';

    #[Test]
    public function l0_no_liability_accounts_is_the_no_accounts_kind_with_no_sentence(): void
    {
        $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'NO_LIABILITY_ACCOUNTS'), self::LIABILITIES);

        $this->assertSame('no_accounts', $result['kind']);
        $this->assertSame(OnDemandCatalog::KIND_NO_ACCOUNTS, $result['kind']);
        if (array_key_exists('message', $result)) {
            $this->assertNull($result['message'], 'nothing to say');
        }
    }

    #[Test]
    public function l1_additional_consent_required_is_unavailable_for_the_consent_reason_with_the_consent_sentence(): void
    {
        $result = OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), self::LIABILITIES);

        $this->assertSame('unavailable', $result['kind']);
        $this->assertSame('consent', $result['reason']);
        $this->assertSame(OnDemandCatalog::REASON_CONSENT, $result['reason']);
        $this->assertSame(self::LIABILITY_CONSENT, $result['message']);
        $this->assertSame(self::LIABILITY_CONSENT, OnDemandCatalog::CONSENT_MESSAGES[self::LIABILITIES]);
    }

    #[Test]
    public function the_two_plan_codes_are_unavailable_for_the_plan_and_the_unsupported_product_for_the_institution(): void
    {
        foreach (['INVALID_PRODUCT' => 'INVALID_INPUT', 'PRODUCT_NOT_ENABLED' => 'ITEM_ERROR'] as $code => $type) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), self::LIABILITIES);

            $this->assertSame('unavailable', $result['kind'], $code);
            $this->assertSame('plan', $result['reason'], $code);
            $this->assertSame(self::LIABILITY_PLAN, $result['message'], $code);
        }

        $institution = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), self::LIABILITIES);
        $this->assertSame('unavailable', $institution['kind']);
        $this->assertSame('institution', $institution['reason']);
        $this->assertSame(self::LIABILITY_INSTITUTION, $institution['message']);
    }

    #[Test]
    public function a_link_level_error_is_a_link_kind_with_the_downloads_sentence_for_liabilities(): void
    {
        foreach ([
            ['ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'],
            ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN'],
            ['ITEM_ERROR', 'ITEM_NOT_FOUND'],
        ] as [$type, $code]) {
            $error = $this->plaid($type, $code);
            $result = OnDemandCatalog::classify($error, self::LIABILITIES);

            $this->assertSame('link', $result['kind'], $code);
            $this->assertSame(ErrorCatalog::message($error), $result['message'], $code);
            $this->assertSame(ErrorCatalog::outcome($error), $result['outcome'], $code);
        }
    }

    #[Test]
    public function rejected_plaid_keys_are_the_keys_kind_for_liabilities(): void
    {
        foreach ([['INVALID_INPUT', 'INVALID_API_KEYS'], ['INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code, 401), self::LIABILITIES);

            $this->assertSame('keys', $result['kind'], $code);
            $this->assertSame(self::LIABILITY_KEYS, $result['message'], $code);
        }
    }

    #[Test]
    public function every_other_failure_is_temporary_with_its_own_liability_sentence(): void
    {
        foreach (['TRANSACTIONS_LIMIT', 'ACCOUNTS_LIMIT', 'RATE_LIMIT'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('RATE_LIMIT_EXCEEDED', $code, 429), self::LIABILITIES);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame(self::LIABILITY_SLOW_DOWN, $result['message'], $code);
        }

        foreach (['INSTITUTION_DOWN', 'INSTITUTION_NOT_RESPONDING', 'INSTITUTION_NOT_AVAILABLE', 'INSTITUTION_NO_LONGER_SUPPORTED'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('INSTITUTION_ERROR', $code), self::LIABILITIES);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame(self::LIABILITY_INSTITUTION_DOWN, $result['message'], $code);
        }

        foreach ([
            $this->noAnswer(),
            $this->notPlaidJson(500),
            $this->plaid('API_ERROR', 'INTERNAL_SERVER_ERROR', 500),
            $this->plaid('API_ERROR', 'PLANNED_MAINTENANCE', 503),
        ] as $error) {
            $result = OnDemandCatalog::classify($error, self::LIABILITIES);
            $this->assertSame('temporary', $result['kind'], (string) $error->errorCode);
            $this->assertSame(self::LIABILITY_UNREACHABLE, $result['message'], (string) $error->errorCode);
        }

        foreach ([
            ['ITEM_ERROR', 'PRODUCT_NOT_READY'],
            ['INVALID_INPUT', 'INVALID_ACCOUNT_ID'],
            ['INVALID_REQUEST', 'INVALID_FIELD'],
            ['SOMETHING_NEW', 'NEVER_SEEN_BEFORE'],
        ] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), self::LIABILITIES);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame(self::LIABILITY_PLAIN, $result['message'], $code);
        }
    }

    #[Test]
    public function the_two_unavailable_codes_are_never_a_link_kind_for_liabilities(): void
    {
        foreach (['PRODUCTS_NOT_SUPPORTED', 'PRODUCT_NOT_ENABLED'] as $code) {
            $this->assertNotSame('link', OnDemandCatalog::classify($this->plaid('ITEM_ERROR', $code), self::LIABILITIES)['kind'], $code);
        }
    }

    #[Test]
    public function the_liability_only_rules_change_nothing_for_the_other_three_actions(): void
    {
        foreach ([self::FETCH, self::BALANCE, self::RECURRING] as $action) {
            foreach (['NO_LIABILITY_ACCOUNTS', 'ADDITIONAL_CONSENT_REQUIRED'] as $code) {
                $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', $code), $action);

                $this->assertNotSame('no_accounts', $result['kind'], "{$code} for {$action}");
                $this->assertArrayNotHasKey('reason', $result, "{$code} for {$action}: no consent reason");
                $this->assertSame('temporary', $result['kind'], "{$code} for {$action} classifies as any unknown code does");
            }
        }
    }

    #[Test]
    public function the_new_names_and_the_sentence_tables_exist_for_liabilities(): void
    {
        $this->assertSame('liabilities', OnDemandCatalog::ACTION_LIABILITIES);
        $this->assertSame('no_accounts', OnDemandCatalog::KIND_NO_ACCOUNTS);
        $this->assertSame('consent', OnDemandCatalog::REASON_CONSENT);

        $class = new ReflectionClass(OnDemandCatalog::class);
        foreach (['PLAN_MESSAGES', 'INSTITUTION_UNSUPPORTED_MESSAGES', 'KEYS_MESSAGES', 'RATE_LIMIT_MESSAGES', 'INSTITUTION_MESSAGES', 'UNREACHABLE_MESSAGES', 'PLAIN_MESSAGES'] as $table) {
            $entries = $class->getConstant($table);
            $this->assertIsArray($entries, $table);
            $this->assertArrayHasKey('liabilities', $entries, "{$table} has a liabilities entry");
            $this->assertIsString($entries['liabilities']);
            $this->assertLessThanOrEqual(255, mb_strlen($entries['liabilities']), $table);
        }

        $consent = $class->getConstant('CONSENT_MESSAGES');
        $this->assertIsArray($consent);
        $this->assertSame([self::LIABILITIES => self::LIABILITY_CONSENT, 'investments' => 'This link has not granted investment details. Use Add investment details to grant them.', 'statements' => 'This link has not granted statements. Use Add statements to grant them.'], $consent);
    }

    #[Test]
    public function every_liability_sentence_is_a_distinct_constant_within_255_characters_with_no_placeholder(): void
    {
        $errors = [
            $this->plaid('ITEM_ERROR', 'NO_LIABILITY_ACCOUNTS'),
            $this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'),
            $this->plaid('INVALID_INPUT', 'INVALID_PRODUCT'),
            $this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'),
            $this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401),
            $this->plaid('RATE_LIMIT_EXCEEDED', 'TRANSACTIONS_LIMIT', 429),
            $this->plaid('INSTITUTION_ERROR', 'INSTITUTION_DOWN'),
            $this->noAnswer(),
            $this->plaid('INVALID_REQUEST', 'INVALID_FIELD'),
        ];

        $sentences = [];
        foreach ($errors as $error) {
            $result = OnDemandCatalog::classify($error, self::LIABILITIES);
            if (!array_key_exists('message', $result) || $result['message'] === null) {
                continue;
            }
            $message = $result['message'];

            $this->assertLessThanOrEqual(255, mb_strlen($message), $message);
            $this->assertStringNotContainsString('{', $message, 'no placeholder of any kind');
            $this->assertSame($message, OnDemandCatalog::classify($error, self::LIABILITIES)['message'], 'a constant: the same answer every time');
            $sentences[$message] = true;
        }
        $this->assertCount(8, $sentences, 'eight different situations with a sentence (the nine errors minus NO_LIABILITY_ACCOUNTS), eight different sentences');
    }

    // ---- The investments actions ----

    private const INVESTMENTS = 'investments';
    private const HOLDINGS = 'investment_holdings';
    private const INVESTMENT_TRANSACTIONS = 'investment_transactions';

    private const INVESTMENT_CONSENT = 'This link has not granted investment details. Use Add investment details to grant them.';
    private const INVESTMENT_PLAN = 'Your Plaid account does not include investment details. Ask Plaid to enable it.';
    private const INVESTMENT_INSTITUTION = 'This institution does not offer investment details.';
    private const INVESTMENT_NOT_READY = "Plaid is still preparing this link's investment history. Clarion will check again later.";

    /** The words a part's sentences use. */
    private const PART_WORD = [
        self::HOLDINGS                => 'holdings',
        self::INVESTMENT_TRANSACTIONS => 'investment transactions',
        self::INVESTMENTS             => 'investment details',
    ];

    private function investmentKeys(string $action): string
    {
        return 'Plaid did not accept your Plaid keys, so '.self::PART_WORD[$action].' could not be updated. Check your keys in Plaid settings.';
    }

    private function investmentSlowDown(string $action): string
    {
        return 'Plaid asked Clarion to slow down, so '.self::PART_WORD[$action].' could not be updated. Clarion will try again later.';
    }

    private function investmentInstitutionDown(string $action): string
    {
        return 'Your institution did not respond, so '.self::PART_WORD[$action].' could not be updated. Clarion will try again later.';
    }

    private function investmentUnreachable(string $action): string
    {
        return 'Clarion could not reach Plaid, so '.self::PART_WORD[$action].' could not be updated. Clarion will try again later.';
    }

    private function investmentPlain(string $action): string
    {
        return match ($action) {
            self::HOLDINGS                => 'Holdings could not be updated. Clarion will try again later.',
            self::INVESTMENT_TRANSACTIONS => 'Investment transactions could not be updated. Clarion will try again later.',
            default                       => 'Investment details could not be updated. Clarion will try again later.',
        };
    }

    /** @return array<string, array{0: string}> */
    public static function investmentParts(): array
    {
        return [
            'the holdings part'     => [self::HOLDINGS],
            'the transactions part' => [self::INVESTMENT_TRANSACTIONS],
        ];
    }

    #[Test]
    public function the_three_investment_action_names_exist(): void
    {
        $this->assertSame('investments', OnDemandCatalog::ACTION_INVESTMENTS);
        $this->assertSame('investment_holdings', OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS);
        $this->assertSame('investment_transactions', OnDemandCatalog::ACTION_INVESTMENT_TRANSACTIONS);
    }

    #[DataProvider('investmentParts')]
    #[Test]
    public function i0_no_investment_accounts_is_the_no_accounts_kind_with_no_sentence(string $action): void
    {
        $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'NO_INVESTMENT_ACCOUNTS'), $action);

        $this->assertSame('no_accounts', $result['kind']);
        $this->assertArrayNotHasKey('message', $result, 'there is nothing to say');
        $this->assertArrayNotHasKey('reason', $result);
        $this->assertArrayNotHasKey('outcome', $result, 'never a link change');
    }

    #[DataProvider('investmentParts')]
    #[Test]
    public function i1_additional_consent_required_is_unavailable_for_consent_with_the_consent_sentence(string $action): void
    {
        $result = OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), $action);

        $this->assertSame('unavailable', $result['kind']);
        $this->assertSame('consent', $result['reason']);
        $this->assertSame(self::INVESTMENT_CONSENT, $result['message']);
        $this->assertSame(self::INVESTMENT_CONSENT, OnDemandCatalog::CONSENT_MESSAGES[self::INVESTMENTS]);
    }

    #[DataProvider('investmentParts')]
    #[Test]
    public function i2_product_not_ready_is_the_not_ready_kind_with_its_sentence_and_no_memo_reason(string $action): void
    {
        $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), $action);

        $this->assertSame('not_ready', $result['kind']);
        $this->assertSame(self::INVESTMENT_NOT_READY, $result['message']);
        $this->assertArrayNotHasKey('reason', $result);
        $this->assertArrayNotHasKey('outcome', $result);
    }

    #[DataProvider('investmentParts')]
    #[Test]
    public function a_missing_plaid_product_or_an_unsupporting_institution_is_unavailable_and_never_a_link_change(string $action): void
    {
        foreach ([['INVALID_INPUT', 'INVALID_PRODUCT'], ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), $action);
            $this->assertSame('unavailable', $result['kind'], $code);
            $this->assertSame('plan', $result['reason'], $code);
            $this->assertSame(self::INVESTMENT_PLAN, $result['message'], $code);
            $this->assertArrayNotHasKey('outcome', $result, $code);
        }

        $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), $action);
        $this->assertSame('unavailable', $result['kind']);
        $this->assertSame('institution', $result['reason']);
        $this->assertSame(self::INVESTMENT_INSTITUTION, $result['message']);
        $this->assertArrayNotHasKey('outcome', $result);
    }

    #[DataProvider('investmentParts')]
    #[Test]
    public function a_link_error_is_the_link_kind_with_the_catalogue_sentence(string $action): void
    {
        foreach (['ITEM_LOGIN_REQUIRED', 'INVALID_ACCESS_TOKEN', 'ITEM_NOT_FOUND'] as $code) {
            $error = $this->plaid('ITEM_ERROR', $code);
            $result = OnDemandCatalog::classify($error, $action);

            $this->assertSame('link', $result['kind'], $code);
            $this->assertSame(ErrorCatalog::message($error), $result['message'], $code);
            $this->assertContains($result['outcome'], [ErrorCatalog::OUTCOME_ATTENTION, ErrorCatalog::OUTCOME_DISCONNECT], $code);
        }
    }

    #[DataProvider('investmentParts')]
    #[Test]
    public function keys_rate_limits_institution_failures_and_everything_else_are_the_parts_own_sentences(string $action): void
    {
        foreach ([['INVALID_INPUT', 'INVALID_API_KEYS', 401], ['INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT', 400]] as [$type, $code, $status]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code, $status), $action);
            $this->assertSame('keys', $result['kind'], $code);
            $this->assertSame($this->investmentKeys($action), $result['message'], $code);
        }

        foreach (['INVESTMENTS_LIMIT', 'INVESTMENTS_HOLDINGS_GET_LIMIT', 'TRANSACTIONS_LIMIT'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('RATE_LIMIT_EXCEEDED', $code, 429), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->investmentSlowDown($action), $result['message'], $code);
        }

        foreach (['INSTITUTION_DOWN', 'INSTITUTION_NOT_RESPONDING', 'INSTITUTION_NOT_AVAILABLE', 'INSTITUTION_NO_LONGER_SUPPORTED'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('INSTITUTION_ERROR', $code), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->investmentInstitutionDown($action), $result['message'], $code);
        }

        foreach ([['API_ERROR', 'INTERNAL_SERVER_ERROR', 500], ['API_ERROR', 'PLANNED_MAINTENANCE', 503]] as [$type, $code, $status]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code, $status), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->investmentUnreachable($action), $result['message'], $code);
        }
        $this->assertSame($this->investmentUnreachable($action), OnDemandCatalog::classify($this->noAnswer(), $action)['message'], 'no answer at all');
        $this->assertSame($this->investmentUnreachable($action), OnDemandCatalog::classify($this->notPlaidJson(502), $action)['message'], 'a page that is not Plaid JSON');

        foreach ([['INVALID_REQUEST', 'INVALID_ACCOUNT_ID'], ['INVALID_REQUEST', 'INVALID_FIELD'], ['INVALID_REQUEST', 'SOMETHING_UNKNOWN']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->investmentPlain($action), $result['message'], $code);
        }
    }

    #[Test]
    public function rate_limit_codes_are_unchanged_and_the_investment_limits_are_matched_by_error_type(): void
    {
        $codes = (new ReflectionClass(OnDemandCatalog::class))->getConstant('RATE_LIMIT_CODES');

        $this->assertIsArray($codes);
        $this->assertNotContains('INVESTMENTS_LIMIT', $codes, 'matched by error_type, not added to the code list');
        $this->assertNotContains('INVESTMENTS_HOLDINGS_GET_LIMIT', $codes);
        $this->assertContains('TRANSACTIONS_LIMIT', $codes, 'the earlier codes are kept');
    }

    #[Test]
    public function the_product_action_classifies_every_failure_kind_without_an_error_exception(): void
    {
        $cases = [
            'plan'          => [$this->plaid('INVALID_INPUT', 'INVALID_PRODUCT'), 'unavailable', 'plan', self::INVESTMENT_PLAN],
            'institution'   => [$this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), 'unavailable', 'institution', self::INVESTMENT_INSTITUTION],
            'keys'          => [$this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), 'keys', null, $this->investmentKeys(self::INVESTMENTS)],
            'rate limit'    => [$this->plaid('RATE_LIMIT_EXCEEDED', 'RATE_LIMIT_EXCEEDED', 429), 'temporary', null, $this->investmentSlowDown(self::INVESTMENTS)],
            'institution down' => [$this->plaid('INSTITUTION_ERROR', 'INSTITUTION_DOWN'), 'temporary', null, $this->investmentInstitutionDown(self::INVESTMENTS)],
            'server error'  => [$this->plaid('API_ERROR', 'INTERNAL_SERVER_ERROR', 500), 'temporary', null, $this->investmentUnreachable(self::INVESTMENTS)],
            'no answer'     => [$this->noAnswer(), 'temporary', null, $this->investmentUnreachable(self::INVESTMENTS)],
            'invalid field' => [$this->plaid('INVALID_REQUEST', 'INVALID_FIELD'), 'temporary', null, $this->investmentPlain(self::INVESTMENTS)],
            'not ready'     => [$this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), 'temporary', null, $this->investmentPlain(self::INVESTMENTS)],
        ];

        foreach ($cases as $label => [$error, $kind, $reason, $message]) {
            $result = OnDemandCatalog::classify($error, self::INVESTMENTS);

            $this->assertSame($kind, $result['kind'], $label);
            $this->assertSame($message, $result['message'], $label);
            if ($reason !== null) {
                $this->assertSame($reason, $result['reason'], $label);
            } else {
                $this->assertArrayNotHasKey('reason', $result, $label);
            }
        }
    }

    #[Test]
    public function the_product_action_has_no_i0_to_i2_rows(): void
    {
        $consent = OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), self::INVESTMENTS);
        $this->assertNotSame('unavailable', $consent['kind'], 'I1 is for the part actions only');
        $this->assertArrayNotHasKey('reason', $consent);

        $this->assertNotSame('not_ready', OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::INVESTMENTS)['kind'], 'not_ready is for the part actions only');
        $this->assertNotSame('no_accounts', OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'NO_INVESTMENT_ACCOUNTS'), self::INVESTMENTS)['kind']);
    }

    #[Test]
    public function every_per_action_table_has_an_entry_for_the_product_and_both_parts(): void
    {
        $class = new ReflectionClass(OnDemandCatalog::class);

        foreach (['PLAN_MESSAGES', 'INSTITUTION_UNSUPPORTED_MESSAGES', 'KEYS_MESSAGES', 'RATE_LIMIT_MESSAGES', 'INSTITUTION_MESSAGES', 'UNREACHABLE_MESSAGES', 'PLAIN_MESSAGES'] as $table) {
            $entries = $class->getConstant($table);
            $this->assertIsArray($entries, $table);
            foreach ([self::INVESTMENTS, self::HOLDINGS, self::INVESTMENT_TRANSACTIONS] as $action) {
                $this->assertArrayHasKey($action, $entries, "{$table} has an entry for {$action}");
                $this->assertIsString($entries[$action]);
                $this->assertNotSame('', $entries[$action]);
                $this->assertLessThanOrEqual(255, mb_strlen($entries[$action]), "{$table} {$action}");
                $this->assertStringNotContainsString('{', $entries[$action], "{$table} {$action}: no placeholder");
            }
        }
        $this->assertArrayHasKey(self::INVESTMENTS, $class->getConstant('CONSENT_MESSAGES'));

        $notReady = $class->getConstant('NOT_READY_MESSAGES');
        $this->assertIsArray($notReady);
        foreach ([self::HOLDINGS, self::INVESTMENT_TRANSACTIONS] as $action) {
            $this->assertSame(self::INVESTMENT_NOT_READY, $notReady[$action], $action);
        }
    }

    #[Test]
    public function the_sentences_are_exactly_the_agreed_text_for_the_product_and_each_part(): void
    {
        $class = new ReflectionClass(OnDemandCatalog::class);

        foreach ([self::INVESTMENTS, self::HOLDINGS, self::INVESTMENT_TRANSACTIONS] as $action) {
            $this->assertSame(self::INVESTMENT_PLAN, $class->getConstant('PLAN_MESSAGES')[$action], "plan {$action}");
            $this->assertSame(self::INVESTMENT_INSTITUTION, $class->getConstant('INSTITUTION_UNSUPPORTED_MESSAGES')[$action], "unsupported {$action}");
            $this->assertSame($this->investmentKeys($action), $class->getConstant('KEYS_MESSAGES')[$action], "keys {$action}");
            $this->assertSame($this->investmentSlowDown($action), $class->getConstant('RATE_LIMIT_MESSAGES')[$action], "rate {$action}");
            $this->assertSame($this->investmentInstitutionDown($action), $class->getConstant('INSTITUTION_MESSAGES')[$action], "institution {$action}");
            $this->assertSame($this->investmentUnreachable($action), $class->getConstant('UNREACHABLE_MESSAGES')[$action], "unreachable {$action}");
            $this->assertSame($this->investmentPlain($action), $class->getConstant('PLAIN_MESSAGES')[$action], "plain {$action}");
        }
    }

    #[Test]
    public function product_of_maps_both_parts_to_the_product_and_every_other_action_to_itself(): void
    {
        $this->assertSame('investments', OnDemandCatalog::productOf(self::HOLDINGS));
        $this->assertSame('investments', OnDemandCatalog::productOf(self::INVESTMENT_TRANSACTIONS));
        $this->assertSame('investments', OnDemandCatalog::productOf(self::INVESTMENTS));
        foreach ([self::FETCH, self::BALANCE, self::RECURRING, self::LIABILITIES] as $action) {
            $this->assertSame($action, OnDemandCatalog::productOf($action));
        }
    }

    #[Test]
    public function the_other_four_actions_classify_every_investment_code_exactly_as_before(): void
    {
        // The earlier tests pin each action's own rows; here only what the investment rows must not touch.
        $this->assertSame('temporary', OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::LIABILITIES)['kind'], 'liabilities: rule 8');
        $this->assertSame($this->plain(self::FETCH), OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::FETCH)['message']);
        $this->assertSame($this->plain(self::BALANCE), OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::BALANCE)['message']);
        $this->assertSame('not_ready', OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::RECURRING)['kind'], 'recurring keeps its own not_ready');

        foreach ([self::LIABILITIES, self::FETCH, self::BALANCE, self::RECURRING] as $action) {
            $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'NO_INVESTMENT_ACCOUNTS'), $action);
            $this->assertNotSame('no_accounts', $result['kind'], "NO_INVESTMENT_ACCOUNTS for {$action}");
            $this->assertSame('temporary', $result['kind'], "NO_INVESTMENT_ACCOUNTS for {$action} is any unknown code");

            $consent = OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), $action);
            if ($action !== self::LIABILITIES) {
                $this->assertArrayNotHasKey('reason', $consent, "ADDITIONAL_CONSENT_REQUIRED for {$action}");
            } else {
                $this->assertSame(self::LIABILITY_CONSENT, $consent['message'], 'liabilities keeps its own consent sentence');
            }
        }

        foreach (['NO_LIABILITY_ACCOUNTS'] as $code) {
            foreach ([self::HOLDINGS, self::INVESTMENT_TRANSACTIONS, self::INVESTMENTS] as $action) {
                $this->assertNotSame('no_accounts', OnDemandCatalog::classify($this->plaid('ITEM_ERROR', $code), $action)['kind'], "{$code} for {$action}");
            }
        }
    }

    #[Test]
    public function an_unavailable_code_is_never_a_link_kind_for_an_investment_action(): void
    {
        $unavailable = (new ReflectionClass(ErrorCatalog::class))->getConstant('UNAVAILABLE');
        $this->assertNotEmpty($unavailable, 'premise: ErrorCatalog lists its unavailable codes');

        foreach ([self::HOLDINGS, self::INVESTMENT_TRANSACTIONS, self::INVESTMENTS] as $action) {
            foreach ($unavailable as $code) {
                $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', $code), $action);
                $this->assertNotSame('link', $result['kind'], "{$code} for {$action}");
                $this->assertSame('unavailable', $result['kind'], "{$code} for {$action}");
            }
        }
    }

    #[Test]
    public function every_investment_sentence_is_a_constant_within_255_characters_with_no_placeholder(): void
    {
        $errors = [
            $this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'),
            $this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'),
            $this->plaid('INVALID_INPUT', 'INVALID_PRODUCT'),
            $this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'),
            $this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401),
            $this->plaid('RATE_LIMIT_EXCEEDED', 'INVESTMENTS_LIMIT', 429),
            $this->plaid('INSTITUTION_ERROR', 'INSTITUTION_DOWN'),
            $this->noAnswer(),
            $this->plaid('INVALID_REQUEST', 'INVALID_FIELD'),
        ];

        foreach ([self::HOLDINGS, self::INVESTMENT_TRANSACTIONS, self::INVESTMENTS] as $action) {
            $sentences = [];
            foreach ($errors as $error) {
                $result = OnDemandCatalog::classify($error, $action);
                $this->assertArrayHasKey('message', $result);
                $message = $result['message'];

                $this->assertLessThanOrEqual(255, mb_strlen($message), $message);
                $this->assertStringNotContainsString('{', $message);
                $this->assertSame($message, OnDemandCatalog::classify($error, $action)['message'], 'a constant: the same answer every time');
                $this->assertStringNotContainsString('a display message', $message, 'nothing of what Plaid said');
                $sentences[$message] = true;
            }
            $this->assertGreaterThanOrEqual(7, count($sentences), "{$action}: distinct situations have distinct sentences");
        }
    }

    // ---- The statements actions ----

    private const STATEMENTS = 'statements';
    private const STATEMENTS_LIST = 'statements_list';
    private const STATEMENTS_REFRESH = 'statements_refresh';
    private const STATEMENT_DOWNLOAD = 'statement_download';

    private const STATEMENT_CONSENT = 'This link has not granted statements. Use Add statements to grant them.';
    private const STATEMENT_PLAN = 'Your Plaid account does not include statements. Ask Plaid to enable it.';
    private const STATEMENT_INSTITUTION = 'This institution does not offer statements through Plaid.';
    private const STATEMENT_NOT_READY = "Plaid is still collecting this link's statements. Clarion will check again later.";

    /** The sentence family each statements action uses: the download part speaks of "a statement", the others of "statements". */
    private function statementKeys(string $action): string
    {
        return $action === self::STATEMENT_DOWNLOAD
            ? 'Plaid did not accept your Plaid keys, so a statement could not be downloaded. Check your keys in Plaid settings.'
            : 'Plaid did not accept your Plaid keys, so statements could not be updated. Check your keys in Plaid settings.';
    }

    private function statementSlowDown(string $action): string
    {
        return $action === self::STATEMENT_DOWNLOAD
            ? 'Plaid asked Clarion to slow down, so a statement could not be downloaded yet. Clarion will try again later.'
            : 'Plaid asked Clarion to slow down, so statements could not be updated. Clarion will try again later.';
    }

    private function statementInstitutionDown(string $action): string
    {
        return $action === self::STATEMENT_DOWNLOAD
            ? 'Your institution did not respond, so a statement could not be downloaded yet. Clarion will try again later.'
            : 'Your institution did not respond, so statements could not be updated. Clarion will try again later.';
    }

    private function statementUnreachable(string $action): string
    {
        return $action === self::STATEMENT_DOWNLOAD
            ? 'Clarion could not reach Plaid, so a statement could not be downloaded yet. Clarion will try again later.'
            : 'Clarion could not reach Plaid, so statements could not be updated. Clarion will try again later.';
    }

    private function statementPlain(string $action): string
    {
        return $action === self::STATEMENT_DOWNLOAD
            ? 'This statement will be downloaded again later.'
            : 'Statements could not be updated. Clarion will try again later.';
    }

    /** @return array<string, array{0: string}> */
    public static function statementParts(): array
    {
        return [
            'the list part'     => [self::STATEMENTS_LIST],
            'the download part' => [self::STATEMENT_DOWNLOAD],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function statementActions(): array
    {
        return [
            'the product'       => [self::STATEMENTS],
            'the list part'     => [self::STATEMENTS_LIST],
            'the refresh part'  => [self::STATEMENTS_REFRESH],
            'the download part' => [self::STATEMENT_DOWNLOAD],
        ];
    }

    #[Test]
    public function the_four_statements_action_names_exist_and_fit_the_memo_column(): void
    {
        $this->assertSame('statements', OnDemandCatalog::ACTION_STATEMENTS);
        $this->assertSame('statements_list', OnDemandCatalog::ACTION_STATEMENTS_LIST);
        $this->assertSame('statements_refresh', OnDemandCatalog::ACTION_STATEMENTS_REFRESH);
        $this->assertSame('statement_download', OnDemandCatalog::ACTION_STATEMENT_DOWNLOAD);

        foreach ([self::STATEMENTS, self::STATEMENTS_LIST, self::STATEMENTS_REFRESH, self::STATEMENT_DOWNLOAD] as $action) {
            $this->assertLessThanOrEqual(24, strlen($action), $action);
        }
    }

    #[DataProvider('statementParts')]
    #[Test]
    public function s1_additional_consent_required_is_unavailable_for_consent_with_the_consent_sentence(string $action): void
    {
        $result = OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), $action);

        $this->assertSame('unavailable', $result['kind']);
        $this->assertSame('consent', $result['reason']);
        $this->assertSame(self::STATEMENT_CONSENT, $result['message']);
        $this->assertSame(self::STATEMENT_CONSENT, OnDemandCatalog::CONSENT_MESSAGES[self::STATEMENTS]);
    }

    #[DataProvider('statementParts')]
    #[Test]
    public function s2_product_not_ready_is_the_not_ready_kind_with_its_sentence_and_no_memo_reason(string $action): void
    {
        $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), $action);

        $this->assertSame('not_ready', $result['kind']);
        $this->assertSame(self::STATEMENT_NOT_READY, $result['message']);
        $this->assertArrayNotHasKey('reason', $result);
        $this->assertArrayNotHasKey('outcome', $result);
    }

    #[DataProvider('statementParts')]
    #[Test]
    public function a_missing_plaid_product_or_an_unsupporting_institution_is_unavailable_for_the_list_and_download_and_never_a_link_change(string $action): void
    {
        foreach ([['INVALID_INPUT', 'INVALID_PRODUCT'], ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), $action);
            $this->assertSame('unavailable', $result['kind'], $code);
            $this->assertSame('plan', $result['reason'], $code);
            $this->assertSame(self::STATEMENT_PLAN, $result['message'], $code);
            $this->assertArrayNotHasKey('outcome', $result, $code);
        }

        $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), $action);
        $this->assertSame('unavailable', $result['kind']);
        $this->assertSame('institution', $result['reason']);
        $this->assertSame(self::STATEMENT_INSTITUTION, $result['message']);
        $this->assertArrayNotHasKey('outcome', $result);
    }

    #[Test]
    public function the_refresh_part_marks_the_plan_and_institution_codes_unavailable_and_never_a_link_change(): void
    {
        foreach ([['INVALID_INPUT', 'INVALID_PRODUCT'], ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED'], ['ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), self::STATEMENTS_REFRESH);

            $this->assertSame('unavailable', $result['kind'], $code);
            $this->assertArrayNotHasKey('outcome', $result, "{$code}: never a link change");
        }
    }

    #[DataProvider('statementActions')]
    #[Test]
    public function a_link_error_is_the_link_kind_with_the_catalogue_sentence_for_every_statements_action(string $action): void
    {
        foreach (['ITEM_LOGIN_REQUIRED', 'INVALID_ACCESS_TOKEN', 'ITEM_NOT_FOUND'] as $code) {
            $error = $this->plaid('ITEM_ERROR', $code);
            $result = OnDemandCatalog::classify($error, $action);

            $this->assertSame('link', $result['kind'], $code);
            $this->assertSame(ErrorCatalog::message($error), $result['message'], $code);
            $this->assertContains($result['outcome'], [ErrorCatalog::OUTCOME_ATTENTION, ErrorCatalog::OUTCOME_DISCONNECT], $code);
        }
    }

    #[DataProvider('statementActions')]
    #[Test]
    public function keys_rate_limits_institution_failures_and_everything_else_are_the_actions_own_sentences(string $action): void
    {
        foreach ([['INVALID_INPUT', 'INVALID_API_KEYS', 401], ['INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT', 400]] as [$type, $code, $status]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code, $status), $action);
            $this->assertSame('keys', $result['kind'], $code);
            $this->assertSame($this->statementKeys($action), $result['message'], $code);
        }

        foreach ([['RATE_LIMIT_EXCEEDED', 'STATEMENTS_LIMIT', 429], ['RATE_LIMIT_EXCEEDED', 'RATE_LIMIT_EXCEEDED', 429], ['RATE_LIMIT_EXCEEDED', 'SOMETHING_NEW_LIMIT', 400]] as [$type, $code, $status]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code, $status), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->statementSlowDown($action), $result['message'], $code);
        }

        foreach (['INSTITUTION_DOWN', 'INSTITUTION_NOT_RESPONDING', 'INSTITUTION_NOT_AVAILABLE', 'INSTITUTION_NO_LONGER_SUPPORTED'] as $code) {
            $result = OnDemandCatalog::classify($this->plaid('INSTITUTION_ERROR', $code), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->statementInstitutionDown($action), $result['message'], $code);
        }

        foreach ([['API_ERROR', 'INTERNAL_SERVER_ERROR', 500], ['API_ERROR', 'PLANNED_MAINTENANCE', 503]] as [$type, $code, $status]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code, $status), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->statementUnreachable($action), $result['message'], $code);
        }
        $this->assertSame($this->statementUnreachable($action), OnDemandCatalog::classify($this->noAnswer(), $action)['message'], 'no answer at all');
        $this->assertSame($this->statementUnreachable($action), OnDemandCatalog::classify($this->notPlaidJson(502), $action)['message'], 'a page that is not Plaid JSON');

        foreach ([['INVALID_REQUEST', 'INVALID_ACCOUNT_ID'], ['INVALID_REQUEST', 'INVALID_FIELD'], ['INVALID_REQUEST', 'SOMETHING_UNKNOWN']] as [$type, $code]) {
            $result = OnDemandCatalog::classify($this->plaid($type, $code), $action);
            $this->assertSame('temporary', $result['kind'], $code);
            $this->assertSame($this->statementPlain($action), $result['message'], $code);
        }
    }

    #[Test]
    public function the_product_action_classifies_every_failure_kind_without_an_error_exception_and_has_no_s1_or_s2_rows(): void
    {
        $cases = [
            'plan'             => [$this->plaid('INVALID_INPUT', 'INVALID_PRODUCT'), 'unavailable', 'plan', self::STATEMENT_PLAN],
            'institution'      => [$this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), 'unavailable', 'institution', self::STATEMENT_INSTITUTION],
            'keys'             => [$this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), 'keys', null, $this->statementKeys(self::STATEMENTS)],
            'rate limit'       => [$this->plaid('RATE_LIMIT_EXCEEDED', 'RATE_LIMIT_EXCEEDED', 429), 'temporary', null, $this->statementSlowDown(self::STATEMENTS)],
            'institution down' => [$this->plaid('INSTITUTION_ERROR', 'INSTITUTION_DOWN'), 'temporary', null, $this->statementInstitutionDown(self::STATEMENTS)],
            'server error'     => [$this->plaid('API_ERROR', 'INTERNAL_SERVER_ERROR', 500), 'temporary', null, $this->statementUnreachable(self::STATEMENTS)],
            'no answer'        => [$this->noAnswer(), 'temporary', null, $this->statementUnreachable(self::STATEMENTS)],
            'invalid field'    => [$this->plaid('INVALID_REQUEST', 'INVALID_FIELD'), 'temporary', null, $this->statementPlain(self::STATEMENTS)],
            'not ready'        => [$this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), 'temporary', null, $this->statementPlain(self::STATEMENTS)],
            'consent required' => [$this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), 'temporary', null, $this->statementPlain(self::STATEMENTS)],
        ];

        foreach ($cases as $label => [$error, $kind, $reason, $message]) {
            $result = OnDemandCatalog::classify($error, self::STATEMENTS);

            $this->assertSame($kind, $result['kind'], $label);
            $this->assertSame($message, $result['message'], $label);
            if ($reason !== null) {
                $this->assertSame($reason, $result['reason'], $label);
            } else {
                $this->assertArrayNotHasKey('reason', $result, $label);
            }
        }
    }

    #[Test]
    public function every_per_action_table_has_an_entry_for_all_four_statements_actions_and_the_not_ready_table_for_the_list_and_download_parts(): void
    {
        $class = new ReflectionClass(OnDemandCatalog::class);

        foreach (['PLAN_MESSAGES', 'INSTITUTION_UNSUPPORTED_MESSAGES', 'KEYS_MESSAGES', 'RATE_LIMIT_MESSAGES', 'INSTITUTION_MESSAGES', 'UNREACHABLE_MESSAGES', 'PLAIN_MESSAGES'] as $table) {
            $entries = $class->getConstant($table);
            $this->assertIsArray($entries, $table);
            foreach ([self::STATEMENTS, self::STATEMENTS_LIST, self::STATEMENTS_REFRESH, self::STATEMENT_DOWNLOAD] as $action) {
                $this->assertArrayHasKey($action, $entries, "{$table} has an entry for {$action}");
                $this->assertIsString($entries[$action]);
                $this->assertNotSame('', $entries[$action]);
                $this->assertLessThanOrEqual(255, mb_strlen($entries[$action]), "{$table} {$action}");
                $this->assertStringNotContainsString('{', $entries[$action], "{$table} {$action}: no placeholder");
            }
        }
        $this->assertArrayHasKey(self::STATEMENTS, $class->getConstant('CONSENT_MESSAGES'));

        $notReady = $class->getConstant('NOT_READY_MESSAGES');
        $this->assertIsArray($notReady);
        foreach ([self::STATEMENTS_LIST, self::STATEMENT_DOWNLOAD] as $action) {
            $this->assertArrayHasKey($action, $notReady, $action);
            $this->assertSame(self::STATEMENT_NOT_READY, $notReady[$action], $action);
        }
    }

    #[Test]
    public function the_statements_sentences_are_exactly_the_agreed_text_for_the_product_and_each_part(): void
    {
        $class = new ReflectionClass(OnDemandCatalog::class);

        foreach ([self::STATEMENTS, self::STATEMENTS_LIST, self::STATEMENTS_REFRESH, self::STATEMENT_DOWNLOAD] as $action) {
            $this->assertSame(self::STATEMENT_PLAN, $class->getConstant('PLAN_MESSAGES')[$action], "plan {$action}");
            $this->assertSame(self::STATEMENT_INSTITUTION, $class->getConstant('INSTITUTION_UNSUPPORTED_MESSAGES')[$action], "unsupported {$action}");
            $this->assertSame($this->statementKeys($action), $class->getConstant('KEYS_MESSAGES')[$action], "keys {$action}");
            $this->assertSame($this->statementSlowDown($action), $class->getConstant('RATE_LIMIT_MESSAGES')[$action], "rate {$action}");
            $this->assertSame($this->statementInstitutionDown($action), $class->getConstant('INSTITUTION_MESSAGES')[$action], "institution {$action}");
            $this->assertSame($this->statementUnreachable($action), $class->getConstant('UNREACHABLE_MESSAGES')[$action], "unreachable {$action}");
            $this->assertSame($this->statementPlain($action), $class->getConstant('PLAIN_MESSAGES')[$action], "plain {$action}");
        }
    }

    #[Test]
    public function product_of_maps_the_three_statements_parts_to_the_product_and_every_other_action_to_itself(): void
    {
        foreach ([self::STATEMENTS_LIST, self::STATEMENTS_REFRESH, self::STATEMENT_DOWNLOAD, self::STATEMENTS] as $action) {
            $this->assertSame('statements', OnDemandCatalog::productOf($action), $action);
        }
        foreach ([self::FETCH, self::BALANCE, self::RECURRING, self::LIABILITIES, self::INVESTMENTS, self::HOLDINGS, self::INVESTMENT_TRANSACTIONS] as $action) {
            $this->assertSame($action === self::HOLDINGS || $action === self::INVESTMENT_TRANSACTIONS ? 'investments' : $action, OnDemandCatalog::productOf($action), $action);
        }
    }

    #[Test]
    public function the_product_memo_hours_for_statements_are_read_from_config(): void
    {
        $this->assertSame(24, OnDemandCatalog::productMemoHours('statements', 'plan'));
        $this->assertSame(24, OnDemandCatalog::productMemoHours('statements', 'consent'));
        $this->assertSame(168, OnDemandCatalog::productMemoHours('statements', 'institution'));

        config(['plaid-integration.statements_plan_unavailable_hours' => 30, 'plaid-integration.statements_institution_unavailable_days' => 9]);
        $this->assertSame(30, OnDemandCatalog::productMemoHours('statements', 'plan'));
        $this->assertSame(30, OnDemandCatalog::productMemoHours('statements', 'consent'));
        $this->assertSame(216, OnDemandCatalog::productMemoHours('statements', 'institution'));
    }

    #[Test]
    public function the_other_actions_classify_every_statements_code_exactly_as_before(): void
    {
        foreach ([self::FETCH, self::BALANCE, self::RECURRING, self::LIABILITIES, self::INVESTMENTS, self::HOLDINGS, self::INVESTMENT_TRANSACTIONS] as $action) {
            $result = OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'STATEMENTS_FAKE_CODE'), $action);
            $this->assertSame('temporary', $result['kind'], "an unknown code for {$action}");
        }

        $this->assertSame($this->plain(self::FETCH), OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::FETCH)['message'], 'fetch: rule 8');
        $this->assertSame($this->plain(self::BALANCE), OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::BALANCE)['message'], 'balance: rule 8');
        $this->assertSame('not_ready', OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::RECURRING)['kind'], 'recurring keeps its own not_ready');
        $this->assertSame(self::LIABILITY_CONSENT, OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), self::LIABILITIES)['message'], 'liabilities keeps its own consent sentence');
        $this->assertSame(self::INVESTMENT_CONSENT, OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), self::HOLDINGS)['message'], 'investments keeps its own consent sentence');
        $this->assertSame(self::INVESTMENT_NOT_READY, OnDemandCatalog::classify($this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), self::HOLDINGS)['message'], 'investments keeps its own not-ready sentence');

        foreach ([self::FETCH, self::BALANCE, self::RECURRING, self::LIABILITIES, self::INVESTMENTS] as $action) {
            $consent = OnDemandCatalog::classify($this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), $action);
            if (!in_array($action, [self::LIABILITIES], true)) {
                $this->assertArrayNotHasKey('reason', $consent, "ADDITIONAL_CONSENT_REQUIRED for {$action} gains no reason");
            }
        }
    }

    #[DataProvider('statementActions')]
    #[Test]
    public function an_unavailable_code_is_never_a_link_kind_for_a_statements_action(string $action): void
    {
        $unavailable = (new ReflectionClass(ErrorCatalog::class))->getConstant('UNAVAILABLE');
        $this->assertNotEmpty($unavailable, 'premise: ErrorCatalog lists its unavailable codes');

        foreach ($unavailable as $code) {
            $result = OnDemandCatalog::classify($this->plaid('ITEM_ERROR', $code), $action);
            $this->assertNotSame('link', $result['kind'], "{$code} for {$action}");
            $this->assertSame('unavailable', $result['kind'], "{$code} for {$action}");
        }
    }

    #[DataProvider('statementActions')]
    #[Test]
    public function every_statements_sentence_is_a_constant_within_255_characters_with_no_placeholder_and_nothing_plaid_said(string $action): void
    {
        $errors = [
            $this->plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'),
            $this->plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'),
            $this->plaid('INVALID_INPUT', 'INVALID_PRODUCT'),
            $this->plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'),
            $this->plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401),
            $this->plaid('RATE_LIMIT_EXCEEDED', 'STATEMENTS_LIMIT', 429),
            $this->plaid('INSTITUTION_ERROR', 'INSTITUTION_DOWN'),
            $this->noAnswer(),
            $this->plaid('INVALID_REQUEST', 'INVALID_FIELD'),
        ];

        $sentences = [];
        foreach ($errors as $error) {
            $result = OnDemandCatalog::classify($error, $action);
            $this->assertArrayHasKey('message', $result);
            $message = $result['message'];

            $this->assertLessThanOrEqual(255, mb_strlen($message), $message);
            $this->assertStringNotContainsString('{', $message);
            $this->assertSame($message, OnDemandCatalog::classify($error, $action)['message'], 'a constant: the same answer every time');
            $this->assertStringNotContainsString('a display message', $message, 'nothing of what Plaid said');
            $sentences[$message] = true;
        }
        $this->assertGreaterThanOrEqual(5, count($sentences), "{$action}: distinct situations have distinct sentences");
    }
}
