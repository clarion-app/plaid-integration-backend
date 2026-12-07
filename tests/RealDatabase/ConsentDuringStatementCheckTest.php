<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesStatementLinks;
use Tests\RealDatabase\Concerns\RunsStatementDownloadsOnMariaDb;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB: consent completions (forked requests through the HTTP
 * kernel, statements, liabilities and investments together) overlap the work
 * of one link, the order forced by files the processes touch.
 *
 * 1. A forked `plaid:check-statements` is held inside its /statements/list;
 *    the three completions run and finish meanwhile; the list is then
 *    answered. Every product is recorded, the list is asked once and its
 *    statements stored once, and, the consent being newer than the request,
 *    the next allowed run asks again once.
 * 2. A forked worker is held inside the body of a statement document (the
 *    stand-in pauses after the first kilobyte); the completions run and
 *    finish; the document is then released. It is stored once (the stand-in
 *    counts one download) and its file matches its row.
 * 3. A forked worker is held inside a transaction download; the completions
 *    run and finish; the download then completes with its rows, and the
 *    first list follows once.
 * 4. Two links claimed for the first time at once while a third link's
 *    statements completion runs: all complete.
 *
 * Nothing deadlocks, every child exits 0 and no job fails.
 */
#[Group('real-db')]
class ConsentDuringStatementCheckTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesStatementLinks, RunsStatementDownloadsOnMariaDb;

    private const MEET_SECONDS = 20.0;

    private const PRODUCTS = ['statements', 'liabilities', 'investments'];

    private const ALL = ['investments', 'liabilities', 'statements', 'transactions'];

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks', 'plaid_liabilities', 'plaid_liability_checks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function holdUntil(string $path, int $seconds = 40): void
    {
        if (!self::waitForFile($path, (float) $seconds)) {
            throw new \RuntimeException('timed out waiting for '.basename($path));
        }
    }

    private function keyOfRequest(RequestInterface $request): string
    {
        return substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
    }

    private function step(string $itemId, string $product): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', $product)->first();

        return $row === null ? null : (array) $row;
    }

    private function record(string $itemId): string
    {
        return (string) DB::table('plaid_items')->where('id', $itemId)->value('consented_products');
    }

    /** The accounts the three products need, with the stand-in's ids when $standIn. */
    private function threeProductLink(string $key, string $consented, bool $standIn = false): string
    {
        if ($standIn) {
            return $this->standInLinkOnMariaDb($key, ['checking', 'card', 'brokerage']);
        }

        return $this->statementLinkOnMariaDb($key, $consented, [['checking', 'depository', 'checking', '0000'], ['brokerage', 'investment', 'brokerage', '8801'], ['card', 'credit', 'credit card', '4444']]);
    }

    /** Start the three steps while the record names transactions only, then give the record back. */
    private function startThreeStepsOf(string $itemId, string $recordAfter): void
    {
        DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => 'transactions']);
        foreach (self::PRODUCTS as $product) {
            $this->consentPost('/link-token', ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product])->assertOk();
        }
        $this->assertSame(3, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('state', 'started')->count(), 'premise: three steps are started');
        DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => $recordAfter]);
    }

    /**
     * Fork the three completions of one link and wait for them; each answers
     * granted. The caller has set the record to what Plaid has reported before.
     *
     * @return array<string, int> the pids already waited for
     */
    private function completeThreeProducts(string $dir, string $itemId): void
    {
        @unlink("{$dir}/go");
        $pids = [];
        foreach (self::PRODUCTS as $product) {
            $pids[$product] = $this->forkChild($dir, 'complete-'.$product, function () use ($dir, $product, $itemId) {
                self::awaitGo($dir, 'complete-'.$product);
                $response = $this->consentPost('/items/'.$itemId.'/repaired', ['mode' => 'consent', 'product' => $product]);

                return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome'), 'product' => $response->json('consent.product')];
            });
        }
        $this->releaseWhenReady($dir, array_map(fn (string $p) => 'complete-'.$p, self::PRODUCTS));
        $this->waitForChildren($pids);

        foreach (self::PRODUCTS as $product) {
            $result = $this->childResult($dir, 'complete-'.$product);
            $this->assertIsArray($result, "{$product} completion finished and reported");
            $this->assertTrue($result['ok'], "{$product}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
            $this->assertSame(['status' => 200, 'outcome' => 'granted', 'product' => $product], $result['value'], "{$product}: granted while the other work was held");
        }
    }

    private function assertAllRecorded(string $itemId): void
    {
        $this->assertSame(implode(',', self::ALL), $this->record($itemId), 'the record holds every product');
        foreach (self::PRODUCTS as $product) {
            $step = $this->step($itemId, $product);
            $this->assertNotNull($step, "{$product}: its own step row");
            $this->assertSame(['idle', 'granted'], [$step['state'], $step['outcome']], "{$product}: granted");
            $this->assertNotNull($step['confirmed_at']);
        }
        $this->assertSame(3, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->count());
    }

    // ---- a check that is listing --------------------------------------------

    #[Test]
    public function completions_while_a_check_is_inside_its_list_lose_nothing_and_the_consent_is_owed_the_next_list(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $itemId = $this->threeProductLink('aa', 'statements,transactions');
        $dir = $this->tempDir('plaid-statement-consent-list');
        $log = "{$dir}/calls.log";

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(consentedProducts: self::ALL));
        $plaid->routeAlways('/statements/list', function (RequestInterface $request) use ($dir, $log) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'list|'.$key);
            touch("{$dir}/list-held");
            $this->holdUntil("{$dir}/go-on");

            return $this->statementsBodyFor($key);
        });

        $pids = [];
        try {
            $before = $this->deadlockCount();
            $this->startThreeStepsOf($itemId, 'statements,transactions');

            $pids['check'] = $this->forkChild($dir, 'check', function () use ($dir) {
                self::awaitGo($dir, 'check');

                return Artisan::call('plaid:check-statements');
            });
            $this->releaseWhenReady($dir, ['check']);
            $this->holdUntil("{$dir}/list-held");
            $requestedAt = Carbon::parse(DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->value('requested_at'));
            $this->assertSame('requesting', DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->value('state'), 'premise: the check holds its claim inside the list');

            // What a health check leaves once Plaid reports the product dropped: the completions then confirm it again.
            DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => 'transactions']);
            sleep(1); // so the consent is confirmed in a later second than the request
            $this->completeThreeProducts($dir, $itemId);
            touch("{$dir}/go-on");
            $this->waitForChildren($pids);

            $result = $this->childResult($dir, 'check');
            $this->assertIsArray($result, 'the check finished and reported');
            $this->assertTrue($result['ok'], 'check: '.($result['error'] ?? 'no deadlock, no lock timeout'));
            $this->assertSame(0, $result['value'], 'the check exited 0');
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertAllRecorded($itemId);

            $this->assertSame(['list|aa'], self::readLines($log), 'the list was asked once');
            $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
            $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], 'the check finished');
            $this->assertNotNull($check->completed_at);
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->count(), 'its statement is stored once');
            $this->assertGreaterThan($requestedAt->getTimestamp(), Carbon::parse($this->step($itemId, 'statements')['confirmed_at'])->getTimestamp(), 'premise: the consent is newer than the request');

            // Rule b: the consent confirmed after the request is owed one more list, after the interval.
            $this->travelTo($requestedAt->copy()->addSeconds(3601));
            touch("{$dir}/go-on");
            $this->assertSame(0, Artisan::call('plaid:check-statements'));
            $this->assertSame(['list|aa', 'list|aa'], self::readLines($log), 'the next allowed run asks once more');
            $this->assertSame(0, Artisan::call('plaid:check-statements'));
            $this->assertSame(2, count(self::readLines($log)), 'and only once');
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->count(), 'the same statement, not a duplicate');
        } finally {
            touch("{$dir}/go-on");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    // ---- a document that downloads --------------------------------------------

    #[Test]
    public function completions_while_a_document_downloads_lose_nothing_and_the_document_is_stored_once(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $itemId = $this->threeProductLink('dd', 'statements,transactions', standIn: true);
        $dir = $this->tempDir('plaid-statement-consent-download');
        $server = $this->startStandInOnMariaDb(['mode' => 'statement_pdf', 'size' => 8192, 'pause_mid_body' => 1024]);
        $server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate()['body']]);
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => self::ALL]);

        $pids = [];
        try {
            $this->listStatementsOnMariaDb();
            $this->assertGreaterThan(0, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->where('document_state', 'waiting')->count(), 'premise: statements wait for their documents');
            $before = $this->deadlockCount();
            $this->startThreeStepsOf($itemId, 'statements,transactions');
            $this->pushDownloadJobs($itemId, 1);

            $pids['worker'] = $this->forkChild($dir, 'worker', function () use ($dir) {
                self::awaitGo($dir, 'worker');
                DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

                return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            });
            $this->releaseWhenReady($dir, ['worker']);
            for ($waited = 0; $waited < 400 && $server->statementDownloads() === []; $waited++) {
                usleep(50_000);
            }
            $this->assertCount(1, $server->statementDownloads(), 'premise: the document is being downloaded');
            $this->assertSame(0, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'premise: nothing is stored yet');

            DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => 'transactions']);
            $this->completeThreeProducts($dir, $itemId);
            $server->releasePause();
            $this->waitForChildren($pids);

            $result = $this->childResult($dir, 'worker');
            $this->assertIsArray($result, 'the worker finished and reported');
            $this->assertTrue($result['ok'], 'worker: '.($result['error'] ?? 'no deadlock, no lock timeout'));
            $this->assertSame(0, $result['value'], 'the worker exited 0');
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'no job failed');
            $this->assertAllRecorded($itemId);

            $counts = $server->statementDownloads();
            $this->assertSame([1], array_values($counts), 'the stand-in served the document once');
            $this->assertSame(1, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'one document is stored');
            $stored = DB::table('plaid_statement_downloads')->where('outcome', 'stored')->pluck('file_name')->all();
            $this->assertCount(1, $stored);
            $this->assertSame($stored, $this->storeFileNames(), 'its file is the only file, and its row names it');
        } finally {
            $server->releasePause();
            $this->waitForChildren($pids);
            $server->stop();
            $this->removeDir($dir);
        }
    }

    // ---- a transaction download --------------------------------------------

    #[Test]
    public function completions_while_a_transaction_download_runs_lose_nothing_and_the_download_completes(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $itemId = $this->threeProductLink('tt', 'transactions');
        $dir = $this->tempDir('plaid-statement-consent-sync');
        $log = "{$dir}/calls.log";

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(consentedProducts: self::ALL));
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use ($dir, $log) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'sync|'.$key);
            touch("{$dir}/sync-held");
            $this->holdUntil("{$dir}/go-on");

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('txn-'.$key.'-1', 'acc-'.$key.'-checking', amount: 5, date: '2026-12-01', name: 'HELD')],
                nextCursor: 'cursor-'.$key.'-1',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/accounts/get', fn (RequestInterface $request) => PlaidResponses::accountsGet([
            PlaidResponses::account('acc-'.$this->keyOfRequest($request).'-checking', name: 'Fixture checking', mask: '0000'),
            PlaidResponses::account('acc-'.$this->keyOfRequest($request).'-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null),
            PlaidResponses::account('acc-'.$this->keyOfRequest($request).'-card', name: 'Fixture card', mask: '4444', type: 'credit', subtype: 'credit card'),
        ], 'item-'.$this->keyOfRequest($request)));
        $plaid->routeAlways('/statements/list', function (RequestInterface $request) use ($log) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'list|'.$key);

            return $this->statementsBodyFor($key);
        });

        $pids = [];
        try {
            $before = $this->deadlockCount();
            $this->startThreeStepsOf($itemId, 'transactions');
            $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');

            $pids['worker'] = $this->forkChild($dir, 'worker', function () use ($dir) {
                self::awaitGo($dir, 'worker');
                DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

                return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            });
            $this->releaseWhenReady($dir, ['worker']);
            $this->holdUntil("{$dir}/sync-held");

            $this->completeThreeProducts($dir, $itemId);
            touch("{$dir}/go-on");
            $this->waitForChildren($pids);

            $result = $this->childResult($dir, 'worker');
            $this->assertIsArray($result, 'the worker finished and reported');
            $this->assertTrue($result['ok'], 'worker: '.($result['error'] ?? 'no deadlock, no lock timeout'));
            $this->assertSame(0, $result['value'], 'the worker exited 0');
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'no job failed');
            $this->assertAllRecorded($itemId);

            $this->assertSame(['sync|tt'], self::readLines($log), 'the download ran once and no list was asked for by the completions');
            $this->assertSame(0, DB::table('jobs')->count(), 'the completions queued nothing');
            $state = DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();
            $this->assertSame('cursor-tt-1', $state->cursor, 'the download recorded its cursor');
            $this->assertSame(1, DB::table('plaid_transactions')->whereIn('plaid_account_id', DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->pluck('id'))->count(), 'and its one transaction, once');

            $this->assertSame(0, Artisan::call('plaid:check-statements'));
            $this->assertSame(['sync|tt', 'list|tt'], self::readLines($log), 'the first list follows once');
        } finally {
            touch("{$dir}/go-on");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    // ---- two links at once ------------------------------------------------

    #[Test]
    public function two_links_claimed_for_the_first_time_at_once_while_a_third_links_statements_completion_runs_all_complete(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $ids = ['x1' => $this->statementLinkOnMariaDb('x1'), 'x2' => $this->statementLinkOnMariaDb('x2')];
        $third = $this->statementLinkOnMariaDb('zz', 'transactions');
        $dir = $this->tempDir('plaid-statement-consent-first-claims');
        $log = "{$dir}/calls.log";

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(consentedProducts: ['statements', 'transactions']));
        $plaid->routeAlways('/statements/list', function (RequestInterface $request) use ($log) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'list|'.$key);
            usleep(150_000);

            return $this->statementsBodyFor($key);
        });
        $this->assertSame(0, DB::table('plaid_statement_checks')->count(), 'premise: neither link has a check row yet');

        $pids = [];
        try {
            $before = $this->deadlockCount();
            $this->startStatementConsentOf($third)->assertOk();

            foreach (array_keys($ids) as $key) {
                $pids[$key] = $this->forkChild($dir, $key, function () use ($dir, $key) {
                    self::awaitGo($dir, $key);
                    DB::statement('SET SESSION innodb_lock_wait_timeout = 3');
                    $met = false;
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $key, &$met) {
                        // Right after the claim reads its check row FOR UPDATE.
                        if ($met || !str_contains($query->sql, 'plaid_statement_checks') || !str_contains($query->sql, 'for update')) {
                            return;
                        }
                        $met = true;
                        self::meetAt($dir, 'at', $key);
                    });

                    return Artisan::call('plaid:check-statements');
                });
            }
            $pids['completion'] = $this->forkChild($dir, 'completion', function () use ($dir, $third) {
                self::awaitGo($dir, 'completion');
                $response = $this->finishStatementConsentOf($third);

                return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome')];
            });
            $this->releaseWhenReady($dir, ['x1', 'x2', 'completion']);
            $this->waitForChildren($pids);

            foreach (['x1', 'x2', 'completion'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
            }
            $this->assertSame(0, $this->childResult($dir, 'x1')['value']);
            $this->assertSame(0, $this->childResult($dir, 'x2')['value']);
            $this->assertSame(['status' => 200, 'outcome' => 'granted'], $this->childResult($dir, 'completion')['value']);
            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both claims reached the check row lock together');
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertSame('statements,transactions', $this->record($third));
            $lines = self::readLines($log);
            foreach (array_keys($ids) as $key) {
                $this->assertSame(1, count(array_keys($lines, 'list|'.$key, true)), "{$key}: one list");
                $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $ids[$key])->count(), "{$key}: its statement is stored once");
            }
            $this->assertSame(0, count(array_keys($lines, 'list|zz', true)), 'the third link was not part of the overlapped runs');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
