<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links and scripted answers for the liability tests. Links are made the way
 * a user makes them (POST /items, then the queued download run by a real
 * worker); Plaid's answers to /liabilities/get, /item/get and
 * /institutions/get_by_id are scripted at the HTTP transport, and the command
 * under test is the real `plaid:check-liabilities`.
 *
 * For a Tests\TestCase. It brings ChecksHealth (and with it LinksInstitutions).
 */
trait ChecksLiabilities
{
    use ChecksHealth;

    protected const LIABILITIES_PATH = '/liabilities/get';

    /**
     * A link with a credit card, a student loan, a mortgage and a checking
     * account, made through POST /items and its queued first download. With
     * $historyComplete false the download ends at INITIAL_UPDATE_COMPLETE
     * (history still downloading). Returns the link's id.
     */
    protected function linkWithLiabilityAccounts(User $user, ScriptedPlaidTransport $plaid, bool $historyComplete = true): string
    {
        $response = $this->postItem(
            $user,
            $plaid,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [
                ['id' => 'acc-card', 'mask' => '4444', 'type' => 'credit', 'subtype' => 'credit card'],
                ['id' => 'acc-student', 'mask' => '5555', 'type' => 'loan', 'subtype' => 'student'],
                ['id' => 'acc-mortgage', 'mask' => '6666', 'type' => 'loan', 'subtype' => 'mortgage'],
                ['id' => 'acc-checking', 'mask' => '7777', 'type' => 'depository', 'subtype' => 'checking'],
            ]),
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-liab-1', 'acc-card')],
                nextCursor: 'cursor-liab-1',
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], PlaidResponses::liabilityAccountList());

        return $itemId;
    }

    /**
     * A link of its own (own access token, Plaid item and masks) whose
     * accounts are $accounts, a list of [suffix, type, subtype]; the Plaid
     * account id of each is "acc-{$key}-{suffix}". Made through POST /items
     * and its queued first download.
     *
     * @param list<array{0: string, 1: string, 2: string}> $accounts
     */
    protected function linkAccountsLink(User $user, ScriptedPlaidTransport $plaid, string $key, array $accounts, bool $historyComplete = true): string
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

    /** A link of its own with one credit card, "acc-{$key}-card". */
    protected function linkCardLink(User $user, ScriptedPlaidTransport $plaid, string $key, bool $historyComplete = true): string
    {
        return $this->linkAccountsLink($user, $plaid, $key, [['card', 'credit', 'credit card']], $historyComplete);
    }

    /**
     * Answer every /liabilities/get from a callable(array $requestBody):
     * array|Throwable, noting the clock at each request.
     */
    protected function answerLiabilitiesWith(ScriptedPlaidTransport $plaid, callable $answer): void
    {
        $plaid->routeAlways(self::LIABILITIES_PATH, function ($request) use ($answer) {
            $this->liabilityRequestLog[] = Carbon::now()->getTimestamp();

            return $answer(json_decode((string) $request->getBody(), true) ?? []);
        });
    }

    /** @return list<array> the bodies of every /liabilities/get sent so far */
    protected function liabilityRequests(ScriptedPlaidTransport $plaid): array
    {
        return $plaid->bodiesFor(self::LIABILITIES_PATH);
    }

    /** @return list<string> the access tokens the liability requests carried, in order */
    protected function liabilityRequestTokens(ScriptedPlaidTransport $plaid): array
    {
        return array_map(fn (array $body) => (string) ($body['access_token'] ?? ''), $this->liabilityRequests($plaid));
    }

    /** GET /items as $user: the list of links. */
    protected function listItems(User $user): array
    {
        return $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
    }

    /** One link of GET /items by id. */
    protected function listedItem(User $user, string $itemId): array
    {
        foreach ($this->listItems($user) as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }
        $this->fail("item {$itemId} is not listed");
    }

    /** One account of a listed link by its Plaid account id. */
    protected function accountOf(array $item, User $user, string $plaidAccountId): array
    {
        $id = \ClarionApp\PlaidIntegration\Support\DeterministicId::account((string) $user->id, $plaidAccountId);
        foreach ($item['accounts'] as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        $this->fail("account {$plaidAccountId} is not on the link");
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
    protected function grantByHealthCheck(
        ScriptedPlaidTransport $plaid,
        array $products = ['liabilities', 'transactions'],
        array $institutionProducts = ['liabilities', 'transactions'],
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

    /** @var list<int> epoch seconds of each /liabilities/get answered by answerLiabilities() */
    protected array $liabilityRequestLog = [];

    /**
     * Answer every /liabilities/get with $body (a PlaidResponses::liabilitiesGet()
     * result or an error) and note the clock at each request.
     */
    protected function answerLiabilities(ScriptedPlaidTransport $plaid, array $body): void
    {
        $plaid->routeAlways(self::LIABILITIES_PATH, function () use ($body) {
            $this->liabilityRequestLog[] = Carbon::now()->getTimestamp();

            return $body;
        });
    }

    /**
     * The clock, in seconds since the epoch, at each /liabilities/get the
     * transport answered through answerLiabilities(), in order. The transport
     * keeps requests but not times, so the times are taken when it answers.
     *
     * @return list<int>
     */
    protected function liabilityRequestTimes(ScriptedPlaidTransport $plaid): array
    {
        $this->assertSame(
            count($this->liabilityRequestLog),
            count(array_filter($plaid->paths(), fn (string $path) => str_ends_with($path, self::LIABILITIES_PATH))),
            'premise: every /liabilities/get was answered through answerLiabilities()'
        );

        return $this->liabilityRequestLog;
    }

    /**
     * Everything that must not move when a link is only asked for liability
     * detail or consent: the sync-state row, the item row without its
     * consented-product columns and updated_at, every transaction's id,
     * amount, deleted_at and Plaid id, the cursor and the account rows.
     *
     * @return array<string, mixed>
     */
    protected function linkSnapshot(string $itemId): array
    {
        $item = (array) DB::table('plaid_items')->where('id', $itemId)->first();
        unset($item['consented_products'], $item['consented_products_at'], $item['updated_at']);

        $state = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();

        $accountIds = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->pluck('id')->all();

        // plaid_transactions has no item column: a transaction belongs to the
        // link through its account.
        $transactions = DB::table('plaid_transactions')
            ->whereIn('plaid_account_id', $accountIds)
            ->orderBy('id')
            ->get(['id', 'amount', 'deleted_at', 'plaid_transaction_id'])
            ->map(fn ($row) => (array) $row)
            ->all();

        $downloaded = DB::table('plaid_transactions')->whereIn('plaid_account_id', $accountIds)->count();
        $this->assertCount(
            $downloaded,
            $transactions,
            'premise: the snapshot holds every transaction the link has downloaded'
        );
        if ($downloaded > 0) {
            $this->assertNotEmpty($transactions, 'premise: a link with downloaded transactions has a non-empty transactions snapshot');
        }

        return [
            'sync_state'   => $state,
            'item'         => $item,
            'cursor'       => $state['cursor'] ?? null,
            'transactions' => $transactions,
            'accounts'     => DB::table('plaid_accounts')
                ->where('plaid_item_id', $itemId)
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all(),
        ];
    }

    /**
     * The SQL statements run while $work executes (the cache lock table's
     * lottery statements and schema probes left out).
     *
     * @return list<string>
     */
    protected function sqlDuring(callable $work): array
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $sql = (string) $query->sql;
            if (str_contains($sql, 'cache_locks') || str_contains($sql, '"cache"') || str_contains($sql, 'sqlite_master')) {
                return;
            }
            $statements[] = $sql;
        });
        $work();

        return $statements;
    }

    /**
     * How many of the statements read $table (a select naming it).
     *
     * @param list<string> $statements
     */
    protected function readsFrom(array $statements, string $table): int
    {
        return count(array_filter($statements, fn (string $sql) => str_starts_with(ltrim(strtolower($sql)), 'select') && str_contains($sql, '"'.$table.'"')));
    }

    /**
     * Put the record of the given links in the state a health check leaves
     * it in when Plaid reports the product (the health path itself is pinned
     * by the consented-products tests).
     *
     * @param list<string> $itemIds
     */
    protected function recordConsent(array $itemIds, string $list = 'liabilities,transactions'): void
    {
        DB::table('plaid_items')->whereIn('id', $itemIds)->update([
            'consented_products'    => $list,
            'consented_products_at' => Carbon::now(),
        ]);
    }

    /** The key of a link made by linkAccountsLink(), from its access token. */
    protected function linkKeyOfToken(string $token): string
    {
        return substr($token, strlen(self::SENTINEL_ACCESS_TOKEN) + 1);
    }

    /** Answer every /liabilities/get with the card of the link whose token the request carries. */
    protected function answerCardOfEachLink(ScriptedPlaidTransport $plaid): void
    {
        $this->answerLiabilitiesWith($plaid, fn (array $body) => PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-'.$this->linkKeyOfToken((string) ($body['access_token'] ?? '')).'-card')],
        ));
    }
}
