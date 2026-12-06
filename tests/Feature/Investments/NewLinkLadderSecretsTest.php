<?php

namespace Tests\Feature\Investments;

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
 * goes down the ladder with both optional products on, the shipped default.
 * Every answer to the token request, failures included, comes from the local
 * stand-in through the real Guzzle client, and the stand-in's error text
 * echoes the request's own secret.
 */
class NewLinkLadderSecretsTest extends TestCase
{
    private const T0 = '2026-12-06 09:00:00';
    private const TOKEN_PATH = '/link/token/create';
    private const FIXED_SENTENCE = 'Plaid could not be reached. Please try again in a few minutes.';
    private const PLAN_TEXT = 'Plaid stand-in rejected the request: login details of this item';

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

    private static function spare(int $n): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-SECRETLINK-'.$n)['body']];
    }

    public static function shapes(): array
    {
        $ok = fn (int $n) => ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-SECRETLINK-'.$n)['body']];
        $plan = ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT', 'display_message' => self::PLAN_TEXT];
        $fail = [
            '500'              => ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => self::PLAN_TEXT],
            'institution down' => ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'INSTITUTION_DOWN', 'display_message' => self::PLAN_TEXT],
        ];

        $shapes = [
            'one call accepted'                    => [[$ok(1)], 1, 200],
            'both, then the first alone accepted'  => [[$plan, $ok(2)], 2, 200],
            'both, first refused, second accepted' => [[$plan, $plan, $ok(3)], 3, 200],
            'all refused, transactions only'       => [[$plan, $plan, $plan, $ok(4)], 4, 200],
        ];
        foreach ($fail as $label => $failure) {
            $shapes["{$label} at step 1"] = [[$failure], 1, 502];
            $shapes["{$label} at step 2"] = [[$plan, $failure], 2, 502];
            $shapes["{$label} at step 3"] = [[$plan, $plan, $failure], 3, 502];
            $shapes["{$label} at step 4"] = [[$plan, $plan, $plan, $failure], 4, 502];
        }

        return $shapes;
    }

    #[Test]
    #[DataProvider('shapes')]
    public function no_secret_token_or_plaid_text_reaches_an_answer_log_failed_job_refusal_row_or_broadcast(array $answers, int $calls, int $status): void
    {
        $this->server->scriptFor(self::TOKEN_PATH, ...$answers, ...[self::spare(98), self::spare(99)]);
        $broadcasts = $this->recordBroadcasts();

        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), []);

        $this->assertSame($calls, count($this->tokenCalls()), 'the ladder made exactly the calls of this shape');
        $this->assertLessThanOrEqual(4, count($this->tokenCalls()), 'never more than four calls');
        $this->assertSame(['liabilities', 'investments'], $this->tokenCalls()[0]['body']['optional_products'] ?? null, 'premise: the first call asked for both products');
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
        $texts = [
            'a refusal row'  => json_encode($rows),
            'the log'        => implode("\n", $this->logged),
            'a failed job'   => json_encode(DB::table('failed_jobs')->get()),
            'a broadcast'    => json_encode($broadcasts->broadcasts),
        ];
        foreach ($texts as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'SECRETLINK', 'link-sandbox-SECRETLINK', self::PLAN_TEXT, 'login details of this item', 'Plaid stand-in rejected'] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $text, "{$where} carries {$needle}");
            }
        }

        $body = $response->getContent();
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::PLAN_TEXT, 'login details of this item'] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $body, "the answer carries {$needle}");
        }
        if ($response->getStatusCode() !== 200) {
            $this->assertStringNotContainsString('SECRETLINK', (string) $body, 'a failure carries no token');
        }
    }
}
