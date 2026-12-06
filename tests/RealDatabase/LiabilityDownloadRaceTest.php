<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB (G21, R5, the "same moment" edge case): a
 * `plaid:check-liabilities` run (a forked process) and a download (a forked
 * `queue:work --once` running SyncPlaidItemJob) whose page changes the card
 * account's balance finish together, the commit order forced each way by
 * transport callbacks that hold one side's Plaid answer until the other side
 * has committed. In both orders the account's new balance and the liability's
 * new values are both stored, the liability's received time is the record's,
 * and the link's transactions, cursor and sync state equal those of a control
 * link given the same download with no liability request. Nothing deadlocks
 * and every child exits 0.
 *
 * Both links first receive a real first download in this process, so what the
 * race changes was downloaded, not inserted.
 */
#[Group('real-db')]
class LiabilityDownloadRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb;

    protected array $seedTables = [
        'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    /** The columns of the sync-state row that describe the download (ids and times differ between two links). */
    private const STATE_COLUMNS = [
        'status', 'update_status', 'cursor', 'attention_reason', 'last_error_code', 'last_error_message',
        'retry_count', 'next_retry_at', 'transactions_change_seq', 'detail_backfill',
    ];

    private function runDownloads(string $itemId): void
    {
        // This process's array cache still holds the uniqueness lock of an earlier job of the link.
        Cache::lock('laravel_unique_job:'.SyncPlaidItemJob::class.':'.$itemId)->forceRelease();
        $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');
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

    private function keyOfToken(string $token): string
    {
        return substr($token, strlen(self::SECRET_PREFIX));
    }

    /**
     * @param 'record_first'|'download_first' $order which side commits first
     */
    private function race(string $order): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }

        $this->ownerWithKeys();
        $race = $this->cardLinkOnMariaDb('race');
        $control = $this->cardLinkOnMariaDb('ctl');
        $dir = $this->tempDir('plaid-liability-download');
        $phase = 'seed';

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) use (&$phase) {
            $key = $this->keyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $balance = $phase === 'seed' ? 100.0 : 250.0;

            return PlaidResponses::accountsGet([
                PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: '4444', type: 'credit', subtype: 'credit card', current: $balance, available: 5000.0 - $balance),
                PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: '0000'),
            ], 'item-'.$key);
        });
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use (&$phase, $dir, $order) {
            $key = $this->keyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            if ($phase === 'seed') {
                return PlaidResponses::syncPage(added: [
                    PlaidResponses::transaction('tx-'.$key.'-1', 'acc-'.$key.'-card', 10.00),
                    PlaidResponses::transaction('tx-'.$key.'-2', 'acc-'.$key.'-checking', 20.00),
                    PlaidResponses::transaction('tx-'.$key.'-3', 'acc-'.$key.'-card', 30.00),
                ], nextCursor: 'cursor-'.$key.'-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
            }

            if ($key === 'race') {
                touch("{$dir}/d-called");
                // Download second: its page is held until the record has committed.
                // Download first: it answers once the liability request is in flight.
                $held = $order === 'record_first' ? 'r-done' : 'r-called';
                if (!self::waitForFile("{$dir}/{$held}")) {
                    throw new \RuntimeException("never saw {$held}");
                }
            }

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key.'-4', 'acc-'.$key.'-checking', 40.00)],
                modified: [PlaidResponses::transaction('tx-'.$key.'-1', 'acc-'.$key.'-card', 11.50)],
                removed: ['tx-'.$key.'-3'],
                nextCursor: 'cursor-'.$key.'-2',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/liabilities/get', function () use ($dir, $order) {
            touch("{$dir}/r-called");
            // Record first: it answers once the download's request is in flight.
            // Record second: its answer is held until the download has committed.
            $held = $order === 'record_first' ? 'd-called' : 'd-done';
            if (!self::waitForFile("{$dir}/{$held}")) {
                throw new \RuntimeException("never saw {$held}");
            }

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-race-card', ['last_statement_balance' => 777.77, 'minimum_payment_amount' => 41.0])]);
        });

        $pids = [];
        try {
            // The first real download of both links, in this process.
            foreach ([$race, $control] as $id) {
                $this->runDownloads($id);
                Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'premise: the first downloads did not fail');
            $raceAccounts = DB::table('plaid_accounts')->where('plaid_item_id', $race)->pluck('id')->all();
            $this->assertSame(3, DB::table('plaid_transactions')->whereIn('plaid_account_id', $raceAccounts)->count(), 'premise: three transactions were downloaded');
            $this->assertSame('100.0000', DB::table('plaid_accounts')->where('plaid_item_id', $race)->where('plaid_account_id', 'acc-race-card')->value('current_balance'), 'premise: the card\'s first balance');

            DB::table('plaid_items')->where('id', $race)->update(['consented_products' => 'liabilities,transactions', 'consented_products_at' => now()]);
            $this->assertSame(0, DB::table('plaid_liability_checks')->count(), 'premise: no liability request yet');
            $phase = 'race';
            $this->runDownloads($race);
            $this->assertSame(1, DB::table('jobs')->count(), 'premise: one download is queued');

            $pids = [
                'r' => $this->forkChild($dir, 'r', function () use ($dir) {
                    self::awaitGo($dir, 'r');
                    $exit = Artisan::call('plaid:check-liabilities');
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
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'the download did not fail');
            $this->assertSame(0, DB::table('jobs')->count(), 'the download was taken');

            // The control: the same download, no liability request, run here once the race is over.
            $this->runDownloads($control);
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'premise: the control download did not fail');

            // Both writes are stored.
            $this->assertSame('250.0000', DB::table('plaid_accounts')->where('plaid_item_id', $race)->where('plaid_account_id', 'acc-race-card')->value('current_balance'), "the account's new balance is stored ({$order})");
            $liability = DB::table('plaid_liabilities')->where('plaid_item_id', $race)->first();
            $this->assertNotNull($liability, "the liability is stored ({$order})");
            $this->assertSame('777.7700', $liability->last_statement_balance, "the liability's new values are stored ({$order})");
            $this->assertSame('41.0000', $liability->minimum_payment_amount);
            $check = DB::table('plaid_liability_checks')->where('plaid_item_id', $race)->first();
            $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], 'the check is recorded');
            $this->assertNotNull($check->received_at);
            $this->assertSame((string) $check->received_at, (string) $liability->received_at, "the liability's received time is the record's ({$order})");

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
    public function when_the_liability_record_commits_first_the_download_that_follows_keeps_it_and_stores_the_new_balance(): void
    {
        $this->race('record_first');
    }

    #[Test]
    public function when_the_download_commits_first_the_liability_record_that_follows_keeps_the_new_balance(): void
    {
        $this->race('download_first');
    }
}
