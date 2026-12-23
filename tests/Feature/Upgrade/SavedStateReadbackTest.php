<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\DownloadStatementJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LogoStandInServer;
use Tests\Support\SavedStateBuild;
use Tests\Support\ScriptedPlaidTransport;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * The scheduled work carries on from what a Laravel 11 node had stored
 * mid-way: a link mid-history continues from its cursor, the pending detail
 * re-download starts, the failed removal is retried, the due polls are made,
 * each abandoned claim is taken once when its hold ends and each back-off is
 * honoured to the second, the abandoned statement download is queued again
 * once, the pending logo is fetched and the backed-off one is not, and both
 * memos still refuse what they refused.
 *
 * The same run is made over the rows exactly as Laravel 11 stored them and
 * over the same state built now by the same steps; both give the outcome
 * written out below.
 */
class SavedStateReadbackTest extends TestCase
{
    use SavedStateBuild;

    /** When the abandoned claims' hold ends (claimed at 12:03:56, one hour). */
    private const CLAIMS_HELD_UNTIL = '2026-12-23 13:03:56';

    /** When the back-offs end (failed at 12:04:56, one hour). */
    private const BACKOFFS_HELD_UNTIL = '2026-12-23 13:04:56';

    /** When the later of the two memos runs out (the action memo; the product refusal ends at 10:34:57). */
    private const MEMOS_HELD_UNTIL = '2026-12-24 12:04:57';

    /**
     * What the scheduled work does with the saved state, on Laravel 11, from
     * either source.
     */
    private const EXPECTED = [
        // The pending logo's fetch is queued; the backed-off one is not (its next attempt is 17:34:56).
        'logo jobs queued at the capture' => 1,
        // The abandoned download is queued again, once.
        'statement downloads queued at the capture' => ['download for doc'],
        'statement downloads queued a second later' => ['download for doc'],
        'plaid calls' => [
            // The capture instant: the downloads due by the interval each continue from their cursor, the
            // pending detail re-download starts from the beginning, the removal is retried, every link and
            // the institution is polled, and only the two links never checked for recurring streams are.
            '2026-12-23 12:34:56' => [
                '/accounts/get backfill',
                '/accounts/get backoff',
                '/accounts/get claims',
                '/accounts/get doc',
                '/accounts/get memo',
                '/institutions/get_by_id',
                '/item/get backfill',
                '/item/get backoff',
                '/item/get claims',
                '/item/get doc',
                '/item/get history',
                '/item/get memo',
                '/item/remove removal',
                '/transactions/recurring/get backfill',
                '/transactions/sync backfill cursor=(none)',
                '/transactions/sync backoff cursor=cursor-upgrade-backoff',
                '/transactions/sync claims cursor=cursor-upgrade-claims',
                '/transactions/sync doc cursor=cursor-upgrade-doc',
                '/transactions/sync memo cursor=cursor-upgrade-memo',
            ],
            // A new link token, without the optional product the plan refused.
            '2026-12-23 12:34:57' => ['/link/token/create'],
            // Nothing at 13:03:55; each abandoned claim taken once a second after its hold, not again at 13:03:58.
            '2026-12-23 13:03:57' => [
                '/investments/holdings/get claims',
                '/investments/transactions/get claims',
                '/liabilities/get claims',
                '/statements/list claims',
                '/transactions/recurring/get claims',
            ],
            // Nothing at 13:04:55; each back-off ends a second before, once.
            '2026-12-23 13:04:57' => [
                '/investments/holdings/get backoff',
                '/investments/transactions/get backoff',
                '/liabilities/get backoff',
                '/statements/list backoff',
                '/transactions/recurring/get backoff',
            ],
            // The link mid-history, out of its readiness window and due by the interval, continues from its cursor.
            '2026-12-23 13:26:57' => [
                '/accounts/get history',
                '/transactions/sync history cursor=cursor-upgrade-history',
            ],
            // Only once both memos have run out is the plan-refused check asked, and the refused product offered.
            '2026-12-24 12:04:58' => [
                '/link/token/create',
                '/transactions/recurring/get doc',
                '/transactions/recurring/get history',
                '/transactions/recurring/get memo',
            ],
        ],
        'link token optional products' => [null, ['liabilities']],
        'logo requests' => ['/upgrade-pending.png'],
        'logos' => [
            'https://logos.stand-in.test/upgrade-backoff.png' => 'retrying',
            'https://logos.stand-in.test/upgrade-pending.png' => 'stored',
            'https://logos.stand-in.test/upgrade-stored.png'  => 'stored',
        ],
        'links' => [
            'backfill' => 'active done cursor=cursor-upgrade-backfill-after',
            'backoff'  => 'active done cursor=cursor-upgrade-backoff-after',
            'claims'   => 'active done cursor=cursor-upgrade-claims-after',
            'doc'      => 'active done cursor=cursor-upgrade-doc-after',
            'history'  => 'active done cursor=cursor-upgrade-history-after',
            'memo'     => 'active done cursor=cursor-upgrade-memo-after',
            'removal'  => 'disconnected done cursor=cursor-upgrade-removal',
        ],
        'removed links' => ['removal'],
        'unscripted plaid calls' => [],
        'failed jobs' => [],
    ];

    /** @var list<array{at: string, path: string, key: string, cursor: ?string}> */
    private array $calls = [];

    private ScriptedPlaidTransport $plaid;

    private LogoStandInServer $cdn;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = UpgradeFixtures::load('saved-state.json');
        config([
            'plaid-integration.logo_queue'       => $fixture['side_queues']['logos'],
            'plaid-integration.statements_queue' => $fixture['side_queues']['statements'],
        ]);
        $this->travelTo(UpgradeFixtures::captureInstant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function sources(): array
    {
        return [
            'rows as Laravel 11 stored them' => ['stored'],
            'the same state built now'       => ['built'],
        ];
    }

    #[Test]
    #[DataProvider('sources')]
    public function the_scheduled_work_carries_on_from_the_saved_state(string $source): void
    {
        $links = $source === 'stored' ? $this->putStoredStateBack() : $this->buildStateNow();
        $this->assertSame(UpgradeFixtures::CAPTURE_INSTANT, Carbon::now()->toDateTimeString(), 'premise: the clock is at the capture instant');

        $outcome = $this->runTheScheduledWork($links);

        $this->assertSame(self::EXPECTED, $outcome);
    }

    #[Test]
    public function the_state_built_now_has_the_rows_laravel_11_stored(): void
    {
        $fixture = UpgradeFixtures::load('saved-state.json');
        $links = $this->buildStateNow();

        $this->assertSame(array_column($fixture['links'], 'key'), array_keys($links), 'the same links, in the same order');
        foreach ($fixture['rows']['insert_order'] as $table) {
            $this->assertSame(count($fixture['rows']['tables'][$table]), DB::table($table)->count(), "{$table}: as many rows as Laravel 11 stored");
        }
        foreach ($fixture['empty_tables'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table}: empty, as on Laravel 11");
        }
        $this->assertSame('pending', DB::table('plaid_item_sync_states')->where('plaid_item_id', $links['backfill'])->value('detail_backfill'), 'the one hand-set value');
    }

    /** @return array<string, string> link ids by key */
    private function putStoredStateBack(): array
    {
        $fixture = UpgradeFixtures::load('saved-state.json');
        foreach ($fixture['rows']['insert_order'] as $table) {
            foreach ($fixture['rows']['tables'][$table] as $row) {
                foreach ($fixture['base64_columns'][$table] ?? [] as $column) {
                    $row[$column] = $row[$column] === null ? null : base64_decode((string) $row[$column], true);
                }
                DB::table($table)->insert($row);
            }
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing queued (the node drained its queues before the upgrade)');

        return array_column($fixture['links'], 'id', 'key');
    }

    /** @return array<string, string> link ids by key */
    private function buildStateNow(): array
    {
        ['links' => $links] = $this->buildSavedState();

        // The node drains its queues before the upgrade, and the stored
        // state holds no queued job and no cache row.
        DB::table('jobs')->delete();
        DB::table('cache')->delete();
        DB::table('cache_locks')->delete();

        return $links;
    }

    /**
     * Runs every scheduled command at the capture instant, then the four
     * product checks just before and just after the claims' and the
     * back-offs' holds end, and the sweep once the history link is due by
     * the interval. Returns what was asked and what was left.
     *
     * @param array<string, string> $links
     */
    private function runTheScheduledWork(array $links): array
    {
        $this->scriptRunAnswers();
        $this->cdn = $this->startLogoStandIn();
        $this->bindLogoStandIn($this->cdn);
        $checks = ['plaid:check-recurring', 'plaid:check-liabilities', 'plaid:check-investments', 'plaid:check-statements'];
        $outcome = [];

        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->workTheQueue();
        $this->assertSame(0, Artisan::call('plaid:check-health'));
        $this->workTheQueue();
        $this->assertSame(0, Artisan::call('plaid:tend-logos'));
        $outcome['logo jobs queued at the capture'] = $this->queuedOn(config('plaid-integration.logo_queue'));
        $this->workSideQueue((string) config('plaid-integration.logo_queue'));
        foreach ($checks as $command) {
            $this->assertSame(0, Artisan::call($command));
        }
        $this->workTheQueue();
        $outcome['statement downloads queued at the capture'] = $this->queuedStatementDownloads($links);
        $this->travel(1)->seconds();
        $this->assertSame(0, Artisan::call('plaid:check-statements'));
        $outcome['statement downloads queued a second later'] = $this->queuedStatementDownloads($links);

        $owner = User::findOrFail(self::SAVED_OWNER_ID);
        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), [])->assertOk();

        foreach (['-1 second' => self::CLAIMS_HELD_UNTIL, '+1 second' => self::CLAIMS_HELD_UNTIL, '+2 seconds' => self::CLAIMS_HELD_UNTIL,
                  '-1 second ' => self::BACKOFFS_HELD_UNTIL, '+1 second ' => self::BACKOFFS_HELD_UNTIL, '+2 seconds ' => self::BACKOFFS_HELD_UNTIL] as $shift => $instant) {
            $this->travelTo(Carbon::parse($instant, 'UTC')->modify(trim($shift)));
            foreach ($checks as $command) {
                $this->assertSame(0, Artisan::call($command));
            }
            $this->workTheQueue();
        }

        $this->travelTo(Carbon::parse('2026-12-23 13:26:57', 'UTC'));
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->workTheQueue();

        // Once both memos have run out, what they held back is asked for.
        $this->travelTo(Carbon::parse(self::MEMOS_HELD_UNTIL, 'UTC')->addSecond());
        $this->assertSame(0, Artisan::call('plaid:check-recurring'));
        $this->workTheQueue();
        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), [])->assertOk();

        $keys = array_flip($links);
        $outcome['plaid calls'] = $this->callsByTime();
        $outcome['link token optional products'] = array_map(fn (array $body) => $body['optional_products'] ?? null, $this->plaid->bodiesFor('/link/token/create'));
        $outcome['logo requests'] = $this->cdn->paths();
        $outcome['logos'] = DB::table('plaid_merchant_logos')->orderBy('url')->pluck('status', 'url')->all();
        $outcome['links'] = DB::table('plaid_item_sync_states')->get()
            ->mapWithKeys(fn ($s) => [$keys[$s->plaid_item_id] ?? $s->plaid_item_id => $s->status.' '.$s->detail_backfill.' cursor='.$s->cursor])
            ->sortKeys()->all();
        $outcome['removed links'] = DB::table('plaid_items')->whereNotNull('deleted_at')->pluck('id')->map(fn ($id) => $keys[$id] ?? $id)->all();
        $outcome['unscripted plaid calls'] = $this->plaid->unscriptedCalls();
        $outcome['failed jobs'] = DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all();

        return $outcome;
    }

    /** Plaid's answers while the scheduled work runs, chosen by the access token each request carries. */
    private function scriptRunAnswers(): void
    {
        $this->plaid = $this->scriptPlaidRoutes();
        $keyOf = function (RequestInterface $request): string {
            $token = (string) (json_decode((string) $request->getBody(), true)['access_token'] ?? '');

            return str_starts_with($token, self::SENTINEL_ACCESS_TOKEN.'-') ? substr($token, strlen(self::SENTINEL_ACCESS_TOKEN) + 1) : '';
        };
        $note = function (string $path, callable $answer) use ($keyOf) {
            $this->plaid->routeAlways($path, function (RequestInterface $request) use ($path, $answer, $keyOf) {
                $body = json_decode((string) $request->getBody(), true) ?? [];
                $this->calls[] = [
                    'at'     => Carbon::now()->toDateTimeString(),
                    'path'   => $path,
                    'key'    => $keyOf($request),
                    'cursor' => $path === '/transactions/sync' ? ($body['cursor'] ?? '(none)') : null,
                ];

                return $answer($request, $keyOf($request));
            });
        };
        $down = fn () => PlaidResponses::error('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING');

        $note('/transactions/sync', fn ($request, string $key) => PlaidResponses::syncPage(nextCursor: 'cursor-upgrade-'.$key.'-after'));
        $note('/accounts/get', function ($request, string $key) {
            $itemId = DB::table('plaid_items')->where('plaid_item_id', 'item-upgrade-'.$key)->value('id');
            $accounts = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->orderBy('plaid_account_id')->get()
                ->map(fn ($a) => PlaidResponses::account($a->plaid_account_id, name: $a->name, mask: $a->mask, type: $a->type, subtype: $a->subtype))
                ->all();

            return PlaidResponses::accountsGet($accounts, 'item-upgrade-'.$key, self::SAVED_INSTITUTION);
        });
        $note('/item/get', fn ($request, string $key) => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            institutionId: self::SAVED_INSTITUTION,
            consentedProducts: self::SAVED_LINKS[$key]['consented'] ?? ['transactions'],
        ));
        $note('/institutions/get_by_id', fn () => PlaidResponses::institution(
            self::SAVED_INSTITUTION,
            'Upgrade Saved Bank',
            products: ['investments', 'liabilities', 'statements', 'transactions'],
        ));
        $note('/item/remove', fn () => PlaidResponses::itemRemove());
        $note('/transactions/recurring/get', fn ($request, string $key) => $key === 'memo'
            ? PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT')
            : PlaidResponses::recurringGet([], []));
        foreach (['/liabilities/get', '/investments/holdings/get', '/investments/transactions/get'] as $path) {
            $note($path, fn () => $down());
        }
        $note('/statements/list', fn ($request, string $key) => $key === 'doc'
            ? PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-upgrade-doc-checking', [PlaidResponses::statement('stmt-upgrade-doc-1', 11, 2026, '2026-11-30')]),
            ])
            : $down());
        $note('/statements/refresh', fn () => ['status' => 200, 'body' => ['request_id' => 'req-statements-refresh-upgrade']]);
        $note('/link/token/create', fn () => PlaidResponses::linkTokenCreate('link-sandbox-upgrade-readback'));
    }

    /** Every job due on the worker's queue, taken one at a time by a real worker. */
    private function workTheQueue(): void
    {
        $queue = (string) config('plaid-integration.queue', 'default');
        for ($i = 0; $i < 50; $i++) {
            $due = DB::table('jobs')->where('queue', $queue)->whereNull('reserved_at')
                ->where('available_at', '<=', Carbon::now()->getTimestamp())->count();
            if ($due === 0) {
                return;
            }
            $this->workQueueOnce();
        }
        $this->fail('the worker\'s queue did not empty');
    }

    private function workSideQueue(string $queue): void
    {
        for ($i = 0; $i < 10 && DB::table('jobs')->where('queue', $queue)->exists(); $i++) {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => $queue]);
        }
    }

    private function queuedOn(string $queue): int
    {
        return DB::table('jobs')->where('queue', $queue)->count();
    }

    /** @return list<string> the link key of each statement download waiting on the statements queue */
    private function queuedStatementDownloads(array $links): array
    {
        $keys = array_flip($links);

        return DB::table('jobs')->where('queue', config('plaid-integration.statements_queue'))->orderBy('id')->pluck('payload')
            ->map(fn ($payload) => unserialize(json_decode((string) $payload, true)['data']['command']))
            ->map(fn ($job) => $job instanceof DownloadStatementJob ? 'download for '.($keys[$job->itemId] ?? $job->itemId) : get_class($job))
            ->all();
    }

    /** @return array<string, list<string>> the Plaid calls, by the time they were made, each "path link [cursor]" sorted */
    private function callsByTime(): array
    {
        $byTime = [];
        foreach ($this->calls as $call) {
            $byTime[$call['at']][] = trim($call['path'].' '.$call['key'].($call['cursor'] !== null ? ' cursor='.$call['cursor'] : ''));
        }
        foreach ($byTime as $at => $calls) {
            sort($calls);
            $byTime[$at] = $calls;
        }
        ksort($byTime);

        return $byTime;
    }
}
