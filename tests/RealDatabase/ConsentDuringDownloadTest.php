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
 * On strict MariaDB: a consent completion (a forked request through the HTTP kernel)
 * and a download whose pages add, modify and remove transactions (a forked
 * `queue:work --once` running SyncPlaidItemJob) overlap, the commit order
 * forced each way by transport callbacks that hold one side's Plaid answer.
 * In both orders the link's transactions (ids, amounts, deleted_at), cursor
 * and sync-state row equal those of a control link given the same download
 * with no completion, the record holds liabilities, nothing deadlocked and
 * every child exited 0.
 *
 * Both links first receive a real first download in this process, so the
 * transactions the race changes were downloaded, not inserted.
 */
#[Group('real-db')]
class ConsentDuringDownloadTest extends RealDatabaseTestCase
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

    /** @return array{transactions: list<array>, state: array<string, mixed>} the link as the comparison sees it, with its key removed from every id */
    private function pictureOf(string $itemId, string $key): array
    {
        $accounts = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->pluck('id')->all();
        $transactions = DB::table('plaid_transactions')->whereIn('plaid_account_id', $accounts)->orderBy('plaid_transaction_id')
            ->get(['plaid_transaction_id', 'amount', 'deleted_at'])
            ->map(fn ($r) => ['id' => str_replace($key, 'K', $r->plaid_transaction_id), 'amount' => $r->amount, 'removed' => $r->deleted_at !== null])
            ->all();
        $state = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first(self::STATE_COLUMNS);
        $state['cursor'] = str_replace($key, 'K', (string) $state['cursor']);

        return ['transactions' => $transactions, 'state' => $state];
    }

    /**
     * @param 'completion_first'|'download_first' $order which side commits first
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
        $dir = $this->tempDir('plaid-consent-download');
        $phase = 'seed';

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $key = $this->keyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));

            return PlaidResponses::accountsGet([
                PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: '4444', type: 'credit', subtype: 'credit card'),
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
                // Download second: its page is held until the completion has committed.
                // Download first: it answers once the completion's request is in flight.
                $held = $order === 'completion_first' ? 'c-done' : 'c-called';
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
        $plaid->routeAlways('/item/get', function () use ($dir, $order) {
            touch("{$dir}/c-called");
            // Completion first: it answers once the download's request is in flight.
            // Completion second: its answer is held until the download has committed.
            $held = $order === 'completion_first' ? 'd-called' : 'd-done';
            if (!self::waitForFile("{$dir}/{$held}")) {
                throw new \RuntimeException("never saw {$held}");
            }

            return PlaidResponses::itemGet(consentedProducts: ['liabilities', 'transactions']);
        });

        $pids = [];
        try {
            // The first real download of both links, in this process.
            foreach ([$race, $control] as $id) {
                $this->runDownloads($id);
                Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'premise: the first downloads did not fail');
            $this->assertSame(3, DB::table('plaid_transactions')->whereIn('plaid_account_id', DB::table('plaid_accounts')->where('plaid_item_id', $race)->pluck('id'))->count(), 'premise: three transactions were downloaded');

            $this->startConsentOf($race)->assertOk();
            $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $race)->value('state'), 'premise: the step is started');
            $phase = 'race';
            $this->runDownloads($race);
            $this->assertSame(1, DB::table('jobs')->count(), 'premise: one download is queued');

            $pids = [
                'c' => $this->forkChild($dir, 'c', function () use ($dir, $race) {
                    self::awaitGo($dir, 'c');
                    $response = $this->finishConsentOf($race);
                    touch("{$dir}/c-done");

                    return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome')];
                }),
                'd' => $this->forkChild($dir, 'd', function () use ($dir) {
                    self::awaitGo($dir, 'd');
                    $exit = Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
                    touch("{$dir}/d-done");

                    return $exit;
                }),
            ];
            $this->releaseWhenReady($dir, ['c', 'd']);
            $this->waitForChildren($pids);

            foreach (['c', 'd'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
            }
            $this->assertSame(['status' => 200, 'outcome' => 'granted'], $this->childResult($dir, 'c')['value'], 'the completion granted');
            $this->assertSame(0, $this->childResult($dir, 'd')['value'], 'the worker exited 0');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'the download did not fail');
            $this->assertSame(0, DB::table('jobs')->count(), 'the download was taken');

            // The control: the same download, no completion, run here once the race is over.
            $this->runDownloads($control);
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'premise: the control download did not fail');

            $withConsent = $this->pictureOf($race, 'race');
            $this->assertCount(4, $withConsent['transactions'], 'tx-1 to tx-4, none lost or duplicated ('.$order.')');
            $this->assertSame($this->pictureOf($control, 'ctl'), $withConsent, 'transactions, cursor and sync state equal the control\'s ('.$order.')');
            $this->assertSame('cursor-K-2', $withConsent['state']['cursor']);
            $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $race)->value('consented_products'), 'the record holds liabilities');
            $this->assertSame('transactions', DB::table('plaid_items')->where('id', $control)->value('consented_products'), 'the control\'s does not');
        } finally {
            foreach (['c-called', 'c-done', 'd-called', 'd-done'] as $file) {
                touch("{$dir}/{$file}");
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    private function keyOfToken(string $token): string
    {
        return substr($token, strlen(self::SECRET_PREFIX));
    }

    #[Test]
    public function when_the_completion_commits_first_the_download_that_follows_is_the_one_a_link_without_consent_gets(): void
    {
        $this->race('completion_first');
    }

    #[Test]
    public function when_the_download_commits_first_the_completion_that_follows_changes_only_the_record(): void
    {
        $this->race('download_first');
    }
}
