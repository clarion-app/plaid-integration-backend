<?php

namespace Tests\Support;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\InvestmentCheckClaims;
use ClarionApp\PlaidIntegration\Sync\LiabilityCheckClaims;
use ClarionApp\PlaidIntegration\Sync\RecurringCheckClaims;
use ClarionApp\PlaidIntegration\Sync\StatementCheckClaims;
use ClarionApp\PlaidIntegration\Sync\StatementDownloadClaims;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * The per-node state behind saved-state.json, built the way a node builds
 * it: through the package's own routes, commands, jobs and claim classes,
 * against scripted Plaid answers and the logo stand-in, on a clock moved
 * forward step by step from a day before the capture instant up to it. The
 * fixture generator built it once on Laravel 11 and dumped the rows; the
 * saved-state test builds it again to compare what the scheduled work does
 * with it against what it does with the rows Laravel 11 stored.
 *
 * The one value set by hand is the backfill link's detail_backfill =
 * 'pending' (the state of a link made before the detail re-download
 * existed). An abandoned claim is the claim class's own claim with nothing
 * recorded after it, which is what a worker killed mid-request leaves.
 *
 * For a Tests\TestCase with UpgradeFixtures::APP_KEY set.
 */
trait SavedStateBuild
{
    /** The last account mask handed out; each account of each link gets the next one. */
    private int $savedStateMask = 2000;

    /** The owner of every link. */
    protected const SAVED_OWNER_ID = '6a0c3f52-8d1e-4b7a-9c25-11a2b3c4d5e6';

    /** The one institution of every saved-state link. */
    protected const SAVED_INSTITUTION = 'ins_upgrade_saved';

    /** Where the jobs nobody runs while the state is built wait (never the worker's queue). */
    protected const SIDE_QUEUES = ['logos' => 'upgrade-logos', 'statements' => 'upgrade-statements'];

    /**
     * The saved-state links: their role in the fixture, their accounts
     * ([suffix, type, subtype]) and what each health check answers they
     * consented to.
     */
    protected const SAVED_LINKS = [
        'doc'      => ['role' => 'a statement listed and its download claimed and abandoned', 'accounts' => [['checking', 'depository', 'checking']], 'consented' => ['statements', 'transactions']],
        'memo'     => ['role' => 'a recurring check refused for the plan: an action memo in force', 'accounts' => [['checking', 'depository', 'checking']], 'consented' => ['transactions']],
        'claims'   => ['role' => 'a recurring, a liability, an investment and a statement check each claimed and abandoned (expired claims)', 'accounts' => [['checking', 'depository', 'checking'], ['card', 'credit', 'credit card'], ['brokerage', 'investment', 'brokerage']], 'consented' => ['investments', 'liabilities', 'statements', 'transactions']],
        'backoff'  => ['role' => 'a recurring, a liability, an investment and a statement check each failed for a while: held off by the interval', 'accounts' => [['checking', 'depository', 'checking'], ['card', 'credit', 'credit card'], ['brokerage', 'investment', 'brokerage']], 'consented' => ['investments', 'liabilities', 'statements', 'transactions']],
        'removal'  => ['role' => 'a removal whose revoke failed: removing, its retry past', 'accounts' => [['checking', 'depository', 'checking']], 'consented' => ['transactions']],
        'history'  => ['role' => 'a link mid-history: syncing_history with a cursor', 'accounts' => [['checking', 'depository', 'checking']], 'consented' => ['transactions']],
        'backfill' => ['role' => 'an active link with a cursor and detail_backfill pending (the hand-set value)', 'accounts' => [['checking', 'depository', 'checking']], 'consented' => ['transactions']],
    ];

    /**
     * Builds the state and leaves the clock at the capture instant. Jobs
     * left queued on the side queues are still there.
     *
     * @return array{links: array<string, string>, logos: array<string, string>, backfill_id: string, steps: list<array{at: string, what: string}>}
     */
    protected function buildSavedState(): array
    {
        $this->savedStateMask = 2000;
        $capture = UpgradeFixtures::captureInstant();
        $at = fn (int $minutesBefore) => $this->travelTo($capture->copy()->subMinutes($minutesBefore));
        config([
            'plaid-integration.logo_queue'       => self::SIDE_QUEUES['logos'],
            'plaid-integration.statements_queue' => self::SIDE_QUEUES['statements'],
        ]);

        $plaid = $this->scriptPlaidRoutes();
        $unexpected = [];
        $this->scriptSavedStateAnswers($plaid, $unexpected);
        $cdn = $this->startLogoStandIn();
        $this->bindLogoStandIn($cdn);
        $cdn->script('/upgrade-backoff.png', ['mode' => 'status', 'status' => 500]);
        $logos = [
            'stored'  => $cdn->url('/upgrade-stored.png'),
            'backoff' => $cdn->url('/upgrade-backoff.png'),
            'pending' => $cdn->url('/upgrade-pending.png'),
        ];

        $steps = [];
        $step = function (string $what) use (&$steps): void {
            $steps[] = ['at' => Carbon::now()->toDateTimeString(), 'what' => $what];
        };

        // A day before: the owner, the keys, and two links checked once.
        $at(26 * 60);
        $owner = $this->savedStateOwner();
        $this->saveSavedStateKeys($owner);
        $links = [];
        $links['doc'] = $this->savedLink($plaid, $owner, 'doc');
        $links['memo'] = $this->savedLink($plaid, $owner, 'memo');
        $step('PUT credentials; POST items for links doc and memo, each first download run by the worker');

        $at(26 * 60 - 1);
        $this->assertSame(0, Artisan::call('plaid:check-health'));
        $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $links['doc'])->value('consented_products'), 'premise: link doc consented to statements');
        $step('plaid:check-health: links doc and memo polled, the institution polled');

        $at(26 * 60 - 2);
        $this->assertSame(0, Artisan::call('plaid:check-statements'));
        $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $links['doc'])->where('document_state', 'waiting')->count(), 'premise: link doc has a statement waiting');
        $step('plaid:check-statements: link doc lists one statement (its download is queued and never run)');

        // Thirteen hours before: the two links whose checks are claimed or held off, with two logo addresses.
        $at(13 * 60);
        $links['claims'] = $this->savedLink($plaid, $owner, 'claims', [$logos['stored']]);
        $links['backoff'] = $this->savedLink($plaid, $owner, 'backoff', [$logos['backoff']]);
        $step('POST items for links claims and backoff, each first download run by the worker (one logo address each)');

        $at(13 * 60 - 1);
        $this->assertSame(0, Artisan::call('plaid:check-health'));
        foreach (['claims', 'backoff'] as $key) {
            $this->assertSame('investments,liabilities,statements,transactions', DB::table('plaid_items')->where('id', $links[$key])->value('consented_products'), "premise: link {$key} consented to every product");
        }
        $step('plaid:check-health: every link polled (the institution is not due)');

        // Three hours before: a removal whose revoke fails.
        $at(3 * 60);
        $links['removal'] = $this->savedLink($plaid, $owner, 'removal');
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$links['removal'].'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $removal = DB::table('plaid_item_sync_states')->where('plaid_item_id', $links['removal'])->first();
        $this->assertSame(PlaidItemSyncState::STATUS_REMOVING, $removal->status, 'premise: the failed revoke leaves the link removing');
        $this->assertNotNull($removal->next_retry_at, 'premise: the removal has its retry time');
        $step('POST items for link removal and its first download; DELETE items/{id}?keep_data=false; the removal job meets a failed /item/remove');

        // Two hours before: a new link token whose optional product the plan refuses.
        $at(2 * 60);
        $plaid->route('/link/token/create',
            PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT'),
            PlaidResponses::linkTokenCreate('link-sandbox-upgrade-saved'),
        );
        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), [])->assertOk();
        $this->assertSame(1, DB::table('plaid_product_refusals')->count(), 'premise: the refusal is remembered');
        $step('POST link-token: the plan refuses the optional product (liabilities), the retry without it succeeds');

        // An hour before: the two logo addresses fetched, one stored and one refused.
        $at(60);
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(0, Artisan::call('plaid:tend-logos'));
            $this->workSideQueueOnce(self::SIDE_QUEUES['logos']);
            $this->travel(1)->minutes();
        }
        $this->assertSame('stored', DB::table('plaid_merchant_logos')->where('url', $logos['stored'])->value('status'), 'premise: one logo stored');
        $this->assertSame('retrying', DB::table('plaid_merchant_logos')->where('url', $logos['backoff'])->value('status'), 'premise: one logo in back-off');
        $step('plaid:tend-logos and its fetch job, twice: one address stored, one answered 500');

        // Half an hour before: the claims taken and abandoned, then the checks that fail.
        $at(31);
        $claimed = [
            'recurring'   => $this->app->make(RecurringCheckClaims::class)->claim($links['claims'], Carbon::now()),
            'liabilities' => $this->app->make(LiabilityCheckClaims::class)->claim($links['claims'], Carbon::now()),
            'investments' => $this->app->make(InvestmentCheckClaims::class)->claim($links['claims'], Carbon::now()),
            'statements'  => $this->app->make(StatementCheckClaims::class)->claim($links['claims'], Carbon::now()),
        ];
        foreach ($claimed as $kind => $claim) {
            $this->assertNotNull($claim, "premise: the {$kind} check of link claims is claimed");
        }
        $step('the recurring, liability, investment and statement check claims of link claims taken, nothing recorded after them');

        $at(30);
        foreach (['plaid:check-recurring', 'plaid:check-liabilities', 'plaid:check-investments', 'plaid:check-statements'] as $command) {
            $this->assertSame(0, Artisan::call($command));
        }
        foreach (['plaid_recurring_checks', 'plaid_liability_checks', 'plaid_investment_checks', 'plaid_statement_checks'] as $table) {
            $this->assertSame('failed', DB::table($table)->where('plaid_item_id', $links['backoff'])->value('outcome'), "premise: link backoff's {$table} row failed");
        }
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $links['memo'])->count(), 'premise: link memo has its action memo');
        $step('plaid:check-recurring, -liabilities, -investments and -statements: link backoff fails each, link memo is refused for the plan, link doc is listed again, link claims is busy');

        $at(20);
        $download = $this->app->make(StatementDownloadClaims::class)->claim($links['doc'], Carbon::now());
        $this->assertNotNull($download, 'premise: the statement download of link doc is claimed');
        $step('the statement download claim of link doc taken, nothing recorded after it');

        // Eight minutes before: a link whose history is still downloading,
        // its readiness window still open at the capture.
        $at(8);
        $links['history'] = $this->savedLink($plaid, $owner, 'history', [], 'INITIAL_UPDATE_COMPLETE');
        $history = DB::table('plaid_item_sync_states')->where('plaid_item_id', $links['history'])->first();
        $this->assertSame(PlaidItemSyncState::STATUS_SYNCING_HISTORY, $history->status, 'premise: link history is mid-history');
        $this->assertNotNull($history->cursor);
        $this->assertGreaterThan(UpgradeFixtures::CAPTURE_INSTANT, (string) $history->readiness_deadline, 'premise: its readiness deadline is after the capture');
        $step('POST items for link history; its first download ends at INITIAL_UPDATE_COMPLETE');

        // Five minutes before: an active link whose detail re-download is pending, with a third logo address.
        $at(5);
        $links['backfill'] = $this->savedLink($plaid, $owner, 'backfill', [$logos['pending']]);
        $backfillId = (string) DB::table('plaid_item_sync_states')->where('plaid_item_id', $links['backfill'])->value('id');
        $this->assertSame(1, DB::table('plaid_item_sync_states')->where('id', $backfillId)->update(['detail_backfill' => 'pending']));
        $step('POST items for link backfill and its first download; its detail_backfill set to pending by hand');

        $at(4);
        $this->assertSame(0, Artisan::call('plaid:tend-logos'));
        $this->assertSame('pending', DB::table('plaid_merchant_logos')->where('url', $logos['pending'])->value('status'), 'premise: the third address is pending');
        $this->assertSame(0, (int) DB::table('plaid_merchant_logos')->where('url', $logos['pending'])->value('attempts'));
        $step('plaid:tend-logos: the third address found (its fetch job is queued and never run)');

        $this->travelTo($capture);
        $this->assertSame([], $unexpected, 'no Plaid path was asked that the fixture does not script');
        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->where('queue', (string) config('plaid-integration.queue', 'default'))->count(), "the worker's queue is empty");
        $this->assertSame(1, DB::table('plaid_logo_images')->count(), 'one stored image');

        return ['links' => $links, 'logos' => $logos, 'backfill_id' => $backfillId, 'steps' => $steps];
    }

    /**
     * Plaid's answers while the saved state is built, chosen by the access
     * token each request carries. A path nobody scripted is noted in
     * $unexpected and answered with a server error.
     */
    protected function scriptSavedStateAnswers(ScriptedPlaidTransport $plaid, array &$unexpected): void
    {
        $keyOf = function (RequestInterface $request): string {
            $token = (string) (json_decode((string) $request->getBody(), true)['access_token'] ?? '');

            return str_starts_with($token, self::SENTINEL_ACCESS_TOKEN.'-') ? substr($token, strlen(self::SENTINEL_ACCESS_TOKEN) + 1) : '';
        };
        $down = fn () => PlaidResponses::error('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING');
        $surprise = function (string $path, string $key) use (&$unexpected) {
            $unexpected[] = $path.' for link '.$key;

            return PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', status: 500);
        };

        $plaid->routeAlways('/item/get', fn ($request) => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            institutionId: self::SAVED_INSTITUTION,
            consentedProducts: self::SAVED_LINKS[$keyOf($request)]['consented'] ?? ['transactions'],
        ));
        $plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(
            self::SAVED_INSTITUTION,
            'Upgrade Saved Bank',
            products: ['investments', 'liabilities', 'statements', 'transactions'],
        ));
        $plaid->routeAlways('/transactions/recurring/get', fn ($request) => match ($keyOf($request)) {
            'memo'    => PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT'),
            'backoff' => $down(),
            default   => PlaidResponses::recurringGet([], []),
        });
        foreach (['/liabilities/get', '/investments/holdings/get', '/investments/transactions/get'] as $path) {
            $plaid->routeAlways($path, fn ($request) => $keyOf($request) === 'backoff' ? $down() : $surprise($path, $keyOf($request)));
        }
        $plaid->routeAlways('/statements/list', fn ($request) => match ($keyOf($request)) {
            'doc'     => PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-upgrade-doc-checking', [PlaidResponses::statement('stmt-upgrade-doc-1', 11, 2026, '2026-11-30')]),
            ]),
            'backoff' => $down(),
            default   => $surprise('/statements/list', $keyOf($request)),
        });
        $plaid->routeAlways('/statements/refresh', fn () => ['status' => 200, 'body' => ['request_id' => 'req-statements-refresh-upgrade']]);
        $plaid->routeAlways('/item/remove', fn () => PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', status: 500));
    }

    /**
     * One saved-state link made the way a user makes it: POST /items, then
     * the queued first download taken by a real worker. $logoUrls become the
     * logo addresses of its downloaded transactions. Returns the link's id.
     *
     * @param  list<string>  $logoUrls
     */
    protected function savedLink(ScriptedPlaidTransport $plaid, User $owner, string $key, array $logoUrls = [], string $updateStatus = 'HISTORICAL_UPDATE_COMPLETE'): string
    {
        $specs = [];
        $accounts = [];
        foreach (self::SAVED_LINKS[$key]['accounts'] as [$suffix, $type, $subtype]) {
            $id = 'acc-upgrade-'.$key.'-'.$suffix;
            $mask = (string) ++$this->savedStateMask;
            $specs[] = ['id' => $id, 'mask' => $mask, 'type' => $type, 'subtype' => $subtype];
            $accounts[] = PlaidResponses::account($id, name: 'Upgrade '.$key.' '.$suffix, mask: $mask, type: $type, subtype: $subtype);
        }

        $plaid->route('/item/public_token/exchange', PlaidResponses::publicTokenExchange($this->savedStateToken($key), 'item-upgrade-'.$key));
        $response = $this->actingAs($owner, 'api')->postJson($this->api('/items'), [
            'public_token' => 'public-sandbox-upgrade-'.$key,
            'institution'  => ['id' => self::SAVED_INSTITUTION, 'name' => 'Upgrade Saved Bank'],
            'accounts'     => $specs,
        ]);
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $transactions = [PlaidResponses::transaction('tx-upgrade-'.$key, $specs[0]['id'])];
        foreach (array_values($logoUrls) as $i => $url) {
            $transactions[] = PlaidResponses::transaction('tx-upgrade-'.$key.'-logo-'.$i, $specs[0]['id'], logoUrl: $url);
        }
        $plaid->route('/transactions/sync', PlaidResponses::syncPage(added: $transactions, nextCursor: 'cursor-upgrade-'.$key, updateStatus: $updateStatus));
        $plaid->route('/accounts/get', PlaidResponses::accountsGet($accounts, 'item-upgrade-'.$key, self::SAVED_INSTITUTION));

        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        return $itemId;
    }

    /** One real worker takes one job off a queue other than the worker's own. */
    protected function workSideQueueOnce(string $queue): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->where('queue', $queue)->count(), "a job must be queued on {$queue}");

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => $queue,
        ]);
        $this->assertNoFailedJobs();
    }

    protected function savedStateOwner(): User
    {
        return User::forceCreate([
            'id'       => self::SAVED_OWNER_ID,
            'name'     => 'Upgrade Fixture Owner',
            'email'    => 'upgrade-fixture-owner@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }

    protected function saveSavedStateKeys(User $owner): void
    {
        $this->actingAs($owner, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'redirect_uri' => null,
        ])->assertOk();
    }

    protected function savedStateToken(string $key): string
    {
        return self::SENTINEL_ACCESS_TOKEN.'-'.$key;
    }
}
