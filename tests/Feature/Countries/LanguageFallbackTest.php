<?php

namespace Tests\Feature\Countries;

use ClarionApp\PlaidIntegration\Controllers\LinkTokenController;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AsksInEveryMode;
use Tests\TestCase;

/**
 * A language Plaid no longer lists must never block linking: a refusal that
 * names the language is followed by one more call in English, once per click.
 * The refusals are Plaid's own answers from the local stand-in through the
 * real Guzzle client, with the request's secrets echoed in their text.
 */
class LanguageFallbackTest extends TestCase
{
    use AsksInEveryMode;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    /** @param array<string, string> $body */
    private function ask(\ClarionApp\Backend\Models\User $owner, array $body, string $header = 'fr'): TestResponse
    {
        return $this->postToken($owner, $body, ['Accept-Language' => $header]);
    }

    private function failureSentence(string $mode, ?string $product): string
    {
        return $mode === 'consent' ? ConsentCatalog::START_FAILED_MESSAGES[$product] : LinkTokenController::UNAVAILABLE_MESSAGE;
    }

    /** What reaches a user, a row or a log must hold nothing Plaid said and nothing it was sent. */
    private function assertNothingOfPlaidSurfaces(TestResponse $response): void
    {
        $surfaces = $response->getContent().$this->writtenRows().implode("\n", $this->logged);
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'req-standin-', 'must be one of the supported', 'country_codes contains'] as $needle) {
            $this->assertStringNotContainsString($needle, $surfaces, $needle);
        }
    }

    /** @param list<array<string, mixed>> $bodies */
    private function assertSameButLanguage(array $first, array $second): void
    {
        $this->assertArrayHasKey('language', $first);
        $this->assertArrayHasKey('language', $second);
        unset($first['language'], $second['language']);
        $this->assertSame($first, $second, 'the retry changes the language and nothing else');
    }

    #[DataProvider('modes')]
    #[Test]
    public function a_language_refusal_is_retried_once_in_english_and_the_click_succeeds(string $mode, ?string $product): void
    {
        [$owner, $body] = $this->askerFor($mode, $product, 'US,GB');
        $this->tokenAnswers($this->languageRefusal(), $this->okToken('link-sandbox-retried'));

        $response = $this->ask($owner, $body);

        $response->assertOk()->assertJsonPath('link_token', 'link-sandbox-retried');
        $bodies = $this->tokenBodies();
        $this->assertCount(2, $bodies, 'the refused call and one retry');
        $this->assertSame('fr', $bodies[0]['language'] ?? null);
        $this->assertSame('en', $bodies[1]['language'] ?? null);
        $this->assertSame(['US', 'GB'], $bodies[1]['country_codes'] ?? null, 'the same countries');
        $this->assertSameButLanguage($bodies[0], $bodies[1]);
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[Test]
    public function a_consent_retry_that_succeeds_writes_no_memo_and_leaves_the_step_started(): void
    {
        [$owner, $body, $itemId] = $this->askerFor('consent', 'liabilities');
        $this->tokenAnswers($this->languageRefusal(), $this->okToken('link-sandbox-consent'));

        $this->ask($owner, $body)->assertOk();

        $this->assertCount(2, $this->tokenBodies());
        $this->assertDatabaseHas('plaid_consent_steps', ['plaid_item_id' => $itemId, 'product' => 'liabilities', 'state' => 'started']);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no product refusal');
    }

    #[Test]
    public function in_the_three_product_ladder_the_retry_happens_once_and_every_later_call_is_english(): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
        [$owner, $body] = $this->askerFor('new', null);
        // The language is refused, the English retry is refused for the plan, and the ladder climbs down to a token.
        $this->tokenAnswers($this->languageRefusal(), $this->refusal('INVALID_INPUT', 'INVALID_PRODUCT'), $this->refusal('INVALID_INPUT', 'INVALID_PRODUCT'), $this->okToken('link-sandbox-ladder'));

        $response = $this->ask($owner, $body);

        $response->assertOk();
        $bodies = $this->tokenBodies();
        $this->assertGreaterThan(2, count($bodies), 'premise: the ladder made more calls after the retry');
        $this->assertSame('fr', $bodies[0]['language'] ?? null);
        foreach (array_slice($bodies, 1) as $n => $sent) {
            $this->assertSame('en', $sent['language'] ?? null, 'call '.($n + 1));
        }
        $this->assertSame(1, count(array_filter($bodies, fn (array $b) => ($b['language'] ?? null) === 'fr')), 'French was asked for once');
    }

    #[DataProvider('modes')]
    #[Test]
    public function a_second_language_refusal_ends_the_click_with_the_existing_failure_sentence(string $mode, ?string $product): void
    {
        [$owner, $body] = $this->askerFor($mode, $product);
        $this->tokenAnswers($this->languageRefusal(), $this->languageRefusal());

        $response = $this->ask($owner, $body);

        $response->assertStatus(502)->assertJsonPath('error', 'plaid_unavailable');
        $this->assertSame($this->failureSentence($mode, $product), $response->json('message'));
        $this->assertCount(2, $this->tokenBodies(), 'no third call');
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[DataProvider('modes')]
    #[Test]
    public function an_english_request_is_not_retried_on_a_language_refusal(string $mode, ?string $product): void
    {
        [$owner, $body] = $this->askerFor($mode, $product);

        foreach (['en', 'ja'] as $header) {
            $before = count($this->tokenBodies());
            $this->tokenAnswers($this->languageRefusal());

            $response = $this->ask($owner, $body, $header);

            $response->assertStatus(502);
            $this->assertSame($this->failureSentence($mode, $product), $response->json('message'));
            $this->assertCount($before + 1, $this->tokenBodies(), "header {$header}: one call, no retry");
            $this->assertNothingOfPlaidSurfaces($response);
        }
    }

    #[Test]
    public function a_request_with_no_header_of_its_own_is_not_retried(): void
    {
        [$owner, $body] = $this->askerFor('new', null);
        $this->tokenAnswers($this->languageRefusal());

        $this->postToken($owner, $body)->assertStatus(502);

        $this->assertCount(1, $this->tokenBodies());
    }

    #[DataProvider('modes')]
    #[Test]
    public function a_refusal_naming_the_countries_is_not_a_language_refusal(string $mode, ?string $product): void
    {
        // With every optional product off, the first call is the transactions-only one, so the country refusal ends the click.
        foreach (['liabilities', 'investments', 'statements'] as $optional) {
            config(["plaid-integration.{$optional}_on_new_links" => false]);
        }
        [$owner, $body] = $this->askerFor($mode, $product, 'US,GB');
        $this->tokenAnswers($this->countryRefusal());

        $response = $this->ask($owner, $body);

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->tokenBodies(), 'no retry');
        $this->assertSame('fr', $this->tokenBodies()[0]['language'] ?? null);
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[DataProvider('modes')]
    #[Test]
    public function a_refusal_naming_both_fields_under_other_countries_is_a_country_refusal_and_is_not_retried(string $mode, ?string $product): void
    {
        // With every optional product off, the first call is the transactions-only one, so the country refusal ends the click.
        foreach (['liabilities', 'investments', 'statements'] as $optional) {
            config(["plaid-integration.{$optional}_on_new_links" => false]);
        }
        [$owner, $body] = $this->askerFor($mode, $product, 'US,GB');
        $both = $this->refusal('INVALID_REQUEST', 'INVALID_FIELD') + [
            'error_message' => 'country_codes and language are not a supported pair; secret '.self::SENTINEL_SECRET,
        ];
        $this->tokenAnswers($both);

        $response = $this->ask($owner, $body);

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->tokenBodies(), 'one call only');
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[Test]
    public function a_spent_retry_in_the_ladder_remembers_no_statements_refusal(): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
        [$owner, $body] = $this->askerFor('new', null);
        $this->tokenAnswers($this->languageRefusal(), $this->languageRefusal());

        $response = $this->ask($owner, $body);

        $response->assertStatus(502)->assertJsonPath('message', LinkTokenController::UNAVAILABLE_MESSAGE);
        $bodies = $this->tokenBodies();
        $this->assertCount(2, $bodies, 'exactly two calls');
        $this->assertArrayHasKey('optional_products', $bodies[0], 'premise: optional products were asked for');
        $this->assertContains('statements', $bodies[0]['optional_products'], 'premise: statements was in the asked set');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no refusal row, in particular no statements:inferred');
        $this->assertNothingOfPlaidSurfaces($response);

        // The next click, in English, makes today's first call: the same set, statements included.
        $this->tokenAnswers($this->okToken('link-sandbox-next'));
        $this->ask($owner, $body, 'en')->assertOk();
        $next = array_slice($this->tokenBodies(), 2);
        $this->assertCount(1, $next);
        $this->assertSame('en', $next[0]['language'] ?? null);
        $unlanguaged = fn (array $b) => array_diff_key($b, ['language' => 1]);
        $this->assertSame($unlanguaged($bodies[0]), $unlanguaged($next[0]), 'the same first call as the one that was refused');
    }

    #[Test]
    public function an_english_request_with_the_same_refusal_keeps_todays_ladder_and_its_inferred_refusal(): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
        [$owner, $body] = $this->askerFor('new', null);
        $this->tokenAnswers($this->languageRefusal(), $this->okToken('link-sandbox-dropped'));

        $this->ask($owner, $body, 'en')->assertOk();

        $this->assertCount(2, $this->tokenBodies(), 'the ladder went on without statements; no English retry');
        $this->assertSame(
            ['statements:inferred'],
            DB::table('plaid_product_refusals')->pluck('product')->all(),
            'the refusal of the date object is remembered as inferred',
        );
    }

    /**
     * With the optional products on, a refusal naming both fields under other
     * countries is a country refusal of the ladder's first call: one
     * transactions-only call follows, still in the user's language (no
     * English retry), and nothing is remembered.
     */
    #[Test]
    public function with_the_optional_products_on_a_refusal_naming_both_fields_falls_back_in_the_same_language(): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
        [$owner, $body] = $this->askerFor('new', null, 'US,GB');
        $both = $this->refusal('INVALID_REQUEST', 'INVALID_FIELD') + [
            'error_message' => 'country_codes and language are not a supported pair; secret '.self::SENTINEL_SECRET,
        ];
        $this->tokenAnswers($both, $this->okToken('link-sandbox-both-fallback'));

        $response = $this->ask($owner, $body);

        $response->assertOk()->assertJsonPath('link_token', 'link-sandbox-both-fallback');
        $bodies = $this->tokenBodies();
        $this->assertCount(2, $bodies, 'the refused call and one transactions-only call');
        $this->assertArrayHasKey('optional_products', $bodies[0], 'premise: the first call asked for the optional products');
        $this->assertArrayNotHasKey('optional_products', $bodies[1], 'the second call asks for transactions only');
        $this->assertSame('fr', $bodies[0]['language'] ?? null);
        $this->assertSame('fr', $bodies[1]['language'] ?? null, 'no English retry');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'nothing remembered');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertNothingOfPlaidSurfaces($response);
    }
}
