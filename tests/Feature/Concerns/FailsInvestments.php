<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\ApiManager;
use ClarionApp\Backend\Models\User;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\InvestmentCases;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Helpers for the investment failure and secrets tests. The link is made
 * through POST /items and its queued download against the scripted transport;
 * every Plaid answer to /investments/holdings/get and
 * /investments/transactions/get, and every later download of the link, is then
 * produced by the package's real Guzzle client talking to the local Plaid
 * stand-in (tests/Support/bin/plaid-stand-in.php). The command under test is
 * the real `plaid:check-investments`.
 *
 * For a Tests\TestCase. The link is made by setUpInvestmentLink(): a
 * brokerage, a 401k, a crypto, a checking and a card account, history
 * complete, consent recorded, never asked.
 */
trait FailsInvestments
{
    use ChecksInvestments, GeneratesApiDescription;

    protected const T0 = '2026-12-06 09:00:00';

    protected const TODAY = '2026-12-06';

    protected const DAY = 86400;

    /** Text that must appear nowhere the owner, a peer, a log or the bridge could read it. */
    protected const FORBIDDEN_TEXT = [
        self::SENTINEL_SECRET,
        self::SENTINEL_ACCESS_TOKEN,
        self::SENTINEL_CLIENT_ID,
        'Plaid stand-in rejected',
        'The login details of this item have changed',
        InvestmentCases::DISPLAY,
        '<html',
        'Bad Gateway',
        '<h1>',
        'req-standin',
        'documentation_url',
    ];

    /** Keys the answer carries that are never kept (FR-032), as they would appear in a JSON body. */
    protected const NEVER_KEPT_KEYS = [
        '"isin"', '"cusip"', '"sedol"', '"institution_security_id"', '"proxy_security_id"', '"figi"', '"cfi_code"',
        '"market_identifier_code"', '"sector"', '"industry"', '"option_contract"', '"fixed_income"', '"tax_lots"',
        '"vested_quantity"', '"vested_value"', '"cancel_transaction_id"', '"is_cash_equivalent"', '"error_message"',
        '"display_message"', '"request_id"',
    ];

    /** Every column of the rows a check writes, with its bound. */
    protected const COLUMN_BOUNDS = [
        'plaid_investment_checks' => ['state' => 16, 'outcome' => 24, 'holdings_outcome' => 16, 'transactions_outcome' => 16, 'failed_part' => 16, 'message' => 255, 'last_error_code' => 64, 'recent_requests' => 64],
        'plaid_action_memos'      => ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64],
        'plaid_item_sync_states'  => ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255],
        'plaid_consent_steps'     => ['product' => 32, 'state' => 16, 'outcome' => 24, 'last_error_code' => 64],
        'plaid_product_refusals'  => ['key_fingerprint' => 64, 'product' => 32, 'last_error_code' => 64],
        'plaid_items'             => ['consented_products' => 255],
        'plaid_securities'        => ['plaid_security_id' => 64, 'name' => 255, 'ticker_symbol' => 32, 'type' => 32, 'currency_code' => 16],
        'plaid_investment_transactions' => ['plaid_investment_transaction_id' => 64, 'type' => 16, 'subtype' => 48, 'name' => 255, 'currency_code' => 16],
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

    protected function setUpInvestmentLink(bool $consented = true): void
    {
        $this->t0 = Carbon::parse(self::T0);
        $this->travelTo($this->t0);
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        if ($consented) {
            $this->recordInvestmentConsent([$this->itemId]);
        }
        $this->server = $this->startPlaidStandIn();
        $this->scriptDownloads();
    }

    /** The stand-in answers the link's own downloads (the ordinary transactions and its accounts). */
    protected function scriptDownloads(string $cursor = 'cursor-fail'): void
    {
        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: $cursor, updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet(PlaidResponses::investmentAccountList())['body']]);
    }

    protected function bindStandIn(float $timeoutSeconds = 1.0): void
    {
        $this->server->bind($this->app, $timeoutSeconds);
    }

    /** One page of `$total` investment transactions, anchored on a fixed day so a second answer repeats the first. */
    protected function transactionsAnswer(int $total = 30): array
    {
        return ['mode' => 'investment_transactions', 'anchor' => self::TODAY, 'total' => $total];
    }

    /** The stand-in answers both requests with its Plaid-shaped success. */
    protected function standInSuccess(int $total = 30, array $holdings = []): void
    {
        $this->server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings'] + $holdings);
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, $this->transactionsAnswer($total));
        $this->bindStandIn();
    }

    /**
     * Bind the stand-in answering the HOLDINGS request as a case says and the
     * transactions request with its success. A refused port is a real refused
     * connection for the holdings request only.
     */
    protected function bindHoldingsFailure(array $case, int $total = 30): void
    {
        $this->server->scriptFor(self::HOLDINGS_PATH, $case['behaviour'] ?? ['mode' => 'investment_holdings']);
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, $this->transactionsAnswer($total));
        $this->bindStandIn((float) ($case['timeout'] ?? 1.0));
        if ($case['behaviour'] === null) {
            $this->refuseConnectionsTo(self::HOLDINGS_PATH);
        }
    }

    /**
     * Bind the stand-in answering holdings with its success and the
     * transactions request as a case says on page $page (the pages before it
     * succeed; a total above 1,000 makes three pages of 500).
     */
    protected function bindTransactionsFailure(array $case, int $page = 1, int $total = 1200): void
    {
        $this->server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings']);
        $ok = $this->transactionsAnswer($total);
        $failure = $case['behaviour'] ?? $ok;
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, ...array_merge(array_fill(0, $page - 1, $ok), [$failure]));
        $this->bindStandIn((float) ($case['timeout'] ?? 1.0));
        if ($case['behaviour'] === null) {
            $this->refuseConnectionsTo(self::INVESTMENT_TRANSACTIONS_PATH, $page);
        }
    }

    /**
     * From its $fromCall-th request on, send the bound client's requests for
     * $path to a port nothing listens on: a real refused connection through
     * the real client, for one request only.
     */
    protected function refuseConnectionsTo(string $path, int $fromCall = 1): void
    {
        $dead = $this->deadPort();
        $stack = $this->app->make(\GuzzleHttp\Client::class)->getConfig('handler');
        $this->assertInstanceOf(HandlerStack::class, $stack, 'premise: the bound client has a handler stack');
        $calls = 0;
        $stack->push(Middleware::mapRequest(function (RequestInterface $request) use ($path, $fromCall, $dead, &$calls) {
            if ($request->getUri()->getPath() !== $path || ++$calls < $fromCall) {
                return $request;
            }

            return $request->withUri($request->getUri()->withPort($dead));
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

    protected function holdingsAsked(): int
    {
        return count($this->standInRequestsFor(self::HOLDINGS_PATH));
    }

    protected function pagesAsked(): int
    {
        return count($this->standInRequestsFor(self::INVESTMENT_TRANSACTIONS_PATH));
    }

    /** Plaid's own answer carried the text the test looks for (the echo of the request's secret). */
    protected function assertStandInAnswerCarriedTheText(array $case, string $path): void
    {
        $mode = $case['behaviour']['mode'] ?? '';
        if (!in_array($mode, ['plaid_error', 'rate_limited', 'html_502'], true)) {
            return;
        }
        $requests = $this->standInRequestsFor($path);
        $this->assertNotEmpty($requests, "premise: the stand-in saw a request for {$path}");
        $body = (string) end($requests)['response'];
        $this->assertStringContainsString(self::SENTINEL_SECRET, $body, 'premise: Plaid\'s own answer carried the secret the test looks for');
        if ($mode === 'plaid_error') {
            $this->assertStringContainsString(trim(InvestmentCases::DISPLAY), $body, 'premise: Plaid\'s own answer carried its display message');
        }
    }

    /**
     * A download of $itemId that brings nothing new, through the production
     * enqueue path and a real worker, against the stand-in.
     */
    protected function downloadViaStandIn(string $itemId, string $cursor): void
    {
        $this->scriptDownloads($cursor);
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

    /** The holdings, receipts, transactions and securities of every link, as stored. */
    protected function investmentRows(): array
    {
        $rows = [];
        foreach (['plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions', 'plaid_securities', 'plaid_liabilities'] as $table) {
            $rows[$table] = $this->rows($table);
        }

        return $rows;
    }

    /** Stored rows of $table without the columns that name when they were last written. */
    protected function withoutTimes(array $rows, array $columns = ['created_at', 'updated_at']): array
    {
        return array_map(fn (array $row) => array_diff_key($row, array_flip($columns)), $rows);
    }

    protected function checkRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId ?? $this->itemId)->first();
    }

    protected function memoRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_action_memos')->where('plaid_item_id', $itemId ?? $this->itemId)->where('action', 'investments')->first();
    }

    protected function recordOf(string $itemId): array
    {
        $row = DB::table('plaid_items')->where('id', $itemId)->first(['consented_products', 'consented_products_at']);

        return [$row->consented_products, $row->consented_products_at];
    }

    protected function secretCount(?string $itemId = null): int
    {
        return \ClarionApp\PlaidIntegration\Models\PlaidItemSecret::withTrashed()->where('plaid_item_id', $itemId ?? $this->itemId)->count();
    }

    /** The `investments` object GET /items shows for a link, with exactly the keys of the contract. */
    protected function investmentView(?string $itemId = null): array
    {
        $item = $this->investmentLinkOf($this->owner, $itemId ?? $this->itemId);
        $this->assertArrayHasKey('investments', $item, 'the link carries an investments object');
        $view = $item['investments'];
        $this->assertSame(
            ['state', 'reason', 'failed_part', 'message', 'holdings_received_at', 'transactions_received_at', 'checked_at', 'next_check_at', 'consent_offered'],
            array_keys($view),
            'exactly the keys of API\'s InvestmentStatus'
        );

        return $view;
    }

    /** The link's entry of GET /investments (links[]), asserted to exist. */
    protected function investmentsScreenLink(?string $itemId = null): array
    {
        $json = $this->listInvestments($this->owner, allowEmpty: true);
        foreach ($json['links'] ?? [] as $link) {
            if (($link['item_id'] ?? null) === ($itemId ?? $this->itemId)) {
                return $link;
            }
        }
        $this->fail('GET /investments lists no link entry for '.($itemId ?? $this->itemId));
    }

    protected static function zulu(Carbon $at): string
    {
        return $at->copy()->toIso8601ZuluString();
    }

    protected function itemsBody(): string
    {
        return (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->getContent();
    }

    protected function investmentsBody(): string
    {
        return (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/investments'))->assertOk()->getContent();
    }

    protected function transactionsBody(): string
    {
        return (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent();
    }

    /** The first check of the link at $at, with Plaid answering with its success. Asserts it stored detail. */
    protected function firstSuccessfulCheck(int $total = 30): void
    {
        $this->standInSuccess($total);
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->holdingsAsked(), 'premise: one holdings request reached the stand-in');
        $this->assertSame(1, $this->pagesAsked(), 'premise: one transactions page reached the stand-in');
        $this->assertSame('ok', $this->checkRow()->outcome, 'premise: the first answer was stored');
        $this->assertNotEmpty(DB::table('plaid_investment_accounts')->get(), 'premise: holdings are stored');
        $this->assertSame($total, DB::table('plaid_investment_transactions')->count(), 'premise: every investment transaction is stored');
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
     * Every surface a secret, a piece of Plaid's own text or a field that is
     * never kept could reach, as (surface name => text).
     *
     * @param array<string, string> $extra more named texts (response bodies)
     * @return array<string, string>
     */
    protected function investmentSurfaces(array $extra = []): array
    {
        $surfaces = [];
        foreach (['plaid_credentials', 'plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions',
            'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions', 'plaid_investment_checks',
            'plaid_investment_owner_locks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals', 'jobs', 'failed_jobs', 'cache'] as $table) {
            $surfaces["table {$table}"] = (string) json_encode(DB::table($table)->get());
        }
        $surfaces['GET /items'] = $this->itemsBody();
        $surfaces['GET /items/{id}'] = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk()->getContent();
        $surfaces['GET /investments'] = $this->investmentsBody();
        $surfaces['GET /transactions'] = $this->transactionsBody();
        foreach (DB::table('plaid_accounts')->where('plaid_item_id', $this->itemId)->where('type', 'investment')->get() as $account) {
            $surfaces['GET /investments/transactions '.$account->plaid_account_id] = (string) $this->actingAs($this->owner, 'api')
                ->getJson($this->api('/investments/transactions').'?account_id='.$account->id)->assertOk()->getContent();
        }
        $surfaces['assistant links.list'] = $this->assistantAnswer('plaidIntegration.links.list');
        $surfaces['assistant links.show'] = $this->assistantAnswer('plaidIntegration.links.show', $this->itemId);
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
            foreach (array_merge(self::FORBIDDEN_TEXT, InvestmentCases::NEVER_KEPT_VALUES) as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$where} carries: {$needle}");
            }
        }
        foreach ($surfaces as $where => $text) {
            if (str_starts_with($where, 'GET ') || $where === 'broadcasts' || $where === 'bridge' || str_starts_with($where, 'assistant')) {
                foreach (self::NEVER_KEPT_KEYS as $key) {
                    $this->assertStringNotContainsString($key, $text, "{$where} carries the key {$key}");
                }
            }
        }
    }

    /** Every stored text column of the investment rows within its bound (data-model.md). */
    protected function assertInvestmentColumnsWithinBounds(): void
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
