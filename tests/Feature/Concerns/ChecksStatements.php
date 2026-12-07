<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links and scripted answers for the statements tests. Links are made the way
 * a user makes them (POST /items, then the queued download run by a real
 * worker); successes of /statements/list and /statements/download are
 * scripted at the HTTP transport, every failure comes from the stand-in
 * through the real client, and the commands under test are the real
 * `plaid:check-statements` and the queued download job.
 *
 * Every helper that selects rows asserts inside itself that each part it
 * returns is not empty, unless the caller passes `allowEmpty: true`: a filter
 * on a column that does not exist, or an id that is not the link's, then turns
 * the test red instead of returning an empty list that compares equal to an
 * empty list.
 *
 * For a Tests\TestCase. A class that also uses ChecksInvestments or
 * ChecksLiabilities must resolve the one name each defines (`linkSnapshot`)
 * with `insteadof`.
 */
trait ChecksStatements
{
    use ChecksHealth;

    protected const STATEMENTS_LIST_PATH = '/statements/list';

    protected const STATEMENTS_REFRESH_PATH = '/statements/refresh';

    protected const STATEMENTS_DOWNLOAD_PATH = '/statements/download';

    /** @var list<array{path: string, at: int}> the clock at each answered statements request, in order */
    protected array $statementRequestLog = [];

    /**
     * A link with a checking, a savings, a card, a closed-checking, a
     * brokerage and a loan account (PlaidResponses::statementAccounts()),
     * made through POST /items and its queued first download. With
     * $historyComplete false the download ends at INITIAL_UPDATE_COMPLETE.
     * Returns the link's id.
     */
    protected function linkWithStatementAccounts(User $user, ScriptedPlaidTransport $plaid, bool $historyComplete = true): string
    {
        $specs = [
            ['id' => 'acc-checking', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking'],
            ['id' => 'acc-savings', 'mask' => '1111', 'type' => 'depository', 'subtype' => 'savings'],
            ['id' => 'acc-card', 'mask' => '4444', 'type' => 'credit', 'subtype' => 'credit card'],
            ['id' => 'acc-closed', 'mask' => '2222', 'type' => 'depository', 'subtype' => 'checking'],
            ['id' => 'acc-brokerage', 'mask' => '8801', 'type' => 'investment', 'subtype' => 'brokerage'],
            ['id' => 'acc-loan', 'mask' => '9901', 'type' => 'loan', 'subtype' => 'student'],
        ];

        $response = $this->postItem($user, $plaid, $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', $specs));
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-stmt-1', 'acc-checking')],
                nextCursor: 'cursor-stmt-1',
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], PlaidResponses::statementAccountList());

        return $itemId;
    }

    /**
     * Let a health check record that the link consented to $products: routes
     * /item/get with the consented products and /institutions/get_by_id with
     * the institution's products, runs `plaid:check-health` and, when the
     * poll is not yet due, moves time past its interval first.
     *
     * @param list<string> $products
     * @param list<string> $institutionProducts
     */
    protected function grantStatementsByHealthCheck(
        ScriptedPlaidTransport $plaid,
        array $products = ['statements', 'transactions'],
        array $institutionProducts = ['statements', 'transactions'],
    ): void {
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            consentedProducts: $products,
        ));
        $plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(products: $institutionProducts));

        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }

        $this->runHealthCheck();
    }

    /**
     * A link of $user's, made through POST /items with its own accounts,
     * token and mask, and its queued first download. $accounts is a list of
     * [suffix, type, subtype]; the first account carries the one
     * transaction. Returns the link's id.
     *
     * @param list<array{0: string, 1: string, 2: string}> $accounts
     */
    protected function linkStatementsLink(User $user, ScriptedPlaidTransport $plaid, string $key, array $accounts = [['checking', 'depository', 'checking']], bool $historyComplete = true): string
    {
        $specs = [];
        $list = [];
        foreach ($accounts as [$suffix, $type, $subtype]) {
            $id = 'acc-'.$key.'-'.$suffix;
            $mask = $this->maskFor($key.'-'.$suffix);
            $specs[] = ['id' => $id, 'mask' => $mask, 'type' => $type, 'subtype' => $subtype];
            $list[] = PlaidResponses::account($id, name: 'Fixture '.$suffix, mask: $mask, type: $type, subtype: $subtype);
        }

        $response = $this->postItem(
            $user,
            $plaid,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', $specs, 'public-sandbox-'.$key),
            'item-'.$key,
            $this->accessTokenFor($key),
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key, $specs[0]['id'])],
                nextCursor: 'cursor-'.$key,
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], $list);

        return $itemId;
    }

    /**
     * Record that the named links consented to $products, the way a health
     * check does (the two columns the check writes).
     *
     * @param list<string> $itemIds
     */
    protected function recordStatementConsent(array $itemIds, string $products = 'statements,transactions'): void
    {
        $changed = DB::table('plaid_items')->whereIn('id', $itemIds)->update(['consented_products' => $products, 'consented_products_at' => Carbon::now()]);
        $this->assertSame(count($itemIds), $changed, 'recordStatementConsent: every named link exists');
    }

    /** The link key a request's access token was made for (linkStatementsLink()). */
    protected function statementLinkKeyOfToken(string $token): string
    {
        return substr($token, strlen(self::SENTINEL_ACCESS_TOKEN) + 1);
    }

    /**
     * The /statements/list answer of the links' fixture: acc-checking with
     * four statements (two for March), acc-card, acc-closed and acc-brokerage
     * with one each, and acc-unknown (an account Clarion does not hold) with
     * one. acc-savings is not listed.
     */
    protected function fullStatementsAnswer(): array
    {
        return PlaidResponses::statementsList($this->fullStatementAccounts());
    }

    /** @return list<array> the account entries of fullStatementsAnswer() */
    protected function fullStatementAccounts(): array
    {
        return [
            PlaidResponses::statementAccount('acc-checking', [
                PlaidResponses::statement('stmt-checking-2026-01', 1, 2026, '2026-02-01'),
                PlaidResponses::statement('stmt-checking-2026-02', 2, 2026, '2026-03-01'),
                PlaidResponses::statement('stmt-checking-2026-03', 3, 2026, '2026-04-01'),
                PlaidResponses::statement('stmt-checking-2026-03-b', 3, 2026, '2026-04-02'),
            ]),
            PlaidResponses::statementAccount('acc-card', [
                PlaidResponses::statement('stmt-card-2026-03', 3, 2026, '2026-04-01'),
            ], ['account_mask' => '4444', 'account_name' => 'Fixture Card', 'account_type' => 'credit', 'account_subtype' => 'credit card']),
            PlaidResponses::statementAccount('acc-closed', [
                PlaidResponses::statement('stmt-closed-2026-02', 2, 2026, '2026-03-01'),
            ], ['account_mask' => '2222', 'account_name' => 'Fixture Old Checking']),
            PlaidResponses::statementAccount('acc-unknown', [
                PlaidResponses::statement('stmt-unknown-2026-03', 3, 2026, '2026-04-01'),
            ], ['account_mask' => '3333', 'account_name' => 'Fixture Unknown']),
            PlaidResponses::statementAccount('acc-brokerage', [
                PlaidResponses::statement('stmt-brokerage-2026-03', 3, 2026, '2026-04-01'),
            ], ['account_mask' => '8801', 'account_name' => 'Fixture Brokerage', 'account_type' => 'investment', 'account_subtype' => 'brokerage']),
        ];
    }

    /**
     * Make the simulated clock move $seconds forward whenever the bound
     * client has an answer, or a failure such as a timeout, for $path. The
     * client stays real; only the clock the commands read moves.
     */
    protected function advanceClockWhenAnswered(string $path, int $seconds): void
    {
        $stack = $this->app->make(\GuzzleHttp\Client::class)->getConfig('handler');
        $this->assertInstanceOf(\GuzzleHttp\HandlerStack::class, $stack, 'premise: the bound client has a handler stack');
        $stack->push(function (callable $handler) use ($path, $seconds) {
            return function (\Psr\Http\Message\RequestInterface $request, array $options) use ($handler, $path, $seconds) {
                $move = function () use ($request, $path, $seconds) {
                    if ($request->getUri()->getPath() === $path) {
                        $this->travelTo(Carbon::now()->addSeconds($seconds));
                    }
                };

                return $handler($request, $options)->then(
                    function ($response) use ($move) {
                        $move();

                        return $response;
                    },
                    function ($reason) use ($move) {
                        $move();

                        return \GuzzleHttp\Promise\Create::rejectionFor($reason);
                    }
                );
            };
        }, 'advance-clock');
    }

    /** One link of GET /items by id, as $user. */
    protected function statementLinkOf(User $user, string $itemId): array
    {
        $items = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        foreach ($items as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }
        $this->fail("item {$itemId} is not listed");
    }

    /** The `accounts` entry of a GET /statements answer for a Plaid account id of $user's, asserted to exist. */
    protected function statementAccountIn(array $json, User $user, string $plaidAccountId): array
    {
        $id = \ClarionApp\PlaidIntegration\Support\DeterministicId::account((string) $user->id, $plaidAccountId);
        foreach ($json['accounts'] ?? [] as $entry) {
            if (($entry['account_id'] ?? null) === $id) {
                return $entry;
            }
        }
        $this->fail("GET /statements lists no account {$plaidAccountId}; it lists ".json_encode(array_column($json['accounts'] ?? [], 'account_id')));
    }

    /** @return list<string> every object key anywhere in $data */
    protected function everyStatementKeyIn(mixed $data): array
    {
        $keys = [];
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
                $keys = array_merge($keys, $this->everyStatementKeyIn($value));
            }
        }

        return $keys;
    }

    /** Answer every /statements/list with $body (a success), noting the clock at each request. */
    protected function answerStatementsList(ScriptedPlaidTransport $plaid, array $body): void
    {
        $plaid->routeAlways(self::STATEMENTS_LIST_PATH, function () use ($body) {
            $this->statementRequestLog[] = ['path' => self::STATEMENTS_LIST_PATH, 'at' => Carbon::now()->getTimestamp()];

            return $body;
        });
    }

    /**
     * Answer every /statements/download from a callable(string $statementId):
     * string, the document bytes of that Plaid statement id (a success with a
     * Plaid-Content-Hash header, hex SHA-256). Failures come from the stand-in.
     */
    protected function answerStatementPdf(ScriptedPlaidTransport $plaid, callable $byStatementId): void
    {
        $plaid->routeAlways(self::STATEMENTS_DOWNLOAD_PATH, function ($request) use ($byStatementId) {
            $this->statementRequestLog[] = ['path' => self::STATEMENTS_DOWNLOAD_PATH, 'at' => Carbon::now()->getTimestamp()];
            $id = (string) (json_decode((string) $request->getBody(), true)['statement_id'] ?? '');
            $bytes = $byStatementId($id);

            return new \GuzzleHttp\Psr7\Response(200, [
                'Content-Type'       => 'application/pdf',
                'Content-Length'     => (string) strlen($bytes),
                'Plaid-Content-Hash' => hash('sha256', $bytes),
            ], $bytes);
        });
    }

    /**
     * The bodies of the statements requests sent so far, in order, from the
     * transport or from the stand-in's log. A path narrows them to one call.
     *
     * @return list<array>
     */
    protected function statementRequests(ScriptedPlaidTransport|PlaidStandInServer $source, ?string $path = null): array
    {
        $paths = $path === null
            ? [self::STATEMENTS_LIST_PATH, self::STATEMENTS_REFRESH_PATH, self::STATEMENTS_DOWNLOAD_PATH]
            : [$path];

        if ($source instanceof PlaidStandInServer) {
            return array_values(array_map(
                fn (array $r) => $r['body'],
                array_filter($source->requests(), fn (array $r) => in_array($r['path'], $paths, true))
            ));
        }

        $bodies = [];
        foreach ($source->requests() as $request) {
            if (in_array($request['path'], $paths, true)) {
                $bodies[] = $request['body'];
            }
        }

        return $bodies;
    }

    /**
     * When each statements request was made, in epoch seconds, in order. From
     * the transport these are the simulated clock at each answer (taken
     * through answerStatementsList() and answerStatementPdf()); from the
     * stand-in they are the real time its log recorded.
     *
     * @return list<int>
     */
    protected function statementRequestTimes(ScriptedPlaidTransport|PlaidStandInServer $source, ?string $path = null): array
    {
        if ($source instanceof PlaidStandInServer) {
            $paths = $path === null
                ? [self::STATEMENTS_LIST_PATH, self::STATEMENTS_REFRESH_PATH, self::STATEMENTS_DOWNLOAD_PATH]
                : [$path];

            return array_values(array_map(
                fn (array $r) => (int) $r['at'],
                array_filter($source->requests(), fn (array $r) => in_array($r['path'], $paths, true))
            ));
        }

        $log = array_values(array_filter($this->statementRequestLog, fn (array $e) => $path === null || $e['path'] === $path));
        $this->assertSame(
            count($log),
            count($this->statementRequests($source, $path)),
            'premise: every statements request was answered through answerStatementsList() or answerStatementPdf()'
        );

        return array_map(fn (array $e) => $e['at'], $log);
    }

    /** GET /statements as $user. Asserts at least one account in `accounts` unless allowEmpty. */
    protected function listStatements(User $user, array $query = [], bool $allowEmpty = false): array
    {
        $json = $this->actingAs($user, 'api')->getJson($this->api('/statements').($query === [] ? '' : '?'.http_build_query($query)))->assertOk()->json();
        if (!$allowEmpty) {
            $this->assertNotEmpty($json['accounts'] ?? [], 'listStatements: GET /statements listed no account; pass allowEmpty: true for a user without statement accounts');
        }

        return $json;
    }

    /**
     * GET /statements/{id}/document as $user through the same cookie-free
     * path the logo route uses in tests (the api guard; the cookie-to-bearer
     * step is global and not this package's).
     */
    protected function openStatement(User $user, string $id, bool $download = false): TestResponse
    {
        return $this->actingAs($user, 'api')->get(
            $this->api('/statements/'.$id.'/document').($download ? '?download=1' : ''),
            ['Accept' => 'application/pdf']
        );
    }

    /**
     * Everything a statements check or download writes for one link: the
     * statement rows (trashed ones too), this node's download rows, the check
     * row and the store directory listing with sizes. Each part is asserted
     * non-empty unless allowEmpty; a link that has stored downloads must also
     * find each stored file in the listing.
     *
     * @return array{statements: list<array>, downloads: list<array>, check: array, store: array<string, int>}
     */
    protected function statementSnapshot(string $itemId, bool $allowEmpty = false): array
    {
        $item = DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($item, "statementSnapshot: link {$itemId} does not exist");

        $rows = fn (string $table, string $column, string $value, string $order) => DB::table($table)
            ->where($column, $value)
            ->orderBy($order)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $snapshot = [
            'statements' => $rows('plaid_statements', 'plaid_item_id', $itemId, 'id'),
            'downloads'  => $rows('plaid_statement_downloads', 'plaid_item_id', $itemId, 'statement_id'),
            'check'      => (array) DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first(),
            'store'      => $this->storeListing(),
        ];

        if (!$allowEmpty) {
            foreach (['statements', 'downloads', 'check'] as $part) {
                $this->assertNotEmpty($snapshot[$part], "statementSnapshot: the {$part} part selected nothing for link {$itemId}; pass allowEmpty: true for a link without statement data");
            }
        }

        $stored = array_values(array_filter(array_column($snapshot['downloads'], 'file_name')));
        if ($stored !== []) {
            $this->assertNotEmpty($snapshot['store'], "statementSnapshot: the store part selected nothing for link {$itemId}, which has stored documents");
            foreach ($stored as $name) {
                $this->assertArrayHasKey($name, $snapshot['store'], "statementSnapshot: the store holds no file {$name} that link {$itemId} names");
            }
        }

        return $snapshot;
    }

    /**
     * Everything that must not move when a link is only asked for statements
     * or consent: the sync-state row, the item row without its
     * consented-product columns and updated_at, every bank transaction (found
     * through the link's account ids, because the table has no item column),
     * the cursor, the account rows, the liability rows, the investment rows
     * and the connection health columns and poll row.
     *
     * @return array<string, mixed>
     */
    protected function linkSnapshot(string $itemId, bool $allowEmpty = false): array
    {
        $item = (array) DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotEmpty($item, "linkSnapshot: link {$itemId} does not exist");
        unset($item['consented_products'], $item['consented_products_at'], $item['updated_at']);

        $state = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();
        $accountIds = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->pluck('id')->all();

        $table = fn (string $name, string $column, string $order) => DB::table($name)->where($column, $itemId)->orderBy($order)->get()->map(fn ($row) => (array) $row)->all();

        $snapshot = [
            'sync_state'     => $state,
            'item'           => $item,
            'cursor'         => $state['cursor'] ?? null,
            'transactions'   => DB::table('plaid_transactions')->whereIn('plaid_account_id', $accountIds)->orderBy('id')
                ->get(['id', 'amount', 'deleted_at', 'plaid_transaction_id'])->map(fn ($row) => (array) $row)->all(),
            'accounts'       => $table('plaid_accounts', 'plaid_item_id', 'id'),
            'liabilities'    => $table('plaid_liabilities', 'plaid_item_id', 'id'),
            'investment_accounts'     => $table('plaid_investment_accounts', 'plaid_item_id', 'id'),
            'investment_receipts'     => $table('plaid_investment_receipts', 'plaid_item_id', 'id'),
            'investment_transactions' => $table('plaid_investment_transactions', 'plaid_item_id', 'id'),
            'health'         => (array) DB::table('plaid_item_health_polls')->where('plaid_item_id', $itemId)->first(),
        ];

        if (!$allowEmpty) {
            foreach (['sync_state', 'transactions', 'accounts'] as $part) {
                $this->assertNotEmpty($snapshot[$part], "linkSnapshot: the {$part} part selected nothing for link {$itemId}; pass allowEmpty: true for a link without that data");
            }
        }

        return $snapshot;
    }

    /**
     * The store directory as file name => size, files only, recursively
     * relative to the statements path. A missing directory is an empty store.
     *
     * @return array<string, int>
     */
    protected function storeListing(): array
    {
        $root = (string) config('plaid-integration.statements_path');
        $this->assertNotSame('', $root, 'storeListing: statements_path is set');
        if (!is_dir($root)) {
            return [];
        }

        $listing = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $listing[ltrim(substr($file->getPathname(), strlen($root)), '/')] = $file->getSize();
            }
        }
        ksort($listing);

        return $listing;
    }
}
