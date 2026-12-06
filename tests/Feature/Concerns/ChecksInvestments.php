<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links and scripted answers for the investment tests. Links are made the way
 * a user makes them (POST /items, then the queued download run by a real
 * worker); successes of /investments/holdings/get and
 * /investments/transactions/get are scripted at the HTTP transport, every
 * failure comes from the stand-in through the real client, and the command
 * under test is the real `plaid:check-investments`.
 *
 * Every helper that selects rows asserts inside itself that each part it
 * returns is not empty, unless the caller passes `allowEmpty: true`: a filter
 * on a column that does not exist, or an id that is not the link's, then turns
 * the test red instead of returning an empty list that compares equal to an
 * empty list.
 *
 * For a Tests\TestCase. A class that also uses ChecksLiabilities must resolve
 * the one name both define (`linkSnapshot`) with `insteadof`.
 */
trait ChecksInvestments
{
    use ChecksHealth;

    protected const HOLDINGS_PATH = '/investments/holdings/get';

    protected const INVESTMENT_TRANSACTIONS_PATH = '/investments/transactions/get';

    /** @var list<array{path: string, at: int}> the clock at each answered investment request, in order */
    protected array $investmentRequestLog = [];

    /**
     * A link with a brokerage, a 401k, a crypto, a checking and a card
     * account, made through POST /items and its queued first download. With
     * $historyComplete false the download ends at INITIAL_UPDATE_COMPLETE.
     * Returns the link's id.
     */
    protected function linkWithInvestmentAccounts(User $user, ScriptedPlaidTransport $plaid, bool $historyComplete = true): string
    {
        $response = $this->postItem(
            $user,
            $plaid,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [
                ['id' => 'acc-brokerage', 'mask' => '8801', 'type' => 'investment', 'subtype' => 'brokerage'],
                ['id' => 'acc-401k', 'mask' => '8802', 'type' => 'investment', 'subtype' => '401k'],
                ['id' => 'acc-crypto', 'mask' => '8803', 'type' => 'investment', 'subtype' => 'crypto exchange'],
                ['id' => 'acc-checking', 'mask' => '7777', 'type' => 'depository', 'subtype' => 'checking'],
                ['id' => 'acc-card', 'mask' => '4444', 'type' => 'credit', 'subtype' => 'credit card'],
            ]),
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-inv-1', 'acc-checking')],
                nextCursor: 'cursor-inv-1',
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], PlaidResponses::investmentAccountList());

        return $itemId;
    }

    /**
     * A link of its own (own access token, Plaid item and masks) whose
     * accounts are $accounts, a list of [suffix, type, subtype]; the Plaid
     * account id of each is "acc-{$key}-{suffix}". Made through POST /items
     * and its queued first download. Returns the link's id.
     *
     * @param list<array{0: string, 1: string, 2: string}> $accounts
     */
    protected function linkInvestmentsLink(User $user, ScriptedPlaidTransport $plaid, string $key, array $accounts = [['brokerage', 'investment', 'brokerage']], bool $historyComplete = true): string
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
     * Let a health check record that the link consented to $products: routes
     * /item/get with the consented products and /institutions/get_by_id with
     * the institution's products, runs `plaid:check-health` and, when the
     * poll is not yet due, moves time past its interval first.
     *
     * @param list<string> $products
     * @param list<string> $institutionProducts
     */
    protected function grantInvestmentsByHealthCheck(
        ScriptedPlaidTransport $plaid,
        array $products = ['investments', 'transactions'],
        array $institutionProducts = ['investments', 'transactions'],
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

    /** Answer every /investments/holdings/get with $body (a success), noting the clock at each request. */
    protected function answerHoldings(ScriptedPlaidTransport $plaid, array $body): void
    {
        $plaid->routeAlways(self::HOLDINGS_PATH, function () use ($body) {
            $this->investmentRequestLog[] = ['path' => self::HOLDINGS_PATH, 'at' => Carbon::now()->getTimestamp()];

            return $body;
        });
    }

    /**
     * Answer every /investments/transactions/get from a callable(array
     * $requestBody): array (a success), noting the clock at each request.
     */
    protected function answerInvestmentTransactions(ScriptedPlaidTransport $plaid, callable $byRequest): void
    {
        $plaid->routeAlways(self::INVESTMENT_TRANSACTIONS_PATH, function ($request) use ($byRequest) {
            $this->investmentRequestLog[] = ['path' => self::INVESTMENT_TRANSACTIONS_PATH, 'at' => Carbon::now()->getTimestamp()];

            return $byRequest(json_decode((string) $request->getBody(), true) ?? []);
        });
    }

    /**
     * The bodies of the investment requests sent so far, in order, from the
     * transport or from the stand-in's log. A path narrows them to one call.
     *
     * @return list<array>
     */
    protected function investmentRequests(ScriptedPlaidTransport|PlaidStandInServer $source, ?string $path = null): array
    {
        $paths = $path === null ? [self::HOLDINGS_PATH, self::INVESTMENT_TRANSACTIONS_PATH] : [$path];

        if ($source instanceof PlaidStandInServer) {
            $bodies = array_values(array_map(
                fn (array $r) => $r['body'],
                array_filter($source->requests(), fn (array $r) => in_array($r['path'], $paths, true))
            ));
        } else {
            $bodies = [];
            foreach ($source->requests() as $request) {
                if (in_array($request['path'], $paths, true)) {
                    $bodies[] = $request['body'];
                }
            }
        }

        return $bodies;
    }

    /**
     * When each investment request was made, in epoch seconds, in order. From
     * the transport these are the simulated clock at each answer (taken
     * through answerHoldings() and answerInvestmentTransactions()); from the
     * stand-in they are the real time its log recorded.
     *
     * @return list<int>
     */
    protected function investmentRequestTimes(ScriptedPlaidTransport|PlaidStandInServer $source, ?string $path = null): array
    {
        if ($source instanceof PlaidStandInServer) {
            $paths = $path === null ? [self::HOLDINGS_PATH, self::INVESTMENT_TRANSACTIONS_PATH] : [$path];

            return array_values(array_map(
                fn (array $r) => (int) $r['at'],
                array_filter($source->requests(), fn (array $r) => in_array($r['path'], $paths, true))
            ));
        }

        $log = array_values(array_filter($this->investmentRequestLog, fn (array $e) => $path === null || $e['path'] === $path));
        $this->assertSame(
            count($log),
            count($this->investmentRequests($source, $path)),
            'premise: every investment request was answered through answerHoldings() or answerInvestmentTransactions()'
        );

        return array_map(fn (array $e) => $e['at'], $log);
    }

    /** GET /investments as $user. Asserts a non-empty `data` unless allowEmpty. */
    protected function listInvestments(User $user, array $query = [], bool $allowEmpty = false): array
    {
        $json = $this->actingAs($user, 'api')->getJson($this->api('/investments').($query === [] ? '' : '?'.http_build_query($query)))->assertOk()->json();
        if (!$allowEmpty) {
            $this->assertNotEmpty($json['data'] ?? [], 'listInvestments: GET /investments listed no account; pass allowEmpty: true for a user without investment data');
        }

        return $json;
    }

    /** GET /investments/transactions for one account (a PlaidAccount id) as $user. Asserts a non-empty `data` unless allowEmpty. */
    protected function listInvestmentTransactions(User $user, string $accountId, array $query = [], bool $allowEmpty = false): array
    {
        $query = ['account_id' => $accountId] + $query;
        $json = $this->actingAs($user, 'api')->getJson($this->api('/investments/transactions').'?'.http_build_query($query))->assertOk()->json();
        if (!$allowEmpty) {
            $this->assertNotEmpty($json['data'] ?? [], 'listInvestmentTransactions: the account has no investment transaction in this query; pass allowEmpty: true for an account without any');
        }

        return $json;
    }

    /**
     * Everything an investment check or read writes for one link: the
     * investment-account rows (with the raw `holdings` string), the receipt
     * rows, the investment transactions selected by `plaid_item_id`, and the
     * owner's securities. Each part is asserted non-empty unless allowEmpty.
     *
     * @return array{accounts: list<array>, receipts: list<array>, transactions: list<array>, securities: list<array>}
     */
    protected function investmentSnapshot(string $itemId, bool $allowEmpty = false): array
    {
        $item = DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($item, "investmentSnapshot: link {$itemId} does not exist");

        $rows = fn (string $table, string $column, string $value, string $order) => DB::table($table)
            ->where($column, $value)
            ->orderBy($order)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $snapshot = [
            'accounts'     => $rows('plaid_investment_accounts', 'plaid_item_id', $itemId, 'id'),
            'receipts'     => $rows('plaid_investment_receipts', 'plaid_item_id', $itemId, 'id'),
            'transactions' => $rows('plaid_investment_transactions', 'plaid_item_id', $itemId, 'id'),
            'securities'   => $rows('plaid_securities', 'user_id', (string) $item->user_id, 'id'),
        ];

        if (!$allowEmpty) {
            foreach ($snapshot as $part => $selected) {
                $this->assertNotEmpty($selected, "investmentSnapshot: the {$part} part selected nothing for link {$itemId}; pass allowEmpty: true for a link without investment data");
            }
        }

        return $snapshot;
    }

    /**
     * Everything that must not move when a link is only asked for investment
     * detail or consent: the sync-state row, the item row without its
     * consented-product columns and updated_at, every bank transaction (found
     * through the link's account ids, because the table has no item column),
     * the cursor, the account rows, the liability rows and the connection
     * health columns and poll row.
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

        $transactions = DB::table('plaid_transactions')
            ->whereIn('plaid_account_id', $accountIds)
            ->orderBy('id')
            ->get(['id', 'amount', 'deleted_at', 'plaid_transaction_id'])
            ->map(fn ($row) => (array) $row)
            ->all();

        $accounts = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $liabilities = DB::table('plaid_liabilities')->where('plaid_item_id', $itemId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $health = (array) DB::table('plaid_item_health_polls')->where('plaid_item_id', $itemId)->first();

        $snapshot = [
            'sync_state'   => $state,
            'item'         => $item,
            'cursor'       => $state['cursor'] ?? null,
            'transactions' => $transactions,
            'accounts'     => $accounts,
            'liabilities'  => $liabilities,
            'health'       => $health,
        ];

        if (!$allowEmpty) {
            foreach (['sync_state', 'transactions', 'accounts'] as $part) {
                $this->assertNotEmpty($snapshot[$part], "linkSnapshot: the {$part} part selected nothing for link {$itemId}; pass allowEmpty: true for a link without that data");
            }
        }

        return $snapshot;
    }

    /** One link of GET /items by id, as $user. */
    protected function investmentLinkOf(User $user, string $itemId): array
    {
        $items = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        foreach ($items as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }
        $this->fail("item {$itemId} is not listed");
    }
}
