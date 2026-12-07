<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\ApiManager;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\RecordingMultiChain;
use Tests\Support\StatementCases;

/**
 * Helpers for the statements failure and secrets tests. The link is made the
 * way a user makes it (POST /items and its queued download against the
 * scripted transport, consent recorded, the closed account closed by a real
 * accounts update); every Plaid answer to /statements/list,
 * /statements/refresh and /statements/download, and every later download of
 * the link, is then produced by the package's real Guzzle client talking to
 * the local Plaid stand-in (tests/Support/bin/plaid-stand-in.php). The commands
 * under test are the real `plaid:check-statements` and the queued download
 * job run by a real worker.
 *
 * For a Tests\TestCase. Brings RefreshesStatements (and with it
 * DownloadsStatements and ChecksStatements) along.
 */
trait FailsStatements
{
    use RefreshesStatements, GeneratesApiDescription;

    protected const CHECKING = 'acc-checking';

    protected const SAVINGS = 'acc-savings';

    /** Text that must appear nowhere the owner, a peer, a log or the bridge could read it. */
    protected const FORBIDDEN_TEXT = [
        self::SENTINEL_SECRET,
        self::SENTINEL_ACCESS_TOKEN,
        self::SENTINEL_CLIENT_ID,
        'Plaid stand-in rejected',
        'The login details of this item have changed',
        StatementCases::DISPLAY,
        '<html',
        'Bad Gateway',
        '<h1>',
        'req-standin',
        'documentation_url',
        'PPPPPPPPPPPPPPPP',
    ];

    /** Keys a read answer, an announcement or the assistant never carries. */
    protected const NEVER_SHOWN_KEYS = [
        '"file_name"', '"attempt_id"', '"download_attempt_id"', '"error_message"', '"display_message"', '"request_id"',
        '"plaid_statement_id"', '"statement_id"', '"access_token"', '"secret"',
    ];

    /** Every column of the rows a check, a download or a consent step writes, with its bound. */
    protected const COLUMN_BOUNDS = [
        'plaid_statement_checks'    => ['state' => 16, 'outcome' => 16, 'message' => 255, 'recent_requests' => 255, 'refresh_outcome' => 16],
        'plaid_statement_downloads' => ['outcome' => 16, 'message' => 255, 'file_name' => 41],
        'plaid_statements'          => ['plaid_statement_id' => 128, 'document_state' => 24],
        'plaid_action_memos'        => ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64],
        'plaid_item_sync_states'    => ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255],
        'plaid_consent_steps'       => ['product' => 32, 'state' => 16, 'outcome' => 24, 'last_error_code' => 64],
        'plaid_product_refusals'    => ['key_fingerprint' => 64, 'product' => 32, 'last_error_code' => 64],
        'plaid_items'               => ['consented_products' => 255],
    ];

    protected string $itemId = '';

    protected ?RecordingBroadcaster $recorder = null;

    protected ?RecordingMultiChain $bridge = null;

    /** @var list<string> */
    protected array $logged = [];

    /**
     * A consenting link whose stand-in lists two statements: the checking
     * account's, 60 days old (stale, so a later check owes a refresh), and the
     * savings account's, 2 days old (only the first when $second is false).
     * Nothing has been listed yet.
     */
    protected function setUpFailLink(bool $second = true): void
    {
        $this->setUpRefresh();
        $this->itemId = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking-old', Carbon::now()->subDays(60)->toDateString());
        if ($second) {
            $this->addStatement(self::SAVINGS, 'stmt-savings-new', Carbon::now()->subDays(2)->toDateString());
        }
    }

    /** The first check at T0, its two downloads, and the premises that they were stored. */
    protected function firstSuccessfulCheck(): void
    {
        $this->at(0);
        $this->runStatementDownloads();
        $this->assertSame(1, $this->listsAsked(), 'premise: one list reached the stand-in');
        $this->assertSame('ok', $this->checkRowOf($this->itemId)['outcome'], 'premise: the first list was recorded');
        $this->assertSame(['stmt-checking-old', 'stmt-savings-new'], $this->plaidIdsInState('stored'), 'premise: both documents are stored');
        $this->assertSame(0, $this->refreshesAsked(), 'premise: a first check asks for no refresh');
    }

    /**
     * Answer the next calls to $path as a case says: its behaviour, or, for a
     * refused port, a real refused connection through the real client for
     * that path only. The client's time limit is the case's own.
     */
    protected function bindFailure(string $path, array $case, array $else): void
    {
        $this->server->scriptFor($path, $case['behaviour'] ?? $else);
        $this->server->bind($this->app, (float) ($case['timeout'] ?? 2.0));
        if ($case['behaviour'] === null) {
            $this->refuseConnectionsTo($path);
        }
    }

    protected function bindListFailure(array $case): void
    {
        $this->bindFailure(self::STATEMENTS_LIST_PATH, $case, $this->okList());
    }

    protected function bindRefreshFailure(array $case): void
    {
        $this->bindFailure(self::STATEMENTS_REFRESH_PATH, $case, ['mode' => 'statements_refresh']);
    }

    protected function bindDownloadFailure(array $case): void
    {
        $this->bindFailure(self::STATEMENTS_DOWNLOAD_PATH, $case, ['mode' => 'statement_pdf']);
    }

    /** Every request of the bound client for $path goes to a port nothing listens on (a real refused connection). */
    protected function refuseConnectionsTo(string $path): void
    {
        $dead = $this->deadPort();
        $stack = $this->app->make(\GuzzleHttp\Client::class)->getConfig('handler');
        $this->assertInstanceOf(HandlerStack::class, $stack, 'premise: the bound client has a handler stack');
        $stack->push(Middleware::mapRequest(function (RequestInterface $request) use ($path, $dead) {
            return $request->getUri()->getPath() === $path ? $request->withUri($request->getUri()->withPort($dead)) : $request;
        }), 'refuse-'.$path);
    }

    private function deadPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) strrchr($name, ':'), 1);
    }

    /** @return list<array> the requests the stand-in has seen for $path */
    protected function standInRequestsFor(string $path): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === $path));
    }

    protected function downloadsAsked(): int
    {
        return count($this->standInRequestsFor(self::STATEMENTS_DOWNLOAD_PATH));
    }

    /** Plaid's own answer carried the text the test looks for (the echo of the request's secret). */
    protected function assertStandInAnswerCarriedTheText(array $case, string $path): void
    {
        $mode = $case['behaviour']['mode'] ?? '';
        if (!in_array($mode, ['plaid_error', 'plaid_error_padded', 'rate_limited', 'html_502'], true)) {
            return;
        }
        $requests = $this->standInRequestsFor($path);
        $this->assertNotEmpty($requests, "premise: the stand-in saw a request for {$path}");
        $body = (string) end($requests)['response'];
        $this->assertStringContainsString(self::SENTINEL_SECRET, $body, "premise: Plaid's own answer carried the secret the test looks for");
        if ($mode === 'plaid_error') {
            $this->assertStringContainsString(trim(StatementCases::DISPLAY), $body, "premise: Plaid's own answer carried its display message");
        }
    }

    /** The link's own ordinary download, through the production enqueue path and a real worker, against the stand-in. */
    protected function downloadViaStandIn(string $itemId, string $cursor): void
    {
        $accounts = array_values(array_filter(PlaidResponses::statementAccountList(), fn (array $a) => $a['account_id'] !== 'acc-closed'));
        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: $cursor, updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet($accounts)['body']]);
        $this->server->bind($this->app, 2.0);
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing else is queued');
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

    /** @return list<array> every row of $table as stored, ordered by id */
    protected function rows(string $table, string $order = 'id'): array
    {
        return DB::table($table)->orderBy($order)->get()->map(fn ($r) => (array) $r)->all();
    }

    /** The statement rows, the download rows and the store listing: what a failed answer must leave as it was. */
    protected function storedStatementData(): array
    {
        return [
            'statements' => $this->rows('plaid_statements'),
            'downloads'  => $this->rows('plaid_statement_downloads', 'statement_id'),
            'store'      => $this->storeListing(),
        ];
    }

    protected function memoRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_action_memos')->where('plaid_item_id', $itemId ?? $this->itemId)->where('action', 'statements')->first();
    }

    protected function retryAtOf(object $memo): int
    {
        return Carbon::parse((string) $memo->retry_at)->getTimestamp();
    }

    protected function secretCount(?string $itemId = null): int
    {
        return \ClarionApp\PlaidIntegration\Models\PlaidItemSecret::withTrashed()->where('plaid_item_id', $itemId ?? $this->itemId)->count();
    }

    /** The link's sync state as a download writes it (status, reason, message and retry schedule), and its secret. */
    protected function problemOf(string $itemId): array
    {
        $state = \ClarionApp\PlaidIntegration\Models\PlaidItemSyncState::where('plaid_item_id', $itemId)->sole();

        return [
            'status' => $state->status, 'attention_reason' => $state->attention_reason, 'last_error_code' => $state->last_error_code,
            'last_error_message' => $state->last_error_message, 'retry_count' => $state->retry_count, 'next_retry_at' => $state->next_retry_at,
            'secrets' => $this->secretCount($itemId),
        ];
    }

    /** The link's `statements` object as GET /items shows it, with exactly the keys of the contract. */
    protected function statementsView(?string $itemId = null): array
    {
        $item = $this->statementLinkOf($this->owner, $itemId ?? $this->itemId);
        $this->assertArrayHasKey('statements', $item, 'the link carries a statements object');
        $view = $item['statements'];
        $this->assertSame(
            ['state', 'reason', 'message', 'checked_at', 'last_stored_at', 'next_check_at', 'downloading', 'consent_offered'],
            array_keys($view),
            "exactly the keys of API's StatementStatus"
        );

        return $view;
    }

    /** The link's entry of GET /statements (links[]), asserted to exist. */
    protected function statementsScreenLink(?string $itemId = null): array
    {
        $json = $this->listStatements($this->owner, allowEmpty: true);
        foreach ($json['links'] ?? [] as $link) {
            if (($link['item_id'] ?? null) === ($itemId ?? $this->itemId)) {
                return $link;
            }
        }
        $this->fail('GET /statements lists no link entry for '.($itemId ?? $this->itemId));
    }

    /** The document block of a statement of the checking or savings account, as GET /statements shows it. */
    protected function documentBlockOf(string $plaidAccountId, string $plaidStatementId): array
    {
        $id = \ClarionApp\PlaidIntegration\Support\DeterministicId::statement((string) $this->owner->id, $plaidStatementId);
        $entry = $this->statementAccountIn($this->listStatements($this->owner), $this->owner, $plaidAccountId);
        foreach ($entry['statements'] as $statement) {
            if ($statement['id'] === $id) {
                return $statement['document'];
            }
        }
        $this->fail("GET /statements lists no statement {$plaidStatementId}");
    }

    protected static function zulu(Carbon $at): string
    {
        return $at->copy()->toIso8601ZuluString();
    }

    // --------------------------------------------------------------- leaks

    /** What the assistant reads: the operation's own path. */
    protected function assistantAnswer(string $operation, ?string $itemId = null): string
    {
        $details = (array) ApiManager::getOperationDetails($operation);
        $this->assertNotEmpty($details, "the assistant has {$operation}");
        $path = (string) $details['path'];
        if ($itemId !== null) {
            $path = (string) preg_replace('/\{[^}]+\}/', $itemId, $path);
        }

        return (string) $this->actingAs($this->owner, 'api')->getJson('/api'.$path)->assertOk()->getContent();
    }

    /**
     * Every surface a secret or a piece of Plaid's own text could reach, as
     * (surface name => text).
     *
     * @param array<string, string> $extra more named texts (response bodies)
     * @return array<string, string>
     */
    protected function statementSurfaces(array $extra = []): array
    {
        $surfaces = [];
        foreach (['plaid_credentials', 'plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions',
            'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
            'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals', 'jobs', 'failed_jobs', 'cache'] as $table) {
            $surfaces["table {$table}"] = (string) json_encode(DB::table($table)->get());
        }
        $surfaces['GET /items'] = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->getContent();
        $surfaces['GET /items/{id}'] = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk()->getContent();
        $surfaces['GET /statements'] = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/statements'))->assertOk()->getContent();
        $surfaces['GET /transactions'] = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent();
        $surfaces['assistant links.list'] = $this->assistantAnswer('plaidIntegration.links.list');
        $surfaces['assistant links.show'] = $this->assistantAnswer('plaidIntegration.links.show', $this->itemId);
        if ($this->recorder !== null) {
            $surfaces['broadcasts'] = (string) json_encode($this->recorder->broadcasts);
        }
        if ($this->bridge !== null) {
            $surfaces['bridge'] = $this->bridge->allPayloadText();
        }
        $surfaces['log'] = implode("\n", $this->logged);
        $surfaces['store file names'] = implode("\n", array_keys($this->storeListing()));

        return $extra + $surfaces;
    }

    protected function assertNothingForbidden(array $surfaces): void
    {
        foreach ($surfaces as $where => $text) {
            foreach (array_merge(self::FORBIDDEN_TEXT, StatementCases::NEVER_KEPT_VALUES) as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$where} carries: {$needle}");
            }
        }
        foreach ($surfaces as $where => $text) {
            if (str_starts_with($where, 'GET ') || $where === 'broadcasts' || str_starts_with($where, 'assistant')) {
                foreach (self::NEVER_SHOWN_KEYS as $key) {
                    $this->assertStringNotContainsString($key, $text, "{$where} carries the key {$key}");
                }
            }
        }
    }

    /** Every stored text column of the rows these features write within its bound. */
    protected function assertColumnsWithinBounds(): void
    {
        foreach (self::COLUMN_BOUNDS as $table => $columns) {
            foreach (DB::table($table)->get() as $row) {
                foreach ($columns as $column => $max) {
                    $this->assertTrue(property_exists($row, $column), "{$table}.{$column} exists");
                    $value = $row->{$column};
                    if ($value !== null) {
                        $this->assertLessThanOrEqual($max, mb_strlen((string) $value), "{$table}.{$column} fits its column ({$max})");
                    }
                }
            }
        }
    }
}
