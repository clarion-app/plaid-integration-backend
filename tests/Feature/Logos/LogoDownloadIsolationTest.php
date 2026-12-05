<?php

namespace Tests\Feature\Logos;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * FR-006, SC-004, QS §1: a download never waits for, slows down or fails
 * because of logo work. Links go through POST /items and a real worker; the
 * logo addresses are all hostile. A control link with no logo addresses is
 * the yardstick.
 */
class LogoDownloadIsolationTest extends TestCase
{
    use LogoJourneys;

    private const STATE_KEYS = [
        'status', 'attention_reason', 'update_status', 'last_success_at', 'last_attempt_at',
        'last_error_code', 'last_error_message', 'retry_count', 'next_retry_at',
        'sync_started_at', 'sync_finished_at', 'detail_backfill',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
        config([
            'plaid-integration.logo_fetch_seconds'   => 2,
            'plaid-integration.logo_connect_seconds' => 1,
            'plaid-integration.logo_job_timeout'     => 7,
        ]);

        $this->cdn->script('/h-timeout', ['mode' => 'sleep_past_timeout', 'seconds' => 8]);
        $this->cdn->script('/h-trickle', ['mode' => 'trickle']);
        $this->cdn->script('/h-redirect', ['mode' => 'redirect', 'location' => 'https://127.0.0.1/x.png']);
        $this->cdn->script('/h-big', ['mode' => 'oversized_with_length']);
        $this->cdn->script('/h-svg', ['mode' => 'svg']);
    }

    /** @return list<string> */
    private function hostile(): array
    {
        return array_map(fn (string $p) => $this->cdn->url($p), ['/h-timeout', '/h-trickle', '/h-redirect', '/h-big', '/h-svg']);
    }

    /** @return list<array> */
    private function transactionsFor(string $plaidItemId, ?array $urls): array
    {
        $out = [];
        for ($i = 0; $i < 5; $i++) {
            $out[] = PlaidResponses::transaction("tx-{$plaidItemId}-{$i}", "acc-{$plaidItemId}", logoUrl: $urls[$i] ?? null);
        }

        return $out;
    }

    /** A link of its own: another institution, account and public token, so it is no duplicate of an earlier one. */
    private function body(string $plaidItemId): array
    {
        return $this->linkRequestBody(
            "ins_{$plaidItemId}",
            "Bank {$plaidItemId}",
            [['id' => "acc-{$plaidItemId}", 'mask' => substr(md5($plaidItemId), 0, 4), 'type' => 'depository', 'subtype' => 'checking']],
            "public-sandbox-{$plaidItemId}"
        );
    }

    /** Link and download through the real endpoint and a real worker; returns the item id. */
    private function download(string $plaidItemId, ?array $urls): string
    {
        $response = $this->postItem($this->user, $this->plaid, $this->body($plaidItemId), $plaidItemId);
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');
        $this->assertSame(['SyncPlaidItemJob'], $this->queuedJobNames(), 'POST /items queues the download, nothing else');

        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(added: $this->transactionsFor($plaidItemId, $urls), nextCursor: 'cursor-'.$plaidItemId, updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account("acc-{$plaidItemId}")]);

        $this->assertSame([], $this->queuedJobNames(), 'the download queued no logo job and no further download');

        return $itemId;
    }

    /** @return array<string, mixed> */
    private function resultOf(string $itemId, bool $withTimes = true): array
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->sole();
        $keys = $withTimes ? self::STATE_KEYS : array_values(array_diff(self::STATE_KEYS, [
            'last_success_at', 'last_attempt_at', 'next_retry_at', 'sync_started_at', 'sync_finished_at',
        ]));

        return array_map(
            fn ($v) => $v instanceof \DateTimeInterface ? $v->format('c') : $v,
            $state->only($keys)
        ) + [
            'transactions' => DB::table('plaid_transactions')->whereIn('plaid_account_id', DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->pluck('id'))->count(),
            'accounts'     => DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->count(),
        ];
    }

    /** A fingerprint of the tables the download owns, leaving out one link. */
    private function snapshot(?string $exceptItem = null): string
    {
        $rows = [];
        foreach (['plaid_items' => 'id', 'plaid_item_sync_states' => 'plaid_item_id', 'plaid_transactions' => 'id'] as $table => $key) {
            $query = DB::table($table)->orderBy('id');
            if ($exceptItem !== null && $table !== 'plaid_transactions') {
                $query->where($key, '!=', $exceptItem);
            }
            $rows[$table] = $query->get()->map(fn ($r) => (array) $r)->all();
        }

        return md5(json_encode($rows));
    }

    #[Test]
    public function hostile_logo_addresses_leave_the_download_exactly_as_a_run_without_logos(): void
    {
        $control = $this->download('item-control', null);
        $hostile = $this->download('item-hostile', $this->hostile());

        $this->assertSame(5, DB::table('plaid_transactions')->whereNotNull('logo_url')->count(), 'premise: the hostile addresses were kept');
        $this->assertSame($this->resultOf($control), $this->resultOf($hostile), 'status, timestamps, retry count and row counts equal the control run');
        $this->assertSame(PlaidItemSyncState::STATUS_ACTIVE, $this->resultOf($hostile)['status']);

        // The logo work then runs against every hostile address, and a later download is still the control's.
        $this->runLogoWork(10);
        foreach ($this->hostile() as $url) {
            $this->assertGreaterThanOrEqual(1, (int) $this->rowOf($url)->attempts, "logo work did run against {$url}");
        }
        foreach ([['item-control', $control], ['item-hostile', $hostile]] as [$plaidItemId, $itemId]) {
            $this->syncAgain($itemId, $this->plaid, [
                PlaidResponses::syncPage(added: [], nextCursor: "cursor-{$plaidItemId}-2", updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
            ], [PlaidResponses::account("acc-{$plaidItemId}")]);
        }
        $this->assertSame($this->resultOf($control, withTimes: false), $this->resultOf($hostile, withTimes: false), 'the later download is unaffected too');
        $this->assertSame(PlaidItemSyncState::STATUS_ACTIVE, $this->resultOf($hostile, withTimes: false)['status']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function the_tend_command_queues_only_logo_jobs_and_never_writes_a_link_a_sync_state_or_a_transaction(): void
    {
        $this->download('item-hostile', $this->hostile());
        $before = $this->snapshot();

        $this->travel(1)->minutes();
        $this->assertSame(0, $this->tend());

        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'tend queued one logo job and no download');
        $this->assertSame($before, $this->snapshot(), 'tend wrote no link, sync state or transaction');

        $this->workQueueOnce();
        $this->assertSame($before, $this->snapshot(), 'nor did the logo job');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_logo_job_ahead_of_a_download_delays_it_by_at_most_the_configured_job_timeout_and_the_download_still_succeeds(): void
    {
        $control = $this->download('item-control', null);
        $this->download('item-hostile', $this->hostile());

        // No clock change: the delayed download must carry the control run's own times.
        $this->tend();
        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'premise: a logo job is queued first');

        $late = $this->postItem($this->user, $this->plaid, $this->body('item-late'), 'item-late');
        $late->assertStatus(201);
        $lateId = (string) $late->json('data.id');
        $this->assertSame(['FetchMerchantLogoJob', 'SyncPlaidItemJob'], $this->queuedJobNames(), 'the download is queued behind the logo job');
        $before = $this->snapshot($lateId);

        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(
            added: $this->transactionsFor('item-late', null),
            nextCursor: 'cursor-item-late',
            updateStatus: 'HISTORICAL_UPDATE_COMPLETE'
        ));
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-item-late')]));

        $start = microtime(true);
        $this->workQueueOnce(); // the logo job
        $delay = microtime(true) - $start;

        $this->assertLessThanOrEqual((int) config('plaid-integration.logo_job_timeout'), $delay, 'the logo job held the worker for no longer than logo_job_timeout');
        $this->assertSame(['SyncPlaidItemJob'], $this->queuedJobNames(), 'only the logo job ran; the download is next');
        $this->assertSame($before, $this->snapshot($lateId), 'the logo job changed none of the download-owned rows');

        $this->workQueueOnce(); // the download
        $this->assertSame([], $this->queuedJobNames());
        $this->assertSame($this->resultOf($control), $this->resultOf($lateId), 'the delayed download has the control run\'s result');
        $this->assertNoFailedJobs();
    }

    /**
     * Reconciliation (spec 141 T097). The unique lock of a queued logo job
     * lasts uniqueFor (120 s), not until the job runs. On a worker that is
     * behind by more than that, every tend run queues another logo job, and
     * a download queued behind them waits for each fetch: more than one logo
     * download (FR-006, SC-004, research R2 "at most one logo job is queued or
     * running per node"). A job that waited too long to still hold its unique
     * lock while it runs must therefore fetch nothing.
     */
    #[Test]
    public function a_backlogged_worker_makes_at_most_one_logo_fetch_however_many_tend_runs_queued_a_job(): void
    {
        $this->cdn->script('/backlog-1.png', ['mode' => 'png', 'color' => [10, 20, 30]]);
        $this->cdn->script('/backlog-2.png', ['mode' => 'png', 'color' => [40, 50, 60]]);
        $this->cdn->script('/backlog-3.png', ['mode' => 'png', 'color' => [70, 80, 90]]);
        $this->syncAddresses([$this->cdn->url('/backlog-1.png'), $this->cdn->url('/backlog-2.png'), $this->cdn->url('/backlog-3.png')]);

        // The worker is busy elsewhere for six minutes while tend keeps running every minute.
        for ($minute = 0; $minute < 6; $minute++) {
            $this->travel(1)->minutes();
            $this->tend();
        }
        $queued = count($this->queuedJobNames());
        $this->assertGreaterThan(1, $queued, 'premise: the unique lock expired while the first job waited, so more were queued');

        $requestsBefore = $this->cdn->requestCount();
        for ($i = 0; $i < $queued; $i++) {
            $this->workQueueOnce();
        }

        $this->assertSame(1, $this->cdn->requestCount() - $requestsBefore, 'a download behind this backlog waits for one logo download at most');
        $this->assertSame([], $this->queuedJobNames());
        $this->assertNoFailedJobs();
        $this->assertSame(1, DB::table('plaid_merchant_logos')->where('attempts', '>', 0)->count(), 'the jobs that fetched nothing claimed nothing either');
    }
}
