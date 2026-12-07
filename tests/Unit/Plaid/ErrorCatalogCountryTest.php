<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidCountries;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The three country sentences and the predicates that read a Plaid refusal.
 * The only test whose PlaidErrors are built from Plaid-shaped response bodies
 * rather than served by the stand-in: it classifies, it does not call.
 */
class ErrorCatalogCountryTest extends TestCase
{
    private const UNSUPPORTED = 'This installation\'s Plaid country setting includes a country Plaid does not support. The administrator needs to correct it before new institutions can be linked.';
    private const NOT_ENABLED = 'Your Plaid account is not enabled for one of the countries this installation offers. Enable the country in the Plaid dashboard, or ask the administrator to remove it from the country setting.';
    private const OR_PRODUCT = 'One of this installation\'s countries or products could not be used with your Plaid account. Check what is enabled in the Plaid dashboard, or ask the administrator to review the country setting.';

    private const SUPPORTED = ['US', 'GB', 'ES', 'NL', 'FR', 'IE', 'CA', 'DE', 'IT', 'PL', 'DK', 'NO', 'SE', 'EE', 'LT', 'LV', 'PT', 'BE', 'AT', 'FI'];

    private function error(string $type, string $code, mixed $message, int $status = 400): PlaidError
    {
        $body = json_encode([
            'error_type'    => $type,
            'error_code'    => $code,
            'error_message' => $message,
            'request_id'    => 'req-1',
        ]);

        return PlaidError::fromResponse(new Response($status, ['Content-Type' => 'application/json'], $body));
    }

    /** @return array<string, array{0: string}> */
    public static function sentences(): array
    {
        return [
            'unsupported' => ['COUNTRY_UNSUPPORTED_MESSAGE'],
            'not enabled' => ['COUNTRY_NOT_ENABLED_MESSAGE'],
            'or product'  => ['COUNTRY_OR_PRODUCT_MESSAGE'],
        ];
    }

    #[Test]
    public function the_three_sentences_are_exactly_the_agreed_text_and_length(): void
    {
        $this->assertSame(self::UNSUPPORTED, ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE);
        $this->assertSame(self::NOT_ENABLED, ErrorCatalog::COUNTRY_NOT_ENABLED_MESSAGE);
        $this->assertSame(self::OR_PRODUCT, ErrorCatalog::COUNTRY_OR_PRODUCT_MESSAGE);
        $this->assertSame(161, strlen(ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE));
        $this->assertSame(191, strlen(ErrorCatalog::COUNTRY_NOT_ENABLED_MESSAGE));
        $this->assertSame(193, strlen(ErrorCatalog::COUNTRY_OR_PRODUCT_MESSAGE));
    }

    #[DataProvider('sentences')]
    #[Test]
    public function each_sentence_is_short_names_no_country_and_carries_no_plaid_text_or_placeholder(string $name): void
    {
        $sentence = constant(ErrorCatalog::class.'::'.$name);

        $this->assertNotSame('', $sentence);
        $this->assertLessThanOrEqual(255, strlen($sentence));
        $this->assertSame(0, preg_match_all('/\b(?:'.implode('|', self::SUPPORTED).')\b/', $sentence), 'no country code appears');
        $this->assertStringNotContainsString('Plaid said', $sentence);
        $this->assertDoesNotMatchRegularExpression('/[{}%$<>]|:[a-z]+|\{\{/', $sentence, 'no placeholder');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function refusals(): array
    {
        return [
            'INVALID_FIELD country_codes'      => ['INVALID_REQUEST', 'INVALID_FIELD', 'country_codes is not valid'],
            'INVALID_FIELD country codes'      => ['INVALID_REQUEST', 'INVALID_FIELD', 'the country codes are not enabled'],
            'INVALID_FIELD country_code'       => ['INVALID_REQUEST', 'INVALID_FIELD', 'country_code ES unsupported'],
            'INVALID_PRODUCT country codes'    => ['INVALID_INPUT', 'INVALID_PRODUCT', 'country codes do not support the product'],
        ];
    }

    #[DataProvider('refusals')]
    #[Test]
    public function a_refusal_naming_the_country_field_is_a_country_refusal_only_for_a_non_default_token(string $type, string $code, string $message): void
    {
        $error = $this->error($type, $code, $message);

        $this->assertTrue(ErrorCatalog::isCountryRefusal($error, ['US', 'GB']));
        $this->assertFalse(ErrorCatalog::isLanguageRefusal($error));
        $this->assertFalse(ErrorCatalog::isCountryRefusal($error, ['US']), 'a default token never gets a country verdict');
    }

    #[Test]
    public function a_refusal_naming_the_language_field_is_a_language_refusal_and_not_a_country_one(): void
    {
        foreach ([['INVALID_REQUEST', 'INVALID_FIELD'], ['INVALID_INPUT', 'INVALID_PRODUCT']] as [$type, $code]) {
            $error = $this->error($type, $code, 'language must be one of the supported values');

            $this->assertTrue(ErrorCatalog::isLanguageRefusal($error));
            $this->assertFalse(ErrorCatalog::isCountryRefusal($error, ['US', 'GB']));
            $this->assertTrue(ErrorCatalog::isLanguageRefusal($error), 'the default token does not change the language verdict');
        }
    }

    #[Test]
    public function a_refusal_naming_both_fields_is_both(): void
    {
        $error = $this->error('INVALID_REQUEST', 'INVALID_FIELD', 'country_codes and language are not valid together');

        $this->assertTrue(ErrorCatalog::isCountryRefusal($error, ['US', 'GB']));
        $this->assertTrue(ErrorCatalog::isLanguageRefusal($error));
        $this->assertFalse(ErrorCatalog::isCountryRefusal($error, ['US']));
        $this->assertTrue(ErrorCatalog::isLanguageRefusal($error));
    }

    #[Test]
    public function a_refusal_naming_neither_field_is_neither_even_with_the_bare_word_country(): void
    {
        foreach (['something else is wrong', 'this product is not available in this country', ''] as $message) {
            $error = $this->error('INVALID_REQUEST', 'INVALID_FIELD', $message);

            $this->assertFalse(ErrorCatalog::isCountryRefusal($error, ['US', 'GB']), "'{$message}'");
            $this->assertFalse(ErrorCatalog::isLanguageRefusal($error), "'{$message}'");
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function otherTypes(): array
    {
        return [
            'ITEM_ERROR'          => ['ITEM_ERROR', 'INVALID_FIELD'],
            'API_ERROR'           => ['API_ERROR', 'INTERNAL_SERVER_ERROR'],
            'INSTITUTION_ERROR'   => ['INSTITUTION_ERROR', 'INSTITUTION_DOWN'],
            'RATE_LIMIT_EXCEEDED' => ['RATE_LIMIT_EXCEEDED', 'TRANSACTIONS_SYNC_LIMIT'],
        ];
    }

    #[DataProvider('otherTypes')]
    #[Test]
    public function the_same_message_under_another_error_type_is_neither(string $type, string $code): void
    {
        $error = $this->error($type, $code, 'country_codes and language are wrong');

        $this->assertFalse(ErrorCatalog::isCountryRefusal($error, ['US', 'GB']));
        $this->assertFalse(ErrorCatalog::isLanguageRefusal($error));
    }

    /** @return array<string, array{0: PlaidError, 1: list<string>, 2: bool}> */
    public static function unnamed(): array
    {
        $make = fn (string $type, string $code, string $message = 'unspecified'): PlaidError => PlaidError::fromResponse(new Response(400, [], json_encode([
            'error_type' => $type, 'error_code' => $code, 'error_message' => $message,
        ])));

        return [
            'INVALID_FIELD, GB'                   => [$make('INVALID_REQUEST', 'INVALID_FIELD'), ['US', 'GB'], true],
            'INVALID_PRODUCT, GB'                 => [$make('INVALID_INPUT', 'INVALID_PRODUCT'), ['GB'], true],
            'INVALID_REQUEST other code, GB'      => [$make('INVALID_REQUEST', 'MISSING_FIELDS'), ['US', 'GB'], true],
            'default countries'                   => [$make('INVALID_REQUEST', 'INVALID_FIELD'), ['US'], false],
            'names country_codes'                 => [$make('INVALID_REQUEST', 'INVALID_FIELD', 'country_codes bad'), ['US', 'GB'], false],
            'names language'                      => [$make('INVALID_REQUEST', 'INVALID_FIELD', 'language bad'), ['US', 'GB'], false],
            'ITEM_ERROR'                          => [$make('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'), ['US', 'GB'], false],
            'RATE_LIMIT_EXCEEDED'                 => [$make('RATE_LIMIT_EXCEEDED', 'TRANSACTIONS_SYNC_LIMIT'), ['US', 'GB'], false],
            'server'                              => [new PlaidError(500, null, PlaidError::CODE_SERVER), ['US', 'GB'], false],
            'network'                             => [new PlaidError(errorCode: PlaidError::CODE_NETWORK), ['US', 'GB'], false],
        ];
    }

    #[DataProvider('unnamed')]
    #[Test]
    public function an_unnamed_refusal_is_recognised_only_for_a_non_default_token(PlaidError $error, array $countries, bool $expected): void
    {
        $this->assertSame($expected, ErrorCatalog::isUnnamedCountryOrProductRefusal($error, $countries));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function mapped(): array
    {
        return [
            'INVALID_FIELD'       => ['INVALID_REQUEST', 'INVALID_FIELD'],
            'INVALID_PRODUCT'     => ['INVALID_INPUT', 'INVALID_PRODUCT'],
            'INVALID_INSTITUTION' => ['INVALID_INPUT', 'INVALID_INSTITUTION'],
        ];
    }

    #[DataProvider('mapped')]
    #[Test]
    public function a_named_field_changes_nothing_in_the_existing_mapping(string $type, string $code): void
    {
        $plain = $this->error($type, $code, 'nothing named here');
        $named = $this->error($type, $code, 'country_codes and language');

        $this->assertSame([], $plain->namedFields);
        $this->assertSame(['country_codes', 'language'], $named->namedFields, 'the property is what differs');
        $this->assertSame(ErrorCatalog::OUTCOME_RETRY, ErrorCatalog::outcome($plain));
        $this->assertSame(ErrorCatalog::outcome($plain), ErrorCatalog::outcome($named));
        $this->assertSame(ErrorCatalog::message($plain), ErrorCatalog::message($named));
        $this->assertSame(ErrorCatalog::attentionReason($plain), ErrorCatalog::attentionReason($named));
        $this->assertNull(ErrorCatalog::attentionReason($named));
    }

    #[Test]
    public function the_default_country_constant_is_the_one_the_gate_compares_with(): void
    {
        $error = $this->error('INVALID_REQUEST', 'INVALID_FIELD', 'country_codes');

        $this->assertFalse(ErrorCatalog::isCountryRefusal($error, PlaidCountries::DEFAULT));
        $this->assertTrue(ErrorCatalog::isCountryRefusal($error, ['GB']));
    }
}
