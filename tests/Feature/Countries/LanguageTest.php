<?php

namespace Tests\Feature\Countries;

use ClarionApp\PlaidIntegration\Controllers\LinkTokenController;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AsksInEveryMode;
use Tests\TestCase;

/**
 * The language of Plaid's sign-in flow comes from the Accept-Language the
 * browser sent with POST /link-token, for a new link, a repair, an accounts
 * update and a consent step alike. Every request goes to the local stand-in
 * through the real Guzzle client; what is checked is the body Plaid received.
 */
class LanguageTest extends TestCase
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

    /** @return array<string, array{0: ?string, 1: string}> the header (null: none sent) and the language Plaid is asked for */
    public static function headers(): array
    {
        return [
            'fr'                       => ['fr', 'fr'],
            'fr-CA first of two'       => ['fr-CA,fr;q=0.9', 'fr'],
            'es-MX'                    => ['es-MX', 'es'],
            'ja then de'               => ['ja,de;q=0.5', 'de'],
            'only an unsupported one'  => ['ja', 'en'],
            'an empty header'          => ['', 'en'],
            'no header of its own'     => [null, 'en'],
            'a 2000-byte header of fr' => [substr('fr'.str_repeat(',zz;q=0.1', 250), 0, 2000), 'en'],
        ];
    }

    /** @return array<string, array{0: string, 1: ?string, 2: ?string, 3: string}> */
    public static function everyModeAndHeader(): array
    {
        $cases = [];
        foreach (self::modes() as $modeName => [$mode, $product]) {
            foreach (self::headers() as $headerName => [$header, $language]) {
                $cases["{$modeName}, {$headerName}"] = [$mode, $product, $header, $language];
            }
        }

        return $cases;
    }

    /** @param array<string, string> $body */
    private function ask(\ClarionApp\Backend\Models\User $owner, array $body, ?string $header): \Illuminate\Testing\TestResponse
    {
        return $this->postToken($owner, $body, $header === null ? [] : ['Accept-Language' => $header]);
    }

    #[DataProvider('everyModeAndHeader')]
    #[Test]
    public function the_header_chooses_the_language_plaid_is_asked_for(string $mode, ?string $product, ?string $header, string $language): void
    {
        [$owner, $body] = $this->askerFor($mode, $product);
        $this->tokenAnswers($this->okToken('link-sandbox-language'));

        $this->ask($owner, $body, $header)->assertOk()->assertJsonPath('link_token', 'link-sandbox-language');

        $bodies = $this->tokenBodies();
        $this->assertCount(1, $bodies, 'one call');
        $this->assertArrayHasKey('language', $bodies[0]);
        $this->assertSame($language, $bodies[0]['language']);
        $this->assertSame(self::LEADING_KEYS, $this->leadingKeys($bodies[0]), 'the keys keep their order');
    }

    #[Test]
    public function every_call_of_one_new_link_click_carries_the_same_language(): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
        [$owner, $body] = $this->askerFor('new', null);
        $this->tokenAnswers($this->refusal('INVALID_INPUT', 'INVALID_PRODUCT'), $this->refusal('INVALID_INPUT', 'INVALID_PRODUCT'), $this->okToken('link-sandbox-ladder'));

        $this->ask($owner, $body, 'es-MX,es;q=0.9')->assertOk();

        $bodies = $this->tokenBodies();
        $this->assertGreaterThan(1, count($bodies), 'premise: the ladder made more than one call');
        foreach ($bodies as $n => $sent) {
            $this->assertArrayHasKey('language', $sent, "call {$n}");
            $this->assertSame('es', $sent['language'], "call {$n}");
        }
    }

    #[DataProvider('modes')]
    #[Test]
    public function the_header_is_never_kept_logged_broadcast_or_returned(string $mode, ?string $product): void
    {
        $canary = 'xxheadercanary';
        $headers = ['fr-CA,fr;q=0.9,'.$canary.';q=0.1', 'fr'.str_repeat(','.$canary.';q=0.1', 100)];
        $broadcasts = $this->recordBroadcasts();
        [$owner, $body] = $this->askerFor($mode, $product);

        foreach ($headers as $n => $header) {
            // An accepted token for the first request, a Plaid refusal for the second: both answers are checked.
            $this->tokenAnswers($n === 0 ? $this->okToken('link-sandbox-canary') : $this->refusal('API_ERROR', 'INTERNAL_SERVER_ERROR', 500));
            $response = $this->ask($owner, $body, $header);

            $this->assertSame($n === 0 ? 200 : 502, $response->getStatusCode());
            $this->assertStringNotContainsString($canary, $response->getContent(), "response {$n}");
        }

        $this->assertStringNotContainsString($canary, $this->writtenRows(), 'no row keeps it');
        $this->assertStringNotContainsString($canary, json_encode($broadcasts->broadcasts), 'no broadcast carries it');
        $this->assertStringNotContainsString($canary, implode("\n", $this->logged), 'no log line carries it');
        $this->assertStringNotContainsString($canary, json_encode($this->server()->requests()), 'Plaid is not sent it');
    }

    #[DataProvider('modes')]
    #[Test]
    public function the_sentences_clarion_returns_are_english_whatever_the_header(string $mode, ?string $product): void
    {
        [$owner, $body] = $this->askerFor($mode, $product);
        $expected = $mode === 'consent'
            ? ConsentCatalog::START_FAILED_MESSAGES[$product]
            : LinkTokenController::UNAVAILABLE_MESSAGE;
        $this->assertNotSame('', $expected, 'premise: the sentence exists');

        foreach (['en', 'fr', 'es-MX', 'de'] as $header) {
            // A refusal that is not of the language, so nothing is retried and the failure sentence is what is left.
            $this->tokenAnswers($this->refusal('API_ERROR', 'INTERNAL_SERVER_ERROR', 500));
            $response = $this->ask($owner, $body, $header);

            $response->assertStatus(502)->assertJsonPath('error', 'plaid_unavailable');
            $this->assertSame($expected, $response->json('message'), "header {$header}");
            if ($mode === 'consent') {
                // The step is back to idle after each failed start, so the next one is let through.
                $this->assertDatabaseHas('plaid_consent_steps', ['plaid_item_id' => $body['item_id'], 'product' => $product, 'state' => 'idle']);
            }
        }
    }
}
