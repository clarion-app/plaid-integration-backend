<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Sync\LiabilityStatus;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * An existing link gains liability detail in one consent step and nothing
 * else about it moves. The link is made the way a user makes
 * one (POST /items, then two queued downloads that add, modify and remove
 * transactions) and put in the state a link made before this feature is in.
 * The step runs on the HTTP kernel (POST /link-token, then POST
 * /items/{id}/repaired); Plaid's answers to its two calls come from the local
 * stand-in through the real Guzzle client; the check that follows is the real
 * `plaid:check-liabilities`.
 */
class ConsentJourneyTest extends TestCase
{
    use ConsentsLiabilities;

    /** @var array<string, list<?string>> the cursor each download request carried, per link key */
    private array $cursorsSent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConsent();
    }

    /** Everything of a listed link except what a consent step may change. */
    private function untouched(array $item): array
    {
        return Arr::except($item, ['consented_products', 'consented_products_at', 'liabilities']);
    }

    #[Test]
    public function a_link_from_before_the_feature_is_offered_the_action_and_is_otherwise_what_it_was(): void
    {
        $this->useScript();
        $id = $this->linkWithTransactions($this->owner, $this->plaid, 'main');
        $snapshot = $this->linkSnapshot($id);
        $listed = $this->untouched($this->listedItem($this->owner, $id));
        $this->assertNotEmpty($snapshot['transactions'], 'premise: the link has downloaded transactions');
        $this->assertCount(4, $snapshot['transactions'], 'premise: three added, one modified, one removed, one added later');

        $this->predateLiabilities($id);

        $item = $this->listedItem($this->owner, $id);
        $this->assertSame('not_consented', $item['liabilities']['state']);
        $this->assertTrue($item['liabilities']['consent_offered'], 'the action is offered');
        $this->assertSame(LiabilityStatus::NOT_CONSENTED_MESSAGE, $item['liabilities']['message']);
        $this->assertSame(['transactions'], $item['consented_products']);
        $this->assertArrayHasKey('consented_products_at', $item);
        $this->assertNull($item['consented_products_at']);
        $this->assertSame($snapshot, $this->linkSnapshot($id), 'the link\'s rows are what they were');
        $this->assertSame($listed, $this->untouched($item), 'everything else the screen shows is what it was');
    }

    #[Test]
    public function starting_the_step_asks_plaid_for_additional_consent_only_and_records_a_started_step_and_nothing_else(): void
    {
        $id = $this->preFeatureLink();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-consent-start'));

        $response = $this->startConsent($id);

        $response->assertOk();
        $this->assertSame(['link_token', 'expiration'], array_keys($response->json()));
        $this->assertSame('link-sandbox-consent-start', $response->json('link_token'));

        $calls = $this->standInCalls(self::TOKEN_PATH);
        $this->assertCount(1, $calls, 'one token request');
        $body = $calls[0]['body'];
        $this->assertSame($this->accessTokenFor('main'), $body['access_token'], 'the link\'s own access token');
        $this->assertArrayHasKey('additional_consented_products', $body);
        $this->assertSame(['liabilities'], $body['additional_consented_products']);
        $this->assertArrayNotHasKey('products', $body, 'update mode names no required products');
        $this->assertArrayNotHasKey('optional_products', $body);
        $this->assertCount(1, $this->server->requests(), 'nothing else was asked of Plaid');

        $step = $this->stepOf($id);
        $this->assertNotNull($step, 'the step row exists');
        $this->assertSame('started', $step['state']);
        $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse($step['started_at'])->toDateTimeString());
        $this->assertSame(0, (int) $step['confirm_attempts']);
        $this->assertNull($step['confirmed_at']);

        $this->assertSame($before, $this->linkSnapshot($id), 'starting changes nothing of the link');
        $this->assertSame($listed, $this->listedItem($this->owner, $id), 'and nothing it shows');
        $this->assertSame([], $this->queuedJobPayloads(), 'no job was queued');
    }

    #[Test]
    public function completing_with_liabilities_reported_records_both_products_and_changes_nothing_else_of_the_link(): void
    {
        $id = $this->preFeatureLink();
        $before = $this->linkSnapshot($id);
        $scripted = $this->plaid->requestCount();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports(['liabilities', 'transactions']));

        $this->startConsent($id)->assertOk();
        $claimedAt = Carbon::now();
        $response = $this->finishConsent($id);

        $this->assertConsentAnswer($response, 'granted', ConsentCatalog::GRANTED);
        $this->assertSame(['liabilities', 'transactions'], $response->json('data.consented_products'));
        $this->assertSame($id, $response->json('data.id'));
        $this->assertSame($claimedAt->toIso8601ZuluString(), $response->json('data.consented_products_at'));

        $this->assertCount(1, $this->standInCalls(self::ITEM_PATH), 'exactly one /item/get');
        $this->assertSame($this->accessTokenFor('main'), $this->standInCalls(self::ITEM_PATH)[0]['body']['access_token']);
        $this->assertCount(2, $this->server->requests(), 'the token and the confirmation, nothing else');
        $this->assertSame($scripted, $this->plaid->requestCount(), 'no download was asked of Plaid');

        $step = $this->stepOf($id);
        $this->assertSame('idle', $step['state']);
        $this->assertSame('granted', $step['outcome']);
        $this->assertSame($claimedAt->toDateTimeString(), Carbon::parse($step['confirmed_at'])->toDateTimeString(), 'confirmed at the claim time');
        $this->assertSame([], $this->queuedJobPayloads(), 'the completion queued no job');
        $this->assertSame(['liabilities,transactions', $claimedAt->toDateTimeString()], [$this->recordOf($id)[0], Carbon::parse($this->recordOf($id)[1])->toDateTimeString()]);

        $this->assertSame($before, $this->linkSnapshot($id), 'transactions, cursor, sync state, accounts and the link row are as they were');
        $item = $this->listedItem($this->owner, $id);
        $this->assertSame('active', $item['status']);
        $this->assertNull($item['message']);
    }

    #[Test]
    public function a_link_whose_health_was_checked_keeps_every_health_column_the_poll_row_and_connection_health_byte_for_byte(): void
    {
        $this->useScript();
        $id = $this->linkWithTransactions($this->owner, $this->plaid, 'main');

        // The link needed a new sign-in and was repaired (repaired_at, the recheck, one download), then
        // checked: a success that stores the expiry and both bank times, then a failure that stores the problem.
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-main-3')], $this->accountList('main'));
        $this->travel(3)->minutes();
        $this->plaid->routeAlways(self::ITEM_PATH, fn () => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addDays(90)->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            lastFailure: Carbon::now()->subHours(2)->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
        ));
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution());
        $this->assertSame(0, $this->runHealthCheck());
        $this->travel(14)->hours();
        $this->useStandIn();
        $this->itemAnswers($this->plaidFails());
        $this->assertSame(0, $this->runHealthCheck());

        $health = ['consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at', 'health_checked_at', 'health_problem', 'repaired_at', 'institution_id'];
        $stored = (array) DB::table('plaid_items')->where('id', $id)->first($health);
        foreach ($health as $column) {
            $this->assertNotNull($stored[$column], "premise: {$column} holds a value");
        }
        $poll = DB::table('plaid_item_health_polls')->where('plaid_item_id', $id)->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(1, $poll, 'premise: the link has its poll row');
        $this->predateLiabilities($id);
        $served = $this->listedItem($this->owner, $id)['connection_health'];
        $this->assertNotNull($served['problem'], 'premise: the served health shows the problem');
        $this->assertNotNull($served['consent_expires_at']);
        $before = $this->linkSnapshot($id);

        // The confirmation's answer carries a different expiry and different bank times: none may be written.
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers(['mode' => 'ok_json', 'body' => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addDays(10)->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subMinutes(5)->toIso8601ZuluString(),
            lastFailure: Carbon::now()->subMinutes(1)->toIso8601ZuluString(),
            institutionId: 'ins_other',
            consentedProducts: ['liabilities', 'transactions'],
        )['body']]);
        $this->travel(1)->minutes();

        $this->assertConsentAnswer($this->completeConsent($this->owner, $id), 'granted', ConsentCatalog::GRANTED);

        $this->assertSame($stored, (array) DB::table('plaid_items')->where('id', $id)->first($health), 'every connection-health column is byte for byte');
        $this->assertSame($poll, DB::table('plaid_item_health_polls')->where('plaid_item_id', $id)->get()->map(fn ($r) => (array) $r)->all(), 'the poll row is byte for byte');
        $this->assertSame($served, $this->listedItem($this->owner, $id)['connection_health'], 'connection_health is byte for byte');
        $this->assertSame($before, $this->linkSnapshot($id), 'and so is the rest of the link');
        $this->assertSame(['liabilities,transactions'], [$this->recordOf($id)[0]], 'the record changed');
        $this->assertNotNull($this->recordOf($id)[1]);
        $this->assertSame([], $this->queuedJobPayloads(), 'no job was queued');
    }

    #[Test]
    public function the_detail_appears_within_one_run_and_the_next_download_is_the_one_a_link_without_consent_gets(): void
    {
        $main = $this->preFeatureLink('main');
        $control = $this->preFeatureLink('ctl');
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());

        $this->assertConsentAnswer($this->completeConsent($this->owner, $main), 'granted', ConsentCatalog::GRANTED);

        $this->useScript();
        $this->answerCardOfEachLink($this->plaid);
        $this->assertSame([], $this->liabilityRequests($this->plaid), 'premise: the completion asked nothing');
        $this->runLiabilityCheck();

        $this->assertSame([$this->accessTokenFor('main')], $this->liabilityRequestTokens($this->plaid), 'one run asked once, for the consented link only');
        $card = $this->accountOf($this->listedItem($this->owner, $main), $this->owner, 'acc-main-card');
        $this->assertNotNull($card['liability'], 'the detail is shown');
        $this->assertSame('credit', $card['liability']['kind']);
        $this->assertNull($this->accountOf($this->listedItem($this->owner, $control), $this->owner, 'acc-ctl-card')['liability'], 'the control link has none');

        // The following sweep downloads both links; each is told the same thing.
        $this->plaid->routeAlways('/transactions/sync', function ($request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $key = $this->linkKeyOfToken((string) $body['access_token']);
            $this->cursorsSent[$key][] = $body['cursor'] ?? null;

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key.'-5', 'acc-'.$key.'-card', 5.25)],
                nextCursor: 'cursor-'.$key.'-3',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $this->plaid->routeAlways('/accounts/get', function ($request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $key = $this->linkKeyOfToken((string) $body['access_token']);
            return PlaidResponses::accountsGet($this->accountList($key));
        });
        $this->runSweep(61, 61);
        $this->assertNoFailedJobs();

        $this->assertSame(['main', 'ctl'], array_keys(array_replace(['main' => 0, 'ctl' => 0], $this->cursorsSent)), 'premise: both links were downloaded');
        $this->assertSame(
            array_map(fn (?string $cursor) => str_replace('ctl', 'K', (string) $cursor), $this->cursorsSent['ctl']),
            array_map(fn (?string $cursor) => str_replace('main', 'K', (string) $cursor), $this->cursorsSent['main']),
            'the same download calls, from the same cursor'
        );
        $this->assertSame(['cursor-main-2'], $this->cursorsSent['main']);

        $set = fn (string $itemId, string $key) => array_map(
            fn (array $row) => ['id' => str_replace($key, 'K', $row['plaid_transaction_id']), 'amount' => $row['amount'], 'removed' => $row['deleted_at'] !== null],
            $this->linkSnapshot($itemId)['transactions'],
        );
        $withConsent = $set($main, 'main');
        $withoutConsent = $set($control, 'ctl');
        usort($withConsent, fn ($a, $b) => strcmp($a['id'], $b['id']));
        usort($withoutConsent, fn ($a, $b) => strcmp($a['id'], $b['id']));
        $this->assertSame($withoutConsent, $withConsent, 'the transaction set is the control\'s');
        $this->assertCount(5, $withConsent, 'no transaction is lost or duplicated: tx-1 to tx-5');
        $this->assertSame(5, count(array_unique(array_column($withConsent, 'id'))), 'each exactly once');
        $this->assertSame(['tx-K-3'], array_column(array_filter($withConsent, fn ($t) => $t['removed']), 'id'), 'the removal stays removed');
        $this->assertSame('cursor-ctl-3', DB::table('plaid_item_sync_states')->where('plaid_item_id', $control)->value('cursor'), 'the cursor moved the same way');
        $this->assertSame('cursor-main-3', DB::table('plaid_item_sync_states')->where('plaid_item_id', $main)->value('cursor'));
    }

    // ---- download interaction (G5, D30, G33, D36) ---------------------------

    /** A real Plaid failure of every download, answered by the stand-in through the real client. */
    private function downloadsFailWith(array $behaviour): void
    {
        $this->useStandIn();
        $this->server->scriptFor('/transactions/sync', $behaviour);
    }

    private function loginRequired(): array
    {
        return ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED'];
    }

    /** @return array<string, mixed> the sync-state columns a consent step must not move */
    private function retryOf(string $itemId): array
    {
        $row = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();

        return Arr::only($row, ['status', 'retry_count', 'next_retry_at', 'last_attempt_at', 'last_error_code', 'last_error_message', 'attention_reason', 'cursor']);
    }

    private function stateOf(string $itemId): object
    {
        return DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();
    }

    #[Test]
    public function a_failed_link_with_a_pending_retry_keeps_its_retry_time_the_ladder_and_every_health_column_through_a_consent_step(): void
    {
        $this->useScript();
        $main = $this->linkWithTransactions($this->owner, $this->plaid, 'main');
        $ctl = $this->linkWithTransactions($this->owner, $this->plaid, 'ctl');

        // Real health checks: a success that stores the expiry and the bank times, then a failure.
        $this->travel(3)->minutes();
        $this->plaid->routeAlways(self::ITEM_PATH, fn () => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addDays(90)->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            lastFailure: Carbon::now()->subHours(2)->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
        ));
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution());
        $this->assertSame(0, $this->runHealthCheck());
        $this->travel(14)->hours();
        $this->useStandIn();
        $this->itemAnswers($this->plaidFails());
        $this->assertSame(0, $this->runHealthCheck());

        // A real transient download failure of both links, in the same sweep.
        $this->downloadsFailWith($this->plaidFails());
        $this->requestSync($main);
        $this->requestSync($ctl);
        $this->workQueueOnce();
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        foreach ([$main, $ctl] as $id) {
            $state = $this->stateOf($id);
            $this->assertSame('failed', $state->status, 'premise: the download failed');
            $this->assertSame(1, (int) $state->retry_count);
            $this->assertNotNull($state->next_retry_at, 'premise: a retry is pending');
        }
        $this->predateLiabilities($main);
        $this->predateLiabilities($ctl);

        $health = ['consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at', 'health_checked_at', 'health_problem', 'repaired_at', 'institution_id'];
        $stored = (array) DB::table('plaid_items')->where('id', $main)->first($health);
        $this->assertNotNull($stored['health_problem'], 'premise: the failed check stored its problem');
        $this->assertNotNull($stored['consent_expires_at']);
        $poll = DB::table('plaid_item_health_polls')->where('plaid_item_id', $main)->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(1, $poll, 'premise: the link has its poll row');
        $served = $this->listedItem($this->owner, $main)['connection_health'];
        $this->assertNotNull($served['problem'], 'premise: the served health shows the problem');
        $retry = $this->retryOf($main);
        $before = $this->linkSnapshot($main);
        $this->assertSame('failed', $this->listedItem($this->owner, $main)['status']);

        // The step, with answers that differ from everything stored.
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers(['mode' => 'ok_json', 'body' => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addDays(10)->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subMinutes(5)->toIso8601ZuluString(),
            lastFailure: null,
            institutionId: 'ins_other',
            consentedProducts: ['liabilities', 'transactions'],
        )['body']]);
        $this->travel(30)->seconds();
        $this->assertConsentAnswer($this->completeConsent($this->owner, $main), 'granted', ConsentCatalog::GRANTED);

        $this->assertSame($retry, $this->retryOf($main), 'the retry time, count and error are exactly as they were');
        $this->assertSame($stored, (array) DB::table('plaid_items')->where('id', $main)->first($health), 'every health column is byte for byte');
        $this->assertSame($poll, DB::table('plaid_item_health_polls')->where('plaid_item_id', $main)->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($served, $this->listedItem($this->owner, $main)['connection_health'], 'connection_health is byte for byte');
        $this->assertSame($before, $this->linkSnapshot($main));
        $this->assertSame('liabilities,transactions', $this->recordOf($main)[0]);
        $this->assertSame([], $this->queuedJobPayloads(), 'no job was queued');

        // The ladder goes on exactly as for the link that took no step.
        $this->assertSame($this->retryOf($ctl)['next_retry_at'], $retry['next_retry_at'], 'premise: both links were due at the same moment');
        $ladder = array_values(config('plaid-integration.retry_ladder_minutes'));
        for ($i = 1; $i <= 2; $i++) {
            $this->travelTo(Carbon::parse((string) $this->stateOf($main)->next_retry_at));
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('plaid:sync-items'));
            $this->assertSame(2, DB::table('jobs')->count(), "both links are downloaded again, round {$i}");
            $this->workQueueOnce();
            $this->workQueueOnce();
            $this->assertNoFailedJobs();
            $ranAt = Carbon::now();
            $this->assertSame($i + 1, (int) $this->stateOf($main)->retry_count, 'retry_count follows the ladder');
            $this->assertSame($ranAt->copy()->addMinutes($ladder[$i])->toDateTimeString(), Carbon::parse((string) $this->stateOf($main)->next_retry_at)->toDateTimeString());
            $this->assertSame(
                Arr::only($this->retryOf($ctl), ['status', 'retry_count', 'next_retry_at', 'last_error_code']),
                Arr::only($this->retryOf($main), ['status', 'retry_count', 'next_retry_at', 'last_error_code']),
                'the same as the link that took no step'
            );
        }
        $this->assertSame($stored, (array) DB::table('plaid_items')->where('id', $main)->first($health), 'and the health columns are still untouched');
    }

    #[Test]
    public function a_link_whose_first_history_is_still_downloading_shows_no_action_and_makes_no_request_until_the_history_is_complete(): void
    {
        $this->useScript();
        $id = $this->linkWithTransactions($this->owner, $this->plaid, 'main', historyComplete: false);
        $this->assertSame('syncing_history', $this->stateOf($id)->status, 'premise: the history is still downloading');
        $this->predateLiabilities($id);
        $this->plaid->routeAlways(self::LIABILITIES_PATH, fn () => PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-main-card')]));
        $before = $this->linkSnapshot($id);

        $item = $this->listedItem($this->owner, $id);
        $this->assertSame('waiting', $item['liabilities']['state']);
        $this->assertSame(LiabilityStatus::WAITING_HISTORY_MESSAGE, $item['liabilities']['message']);
        $this->assertSame("Liability details will appear after this link's transactions have downloaded", rtrim(LiabilityStatus::WAITING_HISTORY_MESSAGE, '.'));
        $this->assertFalse($item['liabilities']['consent_offered'], 'no action');
        $this->startConsent($id)->assertStatus(409)->assertJsonPath('error', 'waiting');
        $this->assertNull($this->stepOf($id), 'no step was started');

        // Even a link the bank reports as consented is not asked while it downloads.
        $this->recordConsent([$id]);
        for ($hour = 0; $hour < 3; $hour++) {
            $this->runLiabilityCheck();
            $this->travel(1)->hours();
        }
        $this->assertSame([], $this->liabilityRequests($this->plaid), 'no request');
        $this->assertSame(0, DB::table('plaid_liability_checks')->count(), 'and no check row');
        $this->assertSame('waiting', $this->listedItem($this->owner, $id)['liabilities']['state']);
        $this->recordConsent([$id], 'transactions');
        $this->assertSame($before['transactions'], $this->linkSnapshot($id)['transactions']);

        // The history completes.
        $this->syncAgain($id, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-main-3', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $this->accountList('main'));
        $item = $this->listedItem($this->owner, $id);
        $this->assertSame('not_consented', $item['liabilities']['state']);
        $this->assertTrue($item['liabilities']['consent_offered'], 'the action is offered now');
        $this->assertSame([], $this->liabilityRequests($this->plaid), 'completing the history asked nothing');
    }

    #[Test]
    public function a_link_that_needs_attention_offers_repair_and_hides_consent_and_after_repair_and_a_download_it_offers_consent_and_the_checks_stay_within_their_limits(): void
    {
        $this->useScript();
        $id = $this->linkWithTransactions($this->owner, $this->plaid, 'main');
        $this->predateLiabilities($id);

        // A real ITEM_LOGIN_REQUIRED on the next download.
        $this->downloadsFailWith($this->loginRequired());
        $this->requestSync($id);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $item = $this->listedItem($this->owner, $id);
        $this->assertSame(['needs_attention', 'ITEM_LOGIN_REQUIRED'], [$item['status'], $item['attention_reason']], 'premise: a real login failure');
        $this->assertSame(['paused', false], [$item['liabilities']['state'], $item['liabilities']['consent_offered']], 'consent is hidden');
        $this->assertSame(LiabilityStatus::PAUSED_LINK_MESSAGE, $item['liabilities']['message']);
        $this->startConsent($id)->assertStatus(409)->assertJsonPath('error', 'needs_repair');
        $this->assertNull($this->stepOf($id), 'no step was taken');

        // Repair is offered: the update-mode token is issued.
        $this->tokenAnswers($this->tokenOk('link-sandbox-repair-1'));
        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair']);
        $response->assertOk();
        $this->assertSame('link-sandbox-repair-1', $response->json('link_token'));
        $this->assertArrayNotHasKey('additional_consented_products', $this->standInCalls(self::TOKEN_PATH)[0]['body'], 'repair asks for no product');

        // Repaired, then a successful download: consent is offered again.
        $this->travel(1)->minutes();
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
        $this->useScript();
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-main-3', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $this->accountList('main'));
        $item = $this->listedItem($this->owner, $id);
        $this->assertSame('active', $item['status']);
        $this->assertSame(['not_consented', true], [$item['liabilities']['state'], $item['liabilities']['consent_offered']]);

        // The step, then checks within their limits.
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());
        $this->assertConsentAnswer($this->completeConsent($this->owner, $id), 'granted', ConsentCatalog::GRANTED);
        $this->useScript();
        $this->answerCardOfEachLink($this->plaid);
        $start = Carbon::now();
        for ($minute = 0; $minute < 26 * 60; $minute += 5) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->runLiabilityCheck();
        }
        $times = $this->liabilityRequestTimes($this->plaid);
        $this->assertSame([$start->getTimestamp(), $start->getTimestamp() + 86400], $times, 'one request at the next run and one a day later');
        $this->assertNotNull($this->accountOf($this->listedItem($this->owner, $id), $this->owner, 'acc-main-card')['liability']);
    }

    #[Test]
    public function a_link_whose_bank_permission_expires_pauses_its_detail_and_its_checks_and_resumes_after_repair_and_a_new_expiry(): void
    {
        $this->useScript();
        $id = $this->linkWithTransactions($this->owner, $this->plaid, 'main');
        $this->predateLiabilities($id);

        // A real health check reports liabilities and a permission that ends in an hour.
        $this->plaid->routeAlways(self::ITEM_PATH, fn () => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addHour()->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subMinutes(10)->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(products: ['liabilities', 'transactions']));
        $this->answerCardOfEachLink($this->plaid);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame('liabilities,transactions', $this->recordOf($id)[0], 'premise: the health check recorded the product');
        $this->assertSame('expiring_soon', $this->listedItem($this->owner, $id)['connection_health']['consent_state']);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'premise: the detail was asked for and stored');
        $card = $this->accountOf($this->listedItem($this->owner, $id), $this->owner, 'acc-main-card')['liability'];
        $this->assertNotNull($card, 'premise: stored detail');

        // Two hours on: the permission has run out.
        $this->travel(2)->hours();
        $item = $this->listedItem($this->owner, $id);
        $this->assertSame(['needs_attention', 'consent_expired'], [$item['status'], $item['attention_reason']], 'spec 140\'s computed overlay, unchanged');
        $this->assertSame('expired', $item['connection_health']['consent_state']);
        $this->assertSame('paused', $item['liabilities']['state']);
        $this->assertSame(LiabilityStatus::PAUSED_LINK_MESSAGE, $item['liabilities']['message']);
        $this->assertFalse($item['liabilities']['consent_offered']);
        $this->assertSame($card, $this->accountOf($item, $this->owner, 'acc-main-card')['liability'], 'the stored detail is still served');
        $asked = count($this->liabilityRequests($this->plaid));
        $expiredAt = Carbon::now();
        for ($hour = 1; $hour <= 24; $hour++) {
            $this->travelTo($expiredAt->copy()->addHours($hour));
            $this->runLiabilityCheck();
        }
        $this->assertCount($asked, $this->liabilityRequests($this->plaid), 'no request over the next 24 hours');
        $this->assertSame('paused', $this->listedItem($this->owner, $id)['liabilities']['state']);

        // Repaired through the real endpoints, then a health check with a new expiry.
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-repair-2'));
        $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair'])->assertOk();
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
        $this->useScript();
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-main-3', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $this->accountList('main'));
        $this->assertSame('awaiting_check', $this->listedItem($this->owner, $id)['connection_health']['consent_state'], 'the overlay ends through awaiting_check');
        $this->assertNotSame('paused', $this->listedItem($this->owner, $id)['liabilities']['state'], 'the link is no longer paused');

        $this->plaid->routeAlways(self::ITEM_PATH, fn () => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addDays(90)->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subMinutes(10)->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->assertSame(0, $this->runHealthCheck());
        $item = $this->listedItem($this->owner, $id);
        $this->assertSame('ok', $item['connection_health']['consent_state']);
        $this->assertSame('active', $item['status']);
        $this->assertNotSame('paused', $item['liabilities']['state']);

        // The next due run asks once, within the limits.
        $this->assertSame(0, $this->runLiabilityCheck());
        $this->assertCount($asked + 1, $this->liabilityRequests($this->plaid), 'one request');
        $this->assertSame(0, $this->runLiabilityCheck());
        $this->assertCount($asked + 1, $this->liabilityRequests($this->plaid), 'and not a second in the same run window');
        $this->assertSame('current', $this->listedItem($this->owner, $id)['liabilities']['state']);
    }
}
