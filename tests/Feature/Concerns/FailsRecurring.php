<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Helpers for the recurring failure and secrets tests (spec 143 Phase 6).
 * Every Plaid answer to /transactions/recurring/get, and every later
 * download of the link, is produced by the package's real Guzzle client
 * talking to the local Plaid stand-in (tests/Support/bin/plaid-stand-in.php);
 * the link itself is made through POST /items against the scripted transport
 * before the stand-in is bound.
 *
 * For a Tests\TestCase. It brings ChecksRecurring along. The link is
 * made by setUpRecurringLink(): two accounts, two held transactions, history
 * complete, never asked.
 */
trait FailsRecurring
{
    use ChecksRecurring;

    protected const T0 = '2026-12-05 09:00:00';

    /** Text that must appear nowhere the owner, a peer, a log or the bridge could read it. */
    protected const FORBIDDEN_TEXT = [
        self::SENTINEL_SECRET,
        self::SENTINEL_ACCESS_TOKEN,
        self::SENTINEL_CLIENT_ID,
        'Plaid stand-in rejected',
        'The login details of this item have changed',
        '<html',
        'Bad Gateway',
        '<h1>',
    ];

    protected User $owner;
    protected ScriptedPlaidTransport $plaid;
    protected ?PlaidStandInServer $server = null;
    protected ?RecordingBroadcaster $recorder = null;
    protected ?RecordingMultiChain $bridge = null;
    protected string $itemId = '';
    protected Carbon $t0;

    /** @var list<string> */
    protected array $logged = [];

    protected function setUpRecurringLink(): void
    {
        $this->t0 = Carbon::parse(self::T0);
        $this->travelTo($this->t0);
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        config([
            'plaid-integration.recurring_http_timeout_seconds'         => 1,
            'plaid-integration.recurring_http_connect_timeout_seconds' => 1,
        ]);
        $this->itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->held());
        $this->server = $this->startPlaidStandIn();
    }

    /** @return list<array> */
    protected function held(): array
    {
        return [
            PlaidResponses::transaction('txn-held-1', 'acc-1', amount: 12, date: '2026-10-01', name: 'HELD ONE'),
            PlaidResponses::transaction('txn-held-2', 'acc-1', amount: 12, date: '2026-11-01', name: 'HELD TWO'),
        ];
    }

    protected function changedRow(int $n): array
    {
        return PlaidResponses::transaction('txn-new-'.$n, 'acc-1', amount: 3, date: '2026-12-01', name: 'NEW '.$n);
    }

    // ------------------------------------------------------------ stand-in

    /** Bind the real Guzzle client aimed at the stand-in. */
    protected function bindStandIn(float $timeoutSeconds = 1.0): void
    {
        $this->server->bind($this->app, $timeoutSeconds);
    }

    /** The stand-in answers the streams request with a Plaid-shaped success (its three default streams, naming the held transactions). */
    protected function standInSuccess(array $options = []): void
    {
        $this->server->scriptFor(self::STREAMS_PATH, ['mode' => 'recurring_streams', 'transaction_ids' => ['txn-held-1', 'txn-held-2']] + $options);
        $this->bindStandIn();
    }

    /** Bind the stand-in answering the streams request as a case says (a refused port when the case has no behaviour). */
    protected function bindFailure(array $case): void
    {
        if ($case['behaviour'] === null) {
            PlaidStandInServer::bindRefused($this->app);

            return;
        }
        $this->server->scriptFor(self::STREAMS_PATH, $case['behaviour']);
        $this->bindStandIn((float) ($case['timeout'] ?? 1.0));
    }

    /** @return list<array> the requests the stand-in has seen for /transactions/recurring/get */
    protected function standInStreamRequests(): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::STREAMS_PATH));
    }

    /** The stand-in's own answer carried the text the test looks for (the echo of the request's secret). */
    protected function assertStandInAnswerCarriedTheText(array $case): void
    {
        $mode = $case['behaviour']['mode'] ?? '';
        if (!in_array($mode, ['plaid_error', 'rate_limited', 'html_502'], true)) {
            return;
        }
        $this->assertStringContainsString(self::SENTINEL_SECRET, (string) $this->server->lastResponseBody(), 'premise: Plaid\'s own answer carried the secret the test looks for');
    }

    /**
     * A download of $itemId that brings $added, through the production enqueue
     * path and a real worker, against the stand-in.
     *
     * @param list<array> $added
     */
    protected function downloadViaStandIn(string $itemId, array $added, string $cursor): void
    {
        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(added: $added, nextCursor: $cursor)['body']]);
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet($this->twoAccounts())['body']]);
        $this->bindStandIn();
        $this->requestSync($itemId);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------- observe

    /** Observers for what could leak: broadcasts, the bridge and every log line. */
    protected function observe(): void
    {
        $this->recorder = $this->recordBroadcasts();
        $this->bridge = $this->enableRecordingBridge();
        $this->logged = [];
        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
    }

    /** @return list<array> the payloads broadcast as $event, optionally only those naming $itemId */
    protected function broadcastsOf(string $event, ?string $itemId = null): array
    {
        $payloads = $this->recorder->payloadsFor($event);

        return array_values(array_filter($payloads, function (array $payload) use ($itemId) {
            if ($itemId === null) {
                return true;
            }
            $this->assertTrue(array_key_exists('item_id', $payload) || array_key_exists('id', $payload), 'a payload names its link');

            return ($payload['item_id'] ?? $payload['id']) === $itemId;
        }));
    }

    // ----------------------------------------------------------- snapshots

    /** @return list<array> every row of $table as stored, ordered by id, for byte-identical comparisons */
    protected function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** Every row of the link as stored (sync state, secret, link). */
    protected function linkSnapshot(?string $itemId = null): array
    {
        $itemId ??= $this->itemId;
        $row = fn (string $table, string $key) => ($r = DB::table($table)->where($key, $itemId)->first()) === null ? null : (array) $r;

        return [
            'sync_state' => $row('plaid_item_sync_states', 'plaid_item_id'),
            'secret'     => $row('plaid_item_secrets', 'plaid_item_id'),
            'item'       => $row('plaid_items', 'id'),
        ];
    }

    protected function checkRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId ?? $this->itemId)->first();
    }

    protected function memoRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_action_memos')->where('plaid_item_id', $itemId ?? $this->itemId)->where('action', 'recurring_streams')->first();
    }

    protected function secretCount(?string $itemId = null): int
    {
        return PlaidItemSecret::withTrashed()->where('plaid_item_id', $itemId ?? $this->itemId)->count();
    }

    /** @return array<string, array> GET /recurring's links keyed by item id */
    protected function linkViews(): array
    {
        $views = [];
        foreach ($this->recurringList($this->owner)->assertOk()->json('links') as $link) {
            $this->assertSame(self::LINK_KEYS, array_keys($link), 'exactly the keys of API\'s RecurringLink');
            $views[$link['item_id']] = $link;
        }

        return $views;
    }

    protected static function zulu(Carbon $at): string
    {
        return $at->copy()->toIso8601ZuluString();
    }

    // --------------------------------------------------------------- leaks

    /**
     * Every surface a secret or a piece of Plaid's own text could reach, as
     * (surface name => text).
     *
     * @param array<string, string> $extra more named texts (response bodies, the assistant's answer)
     * @return array<string, string>
     */
    protected function recurringSurfaces(array $extra = []): array
    {
        $surfaces = [];
        foreach (['plaid_credentials', 'plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions',
            'plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_action_memos', 'jobs', 'failed_jobs', 'cache'] as $table) {
            $surfaces["table {$table}"] = (string) json_encode(DB::table($table)->get());
        }
        $list = $this->recurringList($this->owner)->assertOk();
        $surfaces['GET /recurring'] = (string) $list->getContent();
        foreach ($list->json('data') as $stream) {
            $surfaces['GET /recurring/'.$stream['id']] = (string) $this->recurringDetail($this->owner, $stream['id'])->assertOk()->getContent();
        }
        $surfaces['GET /items'] = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->getContent();
        if ($this->recorder !== null) {
            $surfaces['broadcasts'] = (string) json_encode($this->recorder->broadcasts);
        }
        if ($this->bridge !== null) {
            $surfaces['bridge'] = $this->bridge->allPayloadText();
        }
        $surfaces['log'] = implode("\n", $this->logged);

        return $extra + $surfaces;
    }

    protected function assertNothingForbidden(array $surfaces): void
    {
        foreach ($surfaces as $where => $text) {
            foreach (self::FORBIDDEN_TEXT as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$where} carries: {$needle}");
            }
        }
    }

    /** Every stored text column of the recurring rows within its bound (data-model.md). */
    protected function assertRecurringColumnsWithinBounds(): void
    {
        $bounds = [
            'plaid_recurring_checks' => ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64],
            'plaid_action_memos'     => ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64],
            'plaid_item_sync_states' => ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255],
            'plaid_recurring_streams' => [
                'plaid_stream_id' => 64, 'direction' => 8, 'description' => 512, 'merchant_name' => 255, 'frequency' => 16,
                'category_primary' => 128, 'category_detailed' => 128, 'average_currency_code' => 16, 'last_currency_code' => 16,
                'plaid_status' => 24, 'end_reason' => 16,
            ],
        ];
        foreach ($bounds as $table => $columns) {
            foreach (DB::table($table)->get() as $row) {
                foreach ($columns as $column => $max) {
                    $value = $row->{$column} ?? null;
                    if ($value !== null) {
                        $this->assertLessThanOrEqual($max, mb_strlen((string) $value), "{$table}.{$column} fits its column ({$max})");
                    }
                }
            }
        }
    }
}
