<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\BuildsRolloutLinks;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Links that exist before investments are unchanged. A link made the spec 137
 * way answers the four reads as the code that predates the liability and the
 * investment features answered them (the recorded answers, with the keys the
 * features added taken out); the same link, its card detail and recurring
 * streams read the same before and after investment data is stored for it,
 * and `GET /transactions` never lists an investment transaction; over a
 * simulated day of sweeps, health checks, recurring checks and the liability
 * and investment commands, no investment request is made until the health
 * check records the consent, and then only for the link that has an
 * investment account.
 */
class InvestmentRolloutTest extends TestCase
{
    use BuildsRolloutLinks;
    use ChecksInvestments, ChecksLiabilities, ChecksRecurring {
        ChecksLiabilities::linkSnapshot insteadof ChecksInvestments;
        ChecksLiabilities::linkKeyOfToken insteadof ChecksInvestments;
    }

    private const DAY_MINUTES = 1440;

    private const STEP_MINUTES = 5;

    private function golden(): string
    {
        $path = __DIR__.'/../../Support/Fixtures/rollout/answers-before-liabilities.json';
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    #[Test]
    public function the_four_reads_of_a_link_made_the_spec_137_way_are_byte_identical_to_the_recorded_answers_once_the_added_keys_are_removed(): void
    {
        $this->buildRolloutLink();
        $this->predateInvestments($this->rolloutItemId, allowEmpty: true);

        $answers = $this->rolloutAnswers();

        $this->assertSame($this->golden(), $this->normalizedRolloutJson($answers)."\n", 'what the screens read is what it was');
        $item = $answers['show']['data'];
        $this->assertArrayHasKey('investments', $item, 'the one key the feature adds');
        $this->assertSame('not_applicable', $item['investments']['state'], 'a link without an investment account has nothing to add');
        $this->assertFalse($item['investments']['consent_offered']);
        $this->assertSame($item['investments'], $answers['items']['data'][0]['investments']);
        $this->assertSame(0, DB::table('plaid_securities')->count() + DB::table('plaid_investment_accounts')->count() + DB::table('plaid_investment_receipts')->count() + DB::table('plaid_investment_transactions')->count() + DB::table('plaid_investment_checks')->count() + DB::table('plaid_investment_owner_locks')->count());
    }

    /** @return string the four reads, JSON-normalised with the added keys removed */
    private function readsOfTheLink(User $owner, string $itemId): string
    {
        $this->rolloutOwner = $owner;
        $this->rolloutItemId = $itemId;

        return $this->normalizedRolloutJson($this->rolloutAnswers());
    }

    #[Test]
    public function every_existing_read_answers_the_same_after_investment_data_is_stored_for_the_link_and_never_lists_an_investment_transaction(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkWithInvestmentAccounts($owner, $plaid);
        $this->predateInvestments($itemId, allowEmpty: true);

        // Liability detail on the card and one recurring stream, both made the way they are made.
        $this->recordConsent([$itemId]);
        $this->answerLiabilities($plaid, PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-card')]));
        $this->runLiabilityCheck();
        $this->assertSame(1, DB::table('plaid_liabilities')->count(), 'premise: the card has its detail');
        $this->answerStreams($plaid, [PlaidResponses::stream(['stream_id' => 'RO-IN', 'account_id' => 'acc-checking', 'description' => 'ROLLOUT PAY', 'transaction_ids' => ['tx-inv-1']])]);
        $this->assertSame(0, Artisan::call('plaid:check-recurring'));
        $this->assertSame(1, DB::table('plaid_recurring_streams')->count(), 'premise: the stream is stored');
        $before = $this->readsOfTheLink($owner, $itemId);
        $cardBefore = $this->accountOf($this->listedItem($owner, $itemId), $owner, 'acc-card')['liability'];
        $this->assertIsArray($cardBefore, 'premise: the card shows its detail');
        $bank = $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->assertSame(1, $bank->json('meta.total'), 'premise: one bank transaction');

        // Consent to investments is reported, the check runs and stores holdings, securities and a transaction.
        $this->recordInvestmentConsent([$itemId], 'investments,liabilities,transactions');
        $this->answerHoldings($plaid, $this->fullHoldingsAnswer());
        $this->answerInvestmentEntries($plaid, fn () => [
            PlaidResponses::investmentTransaction('itx-a', 'acc-brokerage', 'sec-fund', '2026-12-05', ['name' => 'BUY Rollout Fund']),
            PlaidResponses::investmentTransaction('itx-b', 'acc-401k', 'sec-cash', '2026-12-04', ['name' => 'DIVIDEND Rollout Fund']),
        ]);
        $this->runInvestmentCheck();
        $snapshot = $this->investmentSnapshot($itemId);
        $this->assertCount(2, $snapshot['transactions'], 'premise: the investment transactions are stored');
        $this->assertCount(3, $snapshot['accounts'], 'premise: and the holdings of the three accounts');

        $after = $this->readsOfTheLink($owner, $itemId);

        $this->assertSame($before, $after, 'items, the link, transactions and recurring read as they did before');
        $this->assertSame($cardBefore, $this->accountOf($this->listedItem($owner, $itemId), $owner, 'acc-card')['liability'], 'and so does the liability detail');
        $transactions = $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->assertSame(1, $transactions->json('meta.total'), 'GET /transactions still counts the bank transaction only');
        foreach (['BUY Rollout Fund', 'DIVIDEND Rollout Fund', 'itx-a', 'itx-b'] as $word) {
            $this->assertStringNotContainsString($word, $transactions->getContent(), "no investment transaction in the list: {$word}");
        }
        $this->actingAs($owner, 'api')->getJson($this->api('/transactions').'?q='.urlencode('Rollout Fund'))->assertOk()->assertJsonPath('meta.total', 0);
    }

    // ---- a simulated day ----------------------------------------------------

    /** @var array<string, string> access token => link key */
    private array $keysByToken = [];

    /** @var list<string> the consented products /item/get reports, by link key */
    private array $reported = ['inv' => ['transactions'], 'plain' => ['transactions']];

    private function keyOf(RequestInterface $request): string
    {
        $body = json_decode((string) $request->getBody(), true) ?? [];

        return $this->keysByToken[$body['access_token'] ?? ''] ?? 'unknown';
    }

    private function workDueJobs(): void
    {
        for ($guard = 0; $guard < 10; $guard++) {
            $due = DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', Carbon::now()->getTimestamp())->count();
            if ($due === 0) {
                return;
            }
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.queue', 'default')]);
        }
    }

    /** @param int $minutes simulated time to pass, in steps of five minutes */
    private function runDay(int $minutes): void
    {
        for ($elapsed = 0; $elapsed < $minutes; $elapsed += self::STEP_MINUTES) {
            $this->travel(self::STEP_MINUTES)->minutes();
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->assertSame(0, $this->runHealthCheck());
            $this->assertSame(0, $this->runRecurringCheck());
            $this->assertSame(0, $this->runLiabilityCheck());
            $this->assertSame(0, $this->runInvestmentCheck());
            $this->workDueJobs();
        }
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function over_a_simulated_day_no_investment_request_is_made_until_consent_is_recorded_and_then_only_for_the_link_with_an_investment_account(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $inv = $this->linkInvestmentsLink($user, $plaid, 'inv', [['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']]);
        $plain = $this->linkInvestmentsLink($user, $plaid, 'plain', [['checking', 'depository', 'checking']]);
        foreach (['inv', 'plain'] as $key) {
            $this->keysByToken[$this->accessTokenFor($key)] = $key;
        }
        $this->predateInvestments($inv, allowEmpty: true);
        $this->predateInvestments($plain, allowEmpty: true);
        $this->predateLiabilities($inv);
        $this->predateLiabilities($plain);

        $shapes = [
            'inv'   => [['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']],
            'plain' => [['checking', 'depository', 'checking']],
        ];
        $syncs = [];
        $this->scriptHealth(
            $plaid,
            item: fn (array $body) => PlaidResponses::itemGet(
                lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
                institutionId: 'ins_fixture_1',
                consentedProducts: $this->reported[$this->keysByToken[$body['access_token'] ?? ''] ?? 'plain'],
            ),
            institution: fn (array $body) => PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), products: ['investments', 'liabilities', 'transactions']),
        );
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use (&$syncs) {
            $key = $this->keyOf($request);
            $syncs[$key] = ($syncs[$key] ?? 0) + 1;

            return PlaidResponses::syncPage(added: [], nextCursor: "cursor-{$key}-{$syncs[$key]}", updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
        });
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) use ($shapes) {
            $key = $this->keyOf($request);

            return PlaidResponses::accountsGet(array_map(
                fn (array $a) => PlaidResponses::account('acc-'.$key.'-'.$a[0], name: 'Fixture '.$a[0], mask: $this->maskFor($key.'-'.$a[0]), type: $a[1], subtype: $a[2]),
                $shapes[$key],
            ));
        });
        $this->answerStreams($plaid);
        $this->answerHoldings($plaid, $this->brokerageHoldingsFor('inv', 1));
        $this->answerInvestmentEntries($plaid, fn () => []);

        $this->runDay(self::DAY_MINUTES);

        $investmentPaths = fn () => array_values(array_filter($plaid->paths(), fn (string $p) => str_contains($p, 'investment')));
        $this->assertSame([], $investmentPaths(), 'no investment request in a day of everything else running');
        $this->assertGreaterThan(20, $syncs['inv'] ?? 0, 'premise: the day downloaded hourly or more');
        $this->assertGreaterThan(0, count($plaid->bodiesFor('/item/get')), 'premise: health checks asked Plaid');
        $this->assertSame(0, DB::table('plaid_investment_checks')->count() + DB::table('plaid_consent_steps')->count() + DB::table('plaid_product_refusals')->count() + DB::table('plaid_investment_accounts')->count() + DB::table('plaid_securities')->count(), 'no check row, step, refusal or data');
        $items = array_column($this->listItems($user), null, 'id');
        $this->assertSame(['not_consented', true], [$items[$inv]['investments']['state'], $items[$inv]['investments']['consent_offered']], 'the action is offered on the link with an investment account');
        $this->assertSame(['not_applicable', false], [$items[$plain]['investments']['state'], $items[$plain]['investments']['consent_offered']], 'and not on the other');
        $this->assertSame(['transactions'], $items[$inv]['consented_products']);

        // The bank now reports the product for the link with the account (and, wrongly or not, for the other).
        $this->reported = ['inv' => ['investments', 'transactions'], 'plain' => ['investments', 'transactions']];
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        $this->travelTo(Carbon::parse((string) $dueAt)->addMinute());
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame([], $investmentPaths(), 'the health check itself asks for nothing');
        $this->assertSame(0, $this->runInvestmentCheck());

        $held = array_count_values($this->investmentRequestTokens($plaid));
        $this->assertSame([$this->accessTokenFor('inv') => 1], $held, 'the link with an investment account was asked once, the other never');
        $this->assertSame([], $plaid->unscriptedCalls());
        $again = $this->listItems($user);
        $this->assertSame('current', array_column($again, null, 'id')[$inv]['investments']['state']);
    }

    // ---- the upgrade, from links made before the feature ---------------------

    /** Two links made the spec 137 way and put in the state the migration leaves them in: one with a brokerage, one with only checking. */
    private function upgradedLinks(User $user, ScriptedPlaidTransport $plaid): array
    {
        $inv = $this->linkInvestmentsLink($user, $plaid, 'inv', [['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']]);
        $plain = $this->linkInvestmentsLink($user, $plaid, 'plain', [['checking', 'depository', 'checking']]);
        $this->predateInvestments($inv, allowEmpty: true);
        $this->predateInvestments($plain, allowEmpty: true);
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $inv)->value('consented_products'), 'premise: the record names only transactions');

        return [$inv, $plain];
    }

    #[Test]
    public function two_links_made_before_the_feature_ask_nothing_after_the_upgrade_and_only_the_one_with_an_investment_account_offers_the_action(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        [$inv, $plain] = $this->upgradedLinks($user, $plaid);
        $this->scriptHealth(
            $plaid,
            item: fn (array $body) => PlaidResponses::itemGet(lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(), institutionId: 'ins_fixture_1', consentedProducts: ['transactions']),
            institution: fn (array $body) => PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), products: ['investments', 'transactions']),
        );
        $this->answerBrokerageOfEachLink($plaid);
        $this->answerInvestmentEntries($plaid, fn () => []);

        for ($hour = 0; $hour < 30; $hour++) {
            $this->travel(1)->hours();
            $this->assertSame(0, $this->runHealthCheck());
            $this->assertSame(0, $this->runInvestmentCheck());
        }

        $this->assertSame([], $this->investmentRequests($plaid), 'no investment request after the upgrade');
        $this->assertGreaterThan(0, count($plaid->bodiesFor('/item/get')), 'premise: the health checks asked Plaid');
        $items = array_column($this->listItems($user), null, 'id');
        $this->assertArrayHasKey($inv, $items);
        $this->assertArrayHasKey($plain, $items);
        $this->assertSame(['not_consented', true], [$items[$inv]['investments']['state'], $items[$inv]['investments']['consent_offered']], 'Add investment details is offered on the link with an investment account');
        $this->assertSame(['not_applicable', false], [$items[$plain]['investments']['state'], $items[$plain]['investments']['consent_offered']], 'and not on the other');
        $refused = $this->actingAs($user, 'api')->postJson($this->api('/link-token'), ['item_id' => $plain, 'mode' => 'consent', 'product' => 'investments']);
        $this->assertSame(409, $refused->getStatusCode(), 'the step cannot be started on the other');
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'no step row');
        $this->assertSame([], $plaid->unscriptedCalls(), 'and nothing was asked of Plaid for it');
        $this->assertSame(0, DB::table('plaid_investment_checks')->count() + DB::table('plaid_investment_accounts')->count() + DB::table('plaid_securities')->count(), 'no investment row of any kind');
    }

    #[Test]
    public function a_health_check_that_finds_investments_added_outside_clarion_starts_the_checks_with_no_step_and_one_that_finds_it_withdrawn_stops_them_and_keeps_the_data_viewable(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        [$inv] = $this->upgradedLinks($user, $plaid);
        $this->answerBrokerageOfEachLink($plaid);
        $this->answerInvestmentEntries($plaid, fn () => []);

        $this->runInvestmentCheck();
        $this->assertSame([], $this->investmentRequests($plaid), 'premise: nothing is asked while the record lacks the product');

        // The owner added the product at the bank's own site: the next health check reports it.
        $this->grantInvestmentsByHealthCheck($plaid);
        $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $inv)->value('consented_products'), 'premise: the health check recorded it');
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'no consent step was taken');
        $this->runInvestmentCheck();

        $this->assertCount(1, $this->investmentRequests($plaid, self::HOLDINGS_PATH), 'the holdings are asked');
        $this->assertCount(1, $this->investmentRequests($plaid, self::INVESTMENT_TRANSACTIONS_PATH), 'and the transactions');
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'still no step row');
        $this->assertSame('current', $this->investmentLinkOf($user, $inv)['investments']['state']);
        $listed = $this->listInvestments($user);
        $account = $this->investmentAccountIn($listed, $user, 'acc-inv-brokerage');
        $this->assertNotEmpty($account['holdings'], 'premise: positions are stored');
        $this->assertNotNull($account['holdings_received_at'], 'premise: with the time they were received');

        // A day on, the bank no longer reports it.
        $this->travel(26)->hours();
        $this->grantInvestmentsByHealthCheck($plaid, ['transactions'], ['investments', 'transactions']);
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $inv)->value('consented_products'), 'premise: the record lost the product');
        $this->runInvestmentCheck();
        $this->travel(26)->hours();
        $this->runInvestmentCheck();

        $this->assertCount(1, $this->investmentRequests($plaid, self::HOLDINGS_PATH), 'no more holdings requests');
        $this->assertCount(1, $this->investmentRequests($plaid, self::INVESTMENT_TRANSACTIONS_PATH), 'and no more pages');
        $after = $this->listInvestments($user);
        $this->assertSame($account, $this->investmentAccountIn($after, $user, 'acc-inv-brokerage'), 'the stored holdings and their time are still served');
        $state = $this->investmentLinkOf($user, $inv)['investments'];
        $this->assertSame('not_consented', $state['state'], 'the screen says it is not consented');
        $this->assertSame($account['holdings_received_at'], $state['holdings_received_at'], 'and keeps the last-updated time');
        $this->assertSame([], $plaid->unscriptedCalls());
    }
}
