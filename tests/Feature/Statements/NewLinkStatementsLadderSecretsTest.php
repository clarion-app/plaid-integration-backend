<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * Nothing Plaid said and none of the owner's keys reaches an answer, a log
 * line, a failed job, a refusal row or a broadcast while a new link's token
 * goes down the ladder with all three optional products on, across up to six
 * calls and across the refusal of the statements date object. Every answer
 * to the token request, failures included, comes from the local stand-in
 * through the real Guzzle client; the stand-in's error text echoes the
 * request's secret and a link token, and its display message is 300
 * characters long.
 */
class NewLinkStatementsLadderSecretsTest extends TestCase
{
    private const T0 = '2026-12-06 09:00:00';
    private const TOKEN_PATH = '/link/token/create';
    private const FIXED_SENTENCE = 'Plaid could not be reached. Please try again in a few minutes.';
    private const DISPLAY = 'The login details of this item have changed, said Plaid at length. ';

    private User $owner;
    private PlaidStandInServer $server;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);

        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    /** @return list<array> */
    private function tokenCalls(): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::TOKEN_PATH));
    }

    private static function display(): string
    {
        return mb_substr(str_repeat(self::DISPLAY, 6), 0, 300);
    }

    private static function echoed(string $text): string
    {
        return 'Plaid rejected '.$text.': secret '.self::SENTINEL_SECRET.' client '.self::SENTINEL_CLIENT_ID.' token link-sandbox-SECRETLINK-echo';
    }

    private static function ok(int $n): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-SECRETLINK-'.$n)['body']];
    }

    private static function refused(string $type, string $code, string $text, int $status = 400): array
    {
        return [
            'mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code,
            'display_message' => self::display(), 'error_message' => self::echoed($text),
        ];
    }

    public static function shapes(): array
    {
        $plan = self::refused('INVALID_INPUT', 'INVALID_PRODUCT', 'the plan');
        $drop = self::refused('INVALID_REQUEST', 'INVALID_FIELD', 'the date object');
        $other = self::refused('INVALID_REQUEST', 'UNKNOWN_FIELDS', 'an unknown field');
        $unsupported = self::refused('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED', 'the institution');
        $failures = [
            '500'              => self::refused('API_ERROR', 'INTERNAL_SERVER_ERROR', 'a failure', 500),
            'institution down' => self::refused('ITEM_ERROR', 'INSTITUTION_DOWN', 'an outage'),
            'bad keys'         => self::refused('INVALID_INPUT', 'INVALID_API_KEYS', 'the keys'),
        ];

        $shapes = [
            'one call accepted'                           => [[self::ok(1)], 1, 200],
            'li accepted'                                 => [[$plan, self::ok(2)], 2, 200],
            'l accepted, ls accepted'                     => [[$plan, $plan, self::ok(3), self::ok(4)], 4, 200],
            'l accepted, ls refused'                      => [[$plan, $plan, self::ok(3), $plan], 4, 200],
            'i accepted, is accepted'                     => [[$plan, $plan, $plan, self::ok(4), self::ok(5)], 5, 200],
            's alone accepted'                            => [[$plan, $plan, $plan, $plan, self::ok(5)], 5, 200],
            'six calls to transactions only'              => [[$plan, $plan, $plan, $plan, $plan, self::ok(6)], 6, 200],
            'the institution lacks the products'          => [[$plan, $unsupported, self::ok(3)], 3, 200],
            'the date object is refused at the first call' => [[$drop, self::ok(2)], 2, 200],
            'another invalid request, then five more'     => [[$other, $plan, $plan, $plan, self::ok(5)], 5, 200],
            'the date object refused in the ladder'       => [[$plan, $plan, self::ok(3), $drop], 4, 200],
            'the date object refused for s alone'         => [[$plan, $plan, $plan, $plan, $drop, self::ok(6)], 6, 200],
            'an invalid request without statements'       => [[$plan, $other], 2, 502],
        ];
        foreach ($failures as $label => $failure) {
            $prefix = [];
            foreach ([1, 2, 3, 4, 5, 6] as $step) {
                $shapes["{$label} at step {$step}"] = [[...$prefix, $failure], $step, 502];
                $prefix[] = $plan;
            }
        }

        return $shapes;
    }

    #[Test]
    #[DataProvider('shapes')]
    public function no_secret_token_or_plaid_text_reaches_an_answer_log_failed_job_refusal_row_or_broadcast(array $answers, int $calls, int $status): void
    {
        $this->server->scriptFor(self::TOKEN_PATH, ...$answers, ...[self::ok(98), self::ok(99)]);
        $broadcasts = $this->recordBroadcasts();

        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), []);

        $this->assertSame($calls, count($this->tokenCalls()), 'the ladder made exactly the calls of this shape');
        $this->assertLessThanOrEqual(6, count($this->tokenCalls()), 'never more than six calls');
        $this->assertSame(['liabilities', 'investments', 'statements'], $this->tokenCalls()[0]['body']['optional_products'] ?? null, 'premise: the first call asked for the three products');
        $response->assertStatus($status);
        if ($status === 200) {
            $this->assertSame(['link_token', 'expiration'], array_keys($response->json()), 'only the token and its expiry');
        } else {
            $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => self::FIXED_SENTENCE]);
        }
        $this->assertNothingLeaked($response, $broadcasts);
    }

    private function assertNothingLeaked(TestResponse $response, object $broadcasts): void
    {
        $rows = DB::table('plaid_product_refusals')->get()->map(fn ($r) => (array) $r)->all();
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(64, mb_strlen((string) $row['last_error_code']), 'the code is cut to its column');
            $this->assertLessThanOrEqual(32, mb_strlen((string) $row['product']), 'the product is cut to its column');
        }
        $texts = [
            'a refusal row' => json_encode($rows),
            'the log'       => implode("\n", $this->logged),
            'a failed job'  => json_encode(DB::table('failed_jobs')->get()),
            'a broadcast'   => json_encode($broadcasts->broadcasts),
            'the answer'    => (string) $response->getContent(),
        ];
        $needles = [
            self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'SECRETLINK', 'Plaid rejected', 'said Plaid at length', 'login details of this item',
        ];
        foreach ($texts as $where => $text) {
            foreach ($needles as $needle) {
                if ($needle === 'SECRETLINK' && $where === 'the answer' && $response->getStatusCode() === 200) {
                    continue;
                }
                $this->assertStringNotContainsString($needle, $text, "{$where} carries {$needle}");
            }
        }
        if ($response->getStatusCode() === 200) {
            $this->assertStringContainsString('link-sandbox-SECRETLINK', (string) $response->getContent(), 'the issued token is the one thing the answer carries');
        }
    }
}
