<?php

namespace Tests\Feature\Plaid;

use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;
use Throwable;

/**
 * T015 — every Plaid failure, produced by the real Guzzle client's real
 * failure path against a php -S stand-in (CLAUDE.md), comes out as a
 * PlaidError carrying only status, type, code, request id and a bounded
 * display message, and no secret reaches the error or the log (research R6,
 * SC-007).
 *
 * The stand-in's error_message (and its HTML 502 body) echo the request's own
 * secret and access token back, so a careless implementation that keeps
 * Plaid's error_message, the response body or Guzzle's exception text would
 * leak both sentinels. proves_the_guard_is_real checks that the echo happens.
 */
class PlaidClientFailurePathTest extends TestCase
{
    /** @return array<string, array{0: ?array, 1: ?int, 2: ?string, 3: string, 4: ?string}> */
    public static function failures(): array
    {
        return [
            'ITEM_LOGIN_REQUIRED' => [
                ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED'],
                400, 'ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'req-standin-item_login_required',
            ],
            'INVALID_ACCESS_TOKEN' => [
                ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_ACCESS_TOKEN'],
                400, 'INVALID_INPUT', 'INVALID_ACCESS_TOKEN', 'req-standin-invalid_access_token',
            ],
            '429 rate limited' => [
                ['mode' => 'rate_limited'],
                429, 'RATE_LIMIT_EXCEEDED', 'TRANSACTIONS_SYNC_LIMIT', 'req-standin-transactions_sync_limit',
            ],
            'HTML 502' => [
                ['mode' => 'html_502'],
                502, null, 'server', null,
            ],
            'timeout' => [
                ['mode' => 'sleep_past_timeout', 'seconds' => 3],
                null, null, 'network', null,
            ],
            'refused' => [
                null, // no server: a closed port
                null, null, 'network', null,
            ],
        ];
    }

    #[DataProvider('failures')]
    #[Test]
    public function each_failure_becomes_a_plaid_error_without_any_secret(
        ?array $behaviour,
        ?int $status,
        ?string $type,
        string $code,
        ?string $requestId,
    ): void {
        $user = $this->makeUser();
        $credential = $this->sentinelCredentials($user);

        $server = null;
        if ($behaviour === null) {
            PlaidStandInServer::bindRefused($this->app);
        } else {
            $server = $this->startPlaidStandIn();
            $server->script($behaviour);
            $server->bind($this->app);
        }

        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });

        $caught = null;
        try {
            $this->app->make(PlaidClientFactory::class)
                ->forCredential($credential)
                ->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null);
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(PlaidError::class, $caught, 'only a PlaidError may leave the client; got '.($caught ? get_class($caught) : 'nothing'));
        /** @var PlaidError $caught */
        $this->assertSame($status, $caught->httpStatus);
        $this->assertSame($type, $caught->errorType);
        $this->assertSame($code, $caught->errorCode);
        $this->assertSame($requestId, $caught->requestId);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $caught->displayMessage));

        if ($server !== null) {
            $this->assertCount(1, $server->requests(), 'the real client reached the stand-in once');
        }

        $surfaces = [
            '(string) $error'   => (string) $caught,
            'getMessage()'      => $caught->getMessage(),
            'json_encode'       => (string) json_encode($caught),
            'var_export'        => var_export($caught, true),
            'print_r'           => print_r($caught, true),
            'log'               => implode("\n", $logged),
        ];
        foreach ($surfaces as $where => $text) {
            $this->assertStringNotContainsString(self::SENTINEL_SECRET, $text, "{$where} leaks the secret");
            $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, $text, "{$where} leaks the access token");
            $this->assertStringNotContainsString(self::SENTINEL_CLIENT_ID, $text, "{$where} leaks the client id");
        }
    }

    #[Test]
    public function plaids_display_message_is_kept_but_cut_to_255_characters(): void
    {
        $credential = $this->sentinelCredentials($this->makeUser());
        $server = $this->startPlaidStandIn();
        $long = str_repeat('Please sign in to your bank again. ', 12); // 420 characters
        $server->script(['mode' => 'plaid_error', 'display_message' => $long]);
        $server->bind($this->app);

        try {
            $this->app->make(PlaidClientFactory::class)
                ->forCredential($credential)
                ->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null);
            $this->fail('expected a PlaidError');
        } catch (PlaidError $e) {
            $this->assertSame(mb_substr($long, 0, 255), $e->displayMessage);
        }
    }

    #[Test]
    public function proves_the_guard_is_real_the_stand_in_echoes_both_sentinels(): void
    {
        $credential = $this->sentinelCredentials($this->makeUser());
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'plaid_error']);
        $server->bind($this->app);

        try {
            $this->app->make(PlaidClientFactory::class)
                ->forCredential($credential)
                ->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null);
        } catch (Throwable) {
            // Whatever the client does, the point here is what Plaid sent back.
        }

        $requests = $server->requests();
        $this->assertCount(1, $requests, 'the client must have sent the request to the stand-in');
        $this->assertSame('sandbox.plaid.com', $requests[0]['host'], 'the client aimed at Plaid sandbox');
        $this->assertSame('/transactions/sync', $requests[0]['path']);

        $sent = json_decode((string) $server->lastResponseBody(), true);
        $this->assertStringContainsString(self::SENTINEL_SECRET, $sent['error_message']);
        $this->assertStringContainsString(self::SENTINEL_ACCESS_TOKEN, $sent['error_message']);
    }

    /** The refusal text a stand-in sends: names the fields, echoes both secrets, carries a marker word. */
    private function fieldMessage(string $names, string $before = ''): string
    {
        return $before.'zebra-marker '.$names.' rejected for '.self::SENTINEL_SECRET.' '.self::SENTINEL_ACCESS_TOKEN.' '.self::SENTINEL_CLIENT_ID;
    }

    /** Ask the real client for a link token against a stand-in answering $behaviour; return what it threw. */
    private function refusedLinkToken(array $behaviour, bool $refusedPort = false): PlaidError
    {
        $credential = $this->sentinelCredentials($this->makeUser());
        if ($refusedPort) {
            PlaidStandInServer::bindRefused($this->app);
        } else {
            $server = $this->startPlaidStandIn();
            $server->script($behaviour);
            $server->bind($this->app);
        }

        try {
            $this->app->make(PlaidClientFactory::class)
                ->forCredential($credential)
                ->createLinkToken('client-user-1', self::SENTINEL_ACCESS_TOKEN);
        } catch (PlaidError $e) {
            return $e;
        }

        $this->fail('expected a PlaidError');
    }

    /** @return array<string, array{0: array, 1: list<string>}> */
    public static function namedFieldCases(): array
    {
        $long = 'zebra-marker country_codes';

        return [
            'INVALID_FIELD country_codes'    => [['mode' => 'plaid_error', 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD', 'error_message' => $long], ['country_codes']],
            'INVALID_PRODUCT country codes'  => [['mode' => 'plaid_error', 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT', 'error_message' => 'zebra-marker the country codes are wrong'], ['country_codes']],
            'bare word country'              => [['mode' => 'plaid_error', 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD', 'error_message' => 'zebra-marker not available in this country'], []],
            'language'                       => [['mode' => 'plaid_error', 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD', 'error_message' => 'zebra-marker language is not supported'], ['language']],
            'padded past 1024 bytes'         => [['mode' => 'plaid_error_padded', 'padding_bytes' => 2048, 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD', 'error_message' => str_repeat('x', 1100).' country_codes'], []],
            'ITEM_ERROR names the field'     => [['mode' => 'plaid_error', 'error_type' => 'ITEM_ERROR', 'error_code' => 'INVALID_FIELD', 'error_message' => $long], []],
            'html 502'                       => [['mode' => 'html_502'], []],
            'rate limited'                   => [['mode' => 'rate_limited', 'error_message' => $long], []],
            '5xx JSON body'                  => [['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'error_message' => $long], []],
        ];
    }

    #[DataProvider('namedFieldCases')]
    #[Test]
    public function a_refused_link_token_names_only_the_fields_the_message_names(array $behaviour, array $expected): void
    {
        $e = $this->refusedLinkToken($behaviour);

        $this->assertSame($expected, $e->namedFields);
    }

    #[Test]
    public function a_refused_port_names_no_field(): void
    {
        $e = $this->refusedLinkToken([], refusedPort: true);

        $this->assertSame(PlaidError::CODE_NETWORK, $e->errorCode);
        $this->assertSame([], $e->namedFields);
    }

    #[Test]
    public function a_named_field_brings_nothing_else_of_the_message_into_the_error(): void
    {
        $e = $this->refusedLinkToken([
            'mode' => 'plaid_error', 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD',
            'error_message' => $this->fieldMessage('country_codes language'),
        ]);

        $this->assertSame(['country_codes', 'language'], $e->namedFields);
        $this->assertSame('req-standin-invalid_field', $e->requestId);

        $text = var_export(get_object_vars($e), true).' '.$e->getMessage().' '.(string) $e.' '.json_encode($e);
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::SENTINEL_ACCESS_TOKEN, 'zebra-marker', 'rejected for'] as $leak) {
            $this->assertStringNotContainsString($leak, $text, "'{$leak}' must not reach the error");
        }
    }
}
