<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Plaid\HealthCheckCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The words a failed health check may put on a link. Every sentence is fixed
 * text: nothing of Plaid's code or message is ever part of it. The sentences
 * below are literal copies on purpose, so a reworded catalogue fails here.
 */
class HealthCheckCatalogTest extends TestCase
{
    private const NETWORK = 'Clarion could not reach Plaid to check this connection. It will check again later.';
    private const SERVER = 'Plaid had a temporary problem when Clarion checked this connection. It will check again later.';
    private const RATE_LIMITED = 'Plaid asked Clarion to slow down while checking this connection. It will check again later.';
    private const OTHER = 'Clarion could not check this connection with Plaid. It will check again later.';

    /** @return array<string, array{0: PlaidError, 1: string}> */
    public static function errors(): array
    {
        return [
            'network'                    => [new PlaidError(errorCode: 'network'), self::NETWORK],
            'server'                     => [new PlaidError(httpStatus: 502, errorCode: 'server'), self::SERVER],
            'INTERNAL_SERVER_ERROR'      => [new PlaidError(httpStatus: 500, errorType: 'API_ERROR', errorCode: 'INTERNAL_SERVER_ERROR'), self::SERVER],
            'rate_limited'               => [new PlaidError(httpStatus: 429, errorCode: 'rate_limited'), self::RATE_LIMITED],
            'RATE_LIMIT_EXCEEDED'        => [new PlaidError(httpStatus: 429, errorType: 'RATE_LIMIT_EXCEEDED', errorCode: 'RATE_LIMIT_EXCEEDED'), self::RATE_LIMITED],
            'another RATE_LIMIT type'    => [new PlaidError(httpStatus: 429, errorType: 'RATE_LIMIT_EXCEEDED', errorCode: 'ITEM_GET_LIMIT'), self::RATE_LIMITED],
            'a RATE_LIMIT code'          => [new PlaidError(httpStatus: 429, errorType: 'RATE_LIMIT', errorCode: 'RATE_LIMIT'), self::RATE_LIMITED],
            'ITEM_LOGIN_REQUIRED'        => [new PlaidError(httpStatus: 400, errorType: 'ITEM_ERROR', errorCode: 'ITEM_LOGIN_REQUIRED'), self::OTHER],
            'INVALID_ACCESS_TOKEN'       => [new PlaidError(httpStatus: 400, errorType: 'INVALID_INPUT', errorCode: 'INVALID_ACCESS_TOKEN'), self::OTHER],
            'INVALID_API_KEYS'           => [new PlaidError(httpStatus: 401, errorType: 'INVALID_INPUT', errorCode: 'INVALID_API_KEYS'), self::OTHER],
            'unknown'                    => [new PlaidError(errorCode: 'unknown'), self::OTHER],
            'an unheard-of code'         => [new PlaidError(httpStatus: 418, errorType: 'TEAPOT', errorCode: 'BREWING_COFFEE'), self::OTHER],
        ];
    }

    #[DataProvider('errors')]
    #[Test]
    public function each_failure_maps_to_its_fixed_sentence(PlaidError $error, string $sentence): void
    {
        $this->assertSame($sentence, HealthCheckCatalog::message($error));
    }

    #[DataProvider('errors')]
    #[Test]
    public function a_sentence_is_short_enough_for_the_column_and_carries_nothing_of_the_error(PlaidError $error): void
    {
        $message = HealthCheckCatalog::message($error);

        $this->assertNotSame('', $message);
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        $this->assertStringNotContainsString($error->errorCode, $message, 'the error code is not part of the sentence');
        $this->assertStringNotContainsString((string) $error->getMessage(), $message, 'no part of the PlaidError message is');
        if ($error->errorType !== null) {
            $this->assertStringNotContainsString($error->errorType, $message);
        }
    }

    #[Test]
    public function the_four_sentences_are_distinct(): void
    {
        $this->assertCount(4, array_unique([self::NETWORK, self::SERVER, self::RATE_LIMITED, self::OTHER]));
        $this->assertSame(self::OTHER, HealthCheckCatalog::message(new PlaidError(errorCode: 'ANYTHING_ELSE')));
    }

    /** @return array<string, array{0: PlaidError, 1: bool}> */
    public static function keyRejections(): array
    {
        return [
            'INVALID_API_KEYS'           => [new PlaidError(httpStatus: 401, errorType: 'INVALID_INPUT', errorCode: 'INVALID_API_KEYS'), true],
            'UNAUTHORIZED_ENVIRONMENT'   => [new PlaidError(httpStatus: 400, errorType: 'INVALID_INPUT', errorCode: 'UNAUTHORIZED_ENVIRONMENT'), true],
            'INVALID_ACCESS_TOKEN'       => [new PlaidError(httpStatus: 400, errorType: 'INVALID_INPUT', errorCode: 'INVALID_ACCESS_TOKEN'), false],
            'ITEM_NOT_FOUND'             => [new PlaidError(httpStatus: 400, errorType: 'ITEM_ERROR', errorCode: 'ITEM_NOT_FOUND'), false],
            'network'                    => [new PlaidError(errorCode: 'network'), false],
            'server'                     => [new PlaidError(httpStatus: 500, errorCode: 'server'), false],
            'rate_limited'               => [new PlaidError(httpStatus: 429, errorCode: 'rate_limited'), false],
        ];
    }

    #[DataProvider('keyRejections')]
    #[Test]
    public function only_a_rejection_of_the_owners_keys_counts_as_one(PlaidError $error, bool $expected): void
    {
        $this->assertSame($expected, HealthCheckCatalog::isKeyRejection($error));
    }
}
