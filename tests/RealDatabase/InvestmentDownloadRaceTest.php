<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesInvestmentLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB (the "same moment" edge case): investment records and
 * downloads that finish together, each commit order forced by transport
 * callbacks that hold one side's Plaid answer until the other side has
 * committed. Real processes throughout (forked `plaid:check-investments`,
 * `plaid:check-liabilities` and `queue:work --once` running SyncPlaidItemJob),
 * and deadlocks are read from the engine's own counter.
 *
 * 1. a holdings record and a download that changes the same account's
 *    balance: both orders, nothing lost, the link's downloaded state equal to
 *    a control link given the same download with no investment request;
 * 2. a page record of the investment transactions and a liability record of
 *    the same link: both orders, both stored;
 * 3. two links claimed for the first time at once while both of their
 *    downloads are in flight.
 */
#[Group('real-db')]
class InvestmentDownloadRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks', 'plaid_liabilities', 'plaid_liability_checks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    /** The columns of the sync-state row that describe the download (ids and times differ between two links). */
    private const STATE_COLUMNS = [
        'status', 'update_status', 'cursor', 'attention_reason', 'last_error_code', 'last_error_message',
        'retry_count', 'next_retry_at', 'transactions_change_seq', 'detail_backfill',
    ];

    private function requireFork(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }
    }

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    private function runDownloads(string $itemId): void
    {
        // This process's array cache still holds the uniqueness lock of an earlier job of the link.
        Cache::lock('laravel_unique_job:'.SyncPlaidItemJob::class.':'.$itemId)->forceRelease();
        $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');
    }

    private function work(): int
    {
        return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
    }

    private function keyOfToken(string $token): string
    {
        return substr($token, strlen(self::SECRET_PREFIX));
    }

    private function keyOfRequest(RequestInterface $request): string
    {
        return $this->keyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
    }

    /** A card for a link made by investmentLinkOnMariaDb(): the liabilities check needs one. */
    private function addCard(string $itemId, string $key): void
    {
        $account = new PlaidAccount();
        $account->forceFill([
            'id'                   => DeterministicId::account($this->userId, 'acc-'.$key.'-card'),
            'user_id'              => $this->userId,
            'plaid_item_id'        => $itemId,
            'plaid_account_id'     => 'acc-'.$key.'-card',
            'name'                 => 'Fixture card',
            'mask'                 => '4444',
            'type'                 => 'credit',
            'subtype'              => 'credit card',
            'currency_code'        => 'USD',
            'currency_is_official' => true,
        ])->save();
    }

    /** @return list<array> the accounts of a link as /accounts/get gives them, the brokerage at $balance */
    private function accountsOf(string $key, float $balance, bool $withCard = false): array
    {
        $accounts = [
            PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: $balance, available: null),
            PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: '0000'),
        ];
        if ($withCard) {
            $accounts[] = PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: '4444', type: 'credit', subtype: 'credit card', current: 100.0, available: 4900.0);
        }

        return $accounts;
    }

    /** @return array{transactions: list<array>, state: array<string, mixed>, balances: array<string, mixed>} the download's footprint, the link key removed from every id */
    private function pictureOf(string $itemId, string $key): array
    {
        $accounts = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->get(['id', 'plaid_account_id', 'current_balance']);
        $transactions = DB::table('plaid_transactions')->whereIn('plaid_account_id', $accounts->pluck('id')->all())->orderBy('plaid_transaction_id')
            ->get(['plaid_transaction_id', 'amount', 'deleted_at'])
            ->map(fn ($r) => ['id' => str_replace($key, 'K', $r->plaid_transaction_id), 'amount' => $r->amount, 'removed' => $r->deleted_at !== null])
            ->all();
        $state = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first(self::STATE_COLUMNS);
        $state['cursor'] = str_replace($key, 'K', (string) $state['cursor']);
        $balances = [];
        foreach ($accounts as $account) {
            $balances[str_replace($key, 'K', $account->plaid_account_id)] = $account->current_balance;
        }
        ksort($balances);

        return ['transactions' => $transactions, 'state' => $state, 'balances' => $balances];
    }

    // ------------------------------------------------------------------ 1. a holdings record and a download

    /**
     * @param 'record_first'|'download_first' $order which side commits first
     */
    private function holdingsAndDownload(string $order): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $race = $this->investmentLinkOnMariaDb('race');
        $control = $this->investmentLinkOnMariaDb('ctl', 'transactions');
        $dir = $this->tempDir('plaid-investment-download');
        $phase = 'seed';

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) use (&$phase) {
            $key = $this->keyOfRequest($request);

            return PlaidResponses::accountsGet($this->accountsOf($key, $phase === 'seed' ? 100.0 : 250.0), 'item-'.$key);
        });
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use (&$phase, $dir, $order) {
            $key = $this->keyOfRequest($request);
            if ($phase === 'seed') {
                return PlaidResponses::syncPage(added: [
                    PlaidResponses::transaction('tx-'.$key.'-1', 'acc-'.$key.'-brokerage', 10.00),
                    PlaidResponses::transaction('tx-'.$key.'-2', 'acc-'.$key.'-checking', 20.00),
                    PlaidResponses::transaction('tx-'.$key.'-3', 'acc-'.$key.'-brokerage', 30.00),
                ], nextCursor: 'cursor-'.$key.'-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
            }

            if ($key === 'race') {
                touch("{$dir}/d-called");
                // Download second: its page is held until the record has committed.
                // Download first: it answers once the holdings request is in flight.
                $held = $order === 'record_first' ? 'r-done' : 'r-called';
                if (!self::waitForFile("{$dir}/{$held}")) {
                    throw new \RuntimeException("never saw {$held}");
                }
            }

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key.'-4', 'acc-'.$key.'-checking', 40.00)],
                modified: [PlaidResponses::transaction('tx-'.$key.'-1', 'acc-'.$key.'-brokerage', 11.50)],
                removed: ['tx-'.$key.'-3'],
                nextCursor: 'cursor-'.$key.'-2',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/investments/holdings/get', function () use ($dir, $order) {
            touch("{$dir}/r-called");
            // Record first: it answers once the download's request is in flight.
            // Record second: its answer is held until the download has committed.
            $held = $order === 'record_first' ? 'd-called' : 'd-done';
            if (!self::waitForFile("{$dir}/{$held}")) {
                throw new \RuntimeException("never saw {$held}");
            }

            return $this->holdingsBodyFor('race', 2);
        });
        $plaid->routeAlways('/investments/transactions/get', fn () => PlaidResponses::investmentTransactions(
            [PlaidResponses::investmentTransaction('itx-race-1', 'acc-race-brokerage', 'sec-a1', Carbon::now()->subDay()->toDateString())],
            1,
            [PlaidResponses::account('acc-race-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
            [PlaidResponses::investmentSecurity('sec-a1')],
        ));

        $pids = [];
        try {
            // The first real download of both links, in this process.
            foreach ([$race, $control] as $id) {
                $this->runDownloads($id);
                $this->work();
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'premise: the first downloads did not fail');
            $raceAccounts = DB::table('plaid_accounts')->where('plaid_item_id', $race)->pluck('id')->all();
            $this->assertSame(3, DB::table('plaid_transactions')->whereIn('plaid_account_id', $raceAccounts)->count(), 'premise: three transactions were downloaded');
            $this->assertSame('100.0000', DB::table('plaid_accounts')->where('plaid_item_id', $race)->where('plaid_account_id', 'acc-race-brokerage')->value('current_balance'), 'premise: the brokerage\'s first balance');
            $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: no investment request yet');

            $phase = 'race';
            $this->runDownloads($race);
            $this->assertSame(1, DB::table('jobs')->count(), 'premise: one download is queued');
            $before = $this->deadlocks();

            $pids = [
                'r' => $this->forkChild($dir, 'r', function () use ($dir) {
                    self::awaitGo($dir, 'r');
                    $exit = Artisan::call('plaid:check-investments');
                    touch("{$dir}/r-done");

                    return $exit;
                }),
                'd' => $this->forkChild($dir, 'd', function () use ($dir) {
                    self::awaitGo($dir, 'd');
                    $exit = Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
                    touch("{$dir}/d-done");

                    return $exit;
                }),
            ];
            $this->releaseWhenReady($dir, ['r', 'd']);
            $this->waitForChildren($pids);

            foreach (['r', 'd'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                $this->assertSame(0, $result['value'], "{$role}: exited 0 ({$order})");
            }
            $this->assertSame($before, $this->deadlocks(), "no deadlock ({$order})");
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'the download did not fail');
            $this->assertSame(0, DB::table('jobs')->count(), 'the download was taken');

            // The control: the same download, no investment request, run here once the race is over.
            $this->runDownloads($control);
            $this->work();
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'premise: the control download did not fail');

            // Both writes are stored.
            $this->assertSame('250.0000', DB::table('plaid_accounts')->where('plaid_item_id', $race)->where('plaid_account_id', 'acc-race-brokerage')->value('current_balance'), "the account's new balance is stored ({$order})");
            $brokerage = DB::table('plaid_investment_accounts')->where('plaid_item_id', $race)->get();
            $this->assertCount(1, $brokerage, "the holdings are stored ({$order})");
            $this->assertSame(2, (int) $brokerage[0]->holdings_count, 'both holdings');
            $receipt = DB::table('plaid_investment_receipts')->where('plaid_item_id', $race)->first();
            $this->assertNotNull($receipt, 'the receipt is stored');
            $this->assertNotNull($receipt->holdings_received_at);
            $this->assertNotNull($receipt->transactions_received_at, 'and the transactions read');
            $this->assertSame(1, DB::table('plaid_investment_transactions')->where('plaid_item_id', $race)->count(), 'the investment transaction is stored');
            $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $race)->first();
            $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], 'the check is recorded');
            $this->assertNotNull($check->completed_at);

            $withRequest = $this->pictureOf($race, 'race');
            $this->assertCount(4, $withRequest['transactions'], 'tx-1 to tx-4, none lost or duplicated ('.$order.')');
            $this->assertSame($this->pictureOf($control, 'ctl'), $withRequest, 'transactions, cursor, sync state and balances equal the control\'s ('.$order.')');
            $this->assertSame('cursor-K-2', $withRequest['state']['cursor']);
        } finally {
            foreach (['r-called', 'r-done', 'd-called', 'd-done'] as $file) {
                touch("{$dir}/{$file}");
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function when_the_holdings_record_commits_first_the_download_that_follows_keeps_it_and_stores_the_new_balance(): void
    {
        $this->holdingsAndDownload('record_first');
    }

    #[Test]
    public function when_the_download_commits_first_the_holdings_record_that_follows_keeps_the_new_balance(): void
    {
        $this->holdingsAndDownload('download_first');
    }

    // ------------------------------------------------------------------ 2. a page record and a liability record

    /**
     * @param 'page_first'|'liability_first' $order which record commits first
     */
    private function pageAndLiability(string $order): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $race = $this->investmentLinkOnMariaDb('race', 'investments,liabilities,transactions');
        $this->addCard($race, 'race');
        $dir = $this->tempDir('plaid-investment-liability');

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/investments/holdings/get', fn () => $this->holdingsBodyFor('race', 2));
        $plaid->routeAlways('/investments/transactions/get', function () use ($dir, $order) {
            touch("{$dir}/i-called");
            // Page first: it answers once the liability request is in flight.
            // Page second: its answer is held until the liability record has committed.
            $held = $order === 'page_first' ? 'l-called' : 'l-done';
            if (!self::waitForFile("{$dir}/{$held}")) {
                throw new \RuntimeException("never saw {$held}");
            }
            $entries = [];
            foreach ([1, 2, 3] as $n) {
                $entries[] = PlaidResponses::investmentTransaction('itx-race-'.$n, 'acc-race-brokerage', 'sec-a1', Carbon::now()->subDays($n)->toDateString());
            }

            return PlaidResponses::investmentTransactions(
                $entries,
                3,
                [PlaidResponses::account('acc-race-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentSecurity('sec-a1')],
            );
        });
        $plaid->routeAlways('/liabilities/get', function () use ($dir, $order) {
            touch("{$dir}/l-called");
            // Liability first: it answers once the page request is in flight.
            // Liability second: its answer is held until the page has committed.
            $held = $order === 'page_first' ? 'i-done' : 'i-called';
            if (!self::waitForFile("{$dir}/{$held}")) {
                throw new \RuntimeException("never saw {$held}");
            }

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-race-card', ['last_statement_balance' => 777.77])]);
        });

        $pids = [];
        try {
            $before = $this->deadlocks();
            $pids = [
                'i' => $this->forkChild($dir, 'i', function () use ($dir) {
                    self::awaitGo($dir, 'i');
                    $exit = Artisan::call('plaid:check-investments');
                    touch("{$dir}/i-done");

                    return $exit;
                }),
                'l' => $this->forkChild($dir, 'l', function () use ($dir) {
                    self::awaitGo($dir, 'l');
                    $exit = Artisan::call('plaid:check-liabilities');
                    touch("{$dir}/l-done");

                    return $exit;
                }),
            ];
            $this->releaseWhenReady($dir, ['i', 'l']);
            $this->waitForChildren($pids);

            foreach (['i', 'l'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                $this->assertSame(0, $result['value'], "{$role}: exited 0 ({$order})");
            }
            $this->assertSame($before, $this->deadlocks(), "no deadlock ({$order})");

            $this->assertSame(3, DB::table('plaid_investment_transactions')->where('plaid_item_id', $race)->count(), "all three investment transactions are stored ({$order})");
            $investments = DB::table('plaid_investment_checks')->where('plaid_item_id', $race)->first();
            $this->assertNotNull($investments, 'the investment check row exists');
            $this->assertSame(['idle', 'ok'], [$investments->state, $investments->outcome], 'the investment check is recorded');
            $this->assertSame(1, DB::table('plaid_investment_accounts')->where('plaid_item_id', $race)->count(), 'the holdings are stored');
            $liability = DB::table('plaid_liabilities')->where('plaid_item_id', $race)->first();
            $this->assertNotNull($liability, "the liability is stored ({$order})");
            $this->assertSame('777.7700', $liability->last_statement_balance);
            $liabilities = DB::table('plaid_liability_checks')->where('plaid_item_id', $race)->first();
            $this->assertNotNull($liabilities, 'the liability check row exists');
            $this->assertSame(['idle', 'ok'], [$liabilities->state, $liabilities->outcome], 'the liability check is recorded');
            $this->assertSame(1, DB::table('plaid_item_sync_states')->where('plaid_item_id', $race)->count());
        } finally {
            foreach (['i-called', 'i-done', 'l-called', 'l-done'] as $file) {
                touch("{$dir}/{$file}");
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function when_the_page_record_commits_first_the_liability_record_that_follows_keeps_it(): void
    {
        $this->pageAndLiability('page_first');
    }

    #[Test]
    public function when_the_liability_record_commits_first_the_page_record_that_follows_keeps_it(): void
    {
        $this->pageAndLiability('liability_first');
    }

    // ------------------------------------------------------------------ 3. two links claimed together while both download

    #[Test]
    public function two_links_claimed_for_the_first_time_at_once_while_their_downloads_run_are_each_asked_once_and_both_downloads_are_kept(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = ['x1' => $this->investmentLinkOnMariaDb('x1'), 'x2' => $this->investmentLinkOnMariaDb('x2')];
        $dir = $this->tempDir('plaid-investment-two-links');
        $log = "{$dir}/calls.log";
        $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: neither link has a check row yet');

        // Each of the four requests (two holdings, two downloads) is held until all four are in flight.
        $meet = function (string $what, string $key) use ($dir): void {
            touch("{$dir}/in-{$what}-{$key}");
            $deadline = microtime(true) + 25.0;
            while (microtime(true) < $deadline) {
                clearstatcache();
                if (count(glob("{$dir}/in-*") ?: []) >= 4) {
                    return;
                }
                usleep(5_000);
            }
        };
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);

            return PlaidResponses::accountsGet($this->accountsOf($key, 250.0), 'item-'.$key);
        });
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use ($log, $meet) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'sync|'.$key);
            $meet('sync', $key);

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key.'-1', 'acc-'.$key.'-checking', 20.00)],
                nextCursor: 'cursor-'.$key.'-1',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) use ($log, $meet) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'holdings|'.$key);
            $meet('holdings', $key);

            return $this->holdingsBodyFor($key, 1);
        });
        $plaid->routeAlways('/investments/transactions/get', fn () => PlaidResponses::investmentTransactions([], 0, [], []));

        foreach ($ids as $id) {
            $this->runDownloads($id);
        }
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: both downloads are queued');

        $pids = [];
        try {
            $before = $this->deadlocks();
            foreach (['c1', 'c2'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);
                    // A claim of a link the other child holds gives up quickly and moves on.
                    DB::statement('SET SESSION innodb_lock_wait_timeout = 3');
                    Log::listen(function (MessageLogged $event) use ($dir, $role) {
                        if (in_array($event->level, ['error', 'critical'], true)) {
                            file_put_contents("{$dir}/errors-{$role}", $event->message."\n", FILE_APPEND);
                        }
                    });

                    return Artisan::call('plaid:check-investments');
                });
            }
            foreach (['w1', 'w2'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
                });
            }
            $this->releaseWhenReady($dir, ['c1', 'c2', 'w1', 'w2']);
            $this->waitForChildren($pids);

            foreach (['c1', 'c2', 'w1', 'w2'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: exited 0");
            }
            $this->assertCount(4, glob("{$dir}/in-*") ?: [], 'premise: both holdings requests and both downloads were in flight together');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links were claimed together with their downloads running');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'the downloads did not fail');
            $this->assertSame(0, DB::table('jobs')->count(), 'both downloads were taken');

            $counts = array_count_values(self::readLines($log));
            foreach ($ids as $key => $itemId) {
                $this->assertSame(1, $counts['holdings|'.$key] ?? 0, "{$key}: asked exactly once");
                $this->assertSame(1, $counts['sync|'.$key] ?? 0, "{$key}: downloaded once");
                $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertNotNull($check, "{$key}: a check row exists");
                $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], "{$key}: the check is recorded");
                $this->assertSame(1, DB::table('plaid_investment_accounts')->where('plaid_item_id', $itemId)->count(), "{$key}: its holdings are stored");
                $this->assertSame('250.0000', DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('plaid_account_id', 'acc-'.$key.'-brokerage')->value('current_balance'), "{$key}: the download's balance is stored");
                $this->assertSame(1, DB::table('plaid_transactions')->whereIn('plaid_account_id', DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->pluck('id')->all())->count(), "{$key}: the download's transaction is stored");
                $this->assertSame('cursor-'.$key.'-1', DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('cursor'), "{$key}: the cursor moved");
            }
            foreach (glob("{$dir}/errors-*") ?: [] as $file) {
                $this->assertSame('', trim((string) file_get_contents($file)), basename($file).': no error was logged');
            }
        } finally {
            foreach (['c1', 'c2', 'w1', 'w2'] as $role) {
                touch("{$dir}/in-end-{$role}-a");
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
