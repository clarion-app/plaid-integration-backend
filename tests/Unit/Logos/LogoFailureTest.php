<?php

namespace Tests\Unit\Logos;

use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * T008 — the failure catalogue (research R8, data-model §1 Validation). A
 * failure is a code from a fixed list, never remote text.
 */
class LogoFailureTest extends TestCase
{
    private const CODES = [
        'address_refused', 'redirect_refused', 'too_many_redirects', 'unreachable', 'timeout', 'tls_failed',
        'http_error', 'not_found', 'too_large', 'too_large_dimensions', 'not_an_image', 'unsupported_format',
        'corrupt', 'storage_full', 'interrupted', 'gave_up',
    ];

    #[Test]
    public function the_catalogue_is_exactly_the_sixteen_codes_each_distinct_and_at_most_32_characters(): void
    {
        $codes = LogoFailure::codes();

        $this->assertEqualsCanonicalizing(self::CODES, $codes);
        $this->assertSame(count($codes), count(array_unique($codes)), 'codes are distinct');
        foreach ($codes as $code) {
            $this->assertLessThanOrEqual(32, strlen($code), "'{$code}' fits plaid_merchant_logos.failure");
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $code);
        }
    }

    /** @return array<string, array{0: LogoFailure, 1: string, 2: bool}> */
    public static function failures(): array
    {
        return [
            'unreachable'          => [LogoFailure::unreachable(), 'unreachable', true],
            'timeout'              => [LogoFailure::timeout(), 'timeout', true],
            'tls_failed'           => [LogoFailure::tlsFailed(), 'tls_failed', true],
            'storage_full'         => [LogoFailure::storageFull(), 'storage_full', true],
            'interrupted'          => [LogoFailure::interrupted(), 'interrupted', true],
            'address_refused'      => [LogoFailure::addressRefused(), 'address_refused', false],
            'redirect_refused'     => [LogoFailure::redirectRefused(), 'redirect_refused', false],
            'too_many_redirects'   => [LogoFailure::tooManyRedirects(), 'too_many_redirects', false],
            'not_found'            => [LogoFailure::notFound(), 'not_found', false],
            'too_large'            => [LogoFailure::tooLarge(), 'too_large', false],
            'too_large_dimensions' => [LogoFailure::tooLargeDimensions(), 'too_large_dimensions', false],
            'not_an_image'         => [LogoFailure::notAnImage(), 'not_an_image', false],
            'unsupported_format'   => [LogoFailure::unsupportedFormat(), 'unsupported_format', false],
            'corrupt'              => [LogoFailure::corrupt(), 'corrupt', false],
            'gave_up'              => [LogoFailure::gaveUp(), 'gave_up', false],
        ];
    }

    #[DataProvider('failures')]
    #[Test]
    public function every_factory_carries_its_code_and_is_temporary_or_permanent_as_the_data_model_says(LogoFailure $failure, string $code, bool $temporary): void
    {
        $this->assertSame($code, $failure->code);
        $this->assertContains($code, LogoFailure::codes());
        $this->assertSame($temporary, $failure->isTemporary(), "{$code} temporary?");
        $this->assertNull($failure->httpStatus, 'only an HTTP outcome carries a status');
    }

    /** @return array<string, array{0: int, 1: string, 2: bool}> */
    public static function statuses(): array
    {
        return [
            '404 is not found'              => [404, 'not_found', false],
            '410 is not found'              => [410, 'not_found', false],
            '408 is a temporary http_error' => [408, 'http_error', true],
            '429 is a temporary http_error' => [429, 'http_error', true],
            '500'                           => [500, 'http_error', true],
            '502'                           => [502, 'http_error', true],
            '503'                           => [503, 'http_error', true],
            '599'                           => [599, 'http_error', true],
            '400 is permanent'              => [400, 'http_error', false],
            '401 is permanent'              => [401, 'http_error', false],
            '403 is permanent'              => [403, 'http_error', false],
            '451 is permanent'              => [451, 'http_error', false],
            '204 (2xx but not 200)'         => [204, 'http_error', false],
            '206 (2xx but not 200)'         => [206, 'http_error', false],
            '300 is permanent'              => [300, 'http_error', false],
            '304 is permanent'              => [304, 'http_error', false],
        ];
    }

    #[DataProvider('statuses')]
    #[Test]
    public function the_http_status_maps_through_a_factory_to_a_code_and_a_kind(int $status, string $code, bool $temporary): void
    {
        $failure = LogoFailure::fromHttpStatus($status);

        $this->assertSame($code, $failure->code);
        $this->assertSame($temporary, $failure->isTemporary());
        $this->assertSame($status, $failure->httpStatus, 'the status is kept for an HTTP outcome');
    }

    #[Test]
    public function http_error_is_built_from_a_status_and_keeps_it(): void
    {
        $this->assertSame(503, LogoFailure::httpError(503)->httpStatus);
        $this->assertTrue(LogoFailure::httpError(503)->isTemporary());
        $this->assertFalse(LogoFailure::httpError(403)->isTemporary());
        $this->assertSame('http_error', LogoFailure::httpError(403)->code);
    }

    #[Test]
    public function gave_up_exists_and_is_not_a_retry_candidate(): void
    {
        $this->assertContains('gave_up', LogoFailure::codes());
        $this->assertSame('gave_up', LogoFailure::gaveUp()->code);
        $this->assertFalse(LogoFailure::gaveUp()->isTemporary());
    }
}
