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
}
