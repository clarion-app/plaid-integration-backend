<?php

namespace Tests\Feature\Statements;

use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\BuildsRolloutLinks;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Links that exist before statements are unchanged. A link made the spec 137
 * way answers the four reads as the code that predates the liability,
 * investment and statement features answered them (the recorded answers, with
 * the keys the features added taken out); no statements request is made for
 * such a link until the health check records the consent, and then only for
 * a link with an open statement account (a deposit account, a card); the same
 * link reads the same before and after its statements are listed and stored;
 * and the Statements list of an upgraded link offers the consent with the
 * fixed sentence and no statement.
 */
class StatementRolloutTest extends TestCase
{
    use BuildsRolloutLinks;
    use ChecksRecurring, DownloadsStatements;

    private function golden(): string
    {
        $path = __DIR__.'/../../Support/Fixtures/rollout/answers-before-liabilities.json';
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return int how many rows the statement tables hold in all */
    private function statementRows(): int
    {
        return DB::table('plaid_statements')->count() + DB::table('plaid_statement_checks')->count() + DB::table('plaid_statement_downloads')->count() + DB::table('plaid_statement_store_locks')->count();
    }

    #[Test]
    public function the_four_reads_of_a_link_made_before_the_feature_are_byte_identical_to_the_recorded_answers_except_the_statements_block(): void
    {
        $this->buildRolloutLink();
        $this->predateStatements($this->rolloutItemId, allowEmpty: true);

        $answers = $this->rolloutAnswers();

        $this->assertSame($this->golden(), $this->normalizedRolloutJson($answers)."\n", 'what the screens read is what it was');
        $item = $answers['show']['data'];
        $this->assertArrayHasKey('statements', $item, 'the one key the feature adds');
        $this->assertSame($item['statements'], $answers['items']['data'][0]['statements'], 'the same block on both screens');
        $this->assertSame(StatementStatus::STATE_NOT_CONSENTED, $item['statements']['state']);
        $this->assertTrue($item['statements']['consent_offered'], 'a deposit account is a statement account: the action is offered');
        $this->assertSame(0, $this->statementRows(), 'and nothing was stored');
    }

    #[Test]
    public function the_statements_list_of_an_upgraded_link_offers_the_consent_with_its_sentence_and_lists_no_statement(): void
    {
        $this->buildRolloutLink();
        $this->predateStatements($this->rolloutItemId, allowEmpty: true);

        $json = $this->listStatements($this->rolloutOwner, allowEmpty: true);

        $this->assertCount(1, $json['links'], 'premise: the link is listed');
        $link = $json['links'][0];
        $this->assertSame($this->rolloutItemId, $link['item_id']);
        $this->assertSame(StatementStatus::STATE_NOT_CONSENTED, $link['status']['state']);
        $this->assertSame("Add statements to keep this link's bank statements on this node.", $link['status']['message']);
        $this->assertTrue($link['status']['consent_offered']);
        $this->assertNull($link['status']['checked_at']);
        $this->assertNull($link['status']['next_check_at']);
        $this->assertSame([], array_values(array_filter(array_column($json['accounts'], 'statements'))), 'no account lists a statement');
        $this->assertSame(0, $this->statementRows());
    }

    #[Test]
    public function every_existing_read_answers_the_same_after_statements_are_listed_and_stored_for_the_link_and_no_statement_is_ever_listed_among_transactions(): void
    {
        $this->buildRolloutLink();
        $this->predateStatements($this->rolloutItemId, allowEmpty: true);
        $owner = $this->rolloutOwner;
        $investments = fn () => $this->actingAs($owner, 'api')->getJson($this->api('/investments'))->assertOk()->getContent();
        $before = $this->normalizedRolloutJson($this->rolloutAnswers());
        $investmentsBefore = $investments();
        $bank = $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->assertSame(3, $bank->json('meta.total'), 'premise: three bank transactions');

        $this->recordStatementConsent([$this->rolloutItemId]);
        $this->answerStatementsList($this->rolloutPlaid, PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-checking', [PlaidResponses::statement('stmt-rollout-march', 3, 2026, '2026-04-01')], ['account_mask' => '7777', 'account_name' => 'Fixture checking']),
            PlaidResponses::statementAccount('acc-card', [PlaidResponses::statement('stmt-rollout-card', 3, 2026, '2026-04-01')], ['account_mask' => '4444', 'account_name' => 'Fixture card', 'account_type' => 'credit', 'account_subtype' => 'credit card']),
        ]));
        $this->answerStatementPdf($this->rolloutPlaid, fn (string $plaidId) => PlaidResponses::statementPdf(3000, $plaidId));
        $this->runStatementDownloads();
        $this->assertNoFailedJobs();
        $this->assertSame(['stmt-rollout-card', 'stmt-rollout-march'], $this->plaidIdsInState('stored'), 'premise: both statements are stored');

        $after = $this->normalizedRolloutJson($this->rolloutAnswers());

        $this->assertSame($before, $after, 'items, the link, transactions and recurring read as they did before');
        $this->assertSame($investmentsBefore, $investments(), 'and so does the investments list');
        $transactions = $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->assertSame($bank->getContent(), $transactions->getContent(), 'GET /transactions is byte-identical');
        foreach (['stmt-rollout', 'statement'] as $word) {
            $this->assertStringNotContainsString($word, $transactions->getContent());
        }
        $this->assertSame('current', $this->statementLinkOf($owner, $this->rolloutItemId)['statements']['state'], 'premise: the statements block did change');
    }

    #[Test]
    public function after_the_upgrade_no_statements_request_is_made_until_the_health_check_records_the_consent_and_then_only_for_the_link_with_an_open_statement_account(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $dep = $this->linkStatementsLink($user, $plaid, 'dep', [['checking', 'depository', 'checking']]);
        $brk = $this->linkStatementsLink($user, $plaid, 'brk', [['brokerage', 'investment', 'brokerage']]);
        $this->predateStatements($dep, allowEmpty: true);
        $this->predateStatements($brk, allowEmpty: true);
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $dep)->value('consented_products'), 'premise: the record names only transactions');
        $this->answerStatementsList($plaid, PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-dep-checking', [PlaidResponses::statement('stmt-dep-1', 3, 2026, '2026-04-01')]),
        ]));
        $this->answerStatementPdf($plaid, fn (string $plaidId) => PlaidResponses::statementPdf(3000, $plaidId));
        $this->grantStatementsByHealthCheck($plaid, ['transactions'], ['statements', 'transactions']);

        for ($hour = 0; $hour < 30; $hour++) {
            $this->travel(1)->hours();
            $this->assertSame(0, $this->runHealthCheck());
            $this->runStatementCheck();
        }

        $this->assertSame([], $this->statementRequests($plaid), 'no statements request after the upgrade');
        $this->assertGreaterThan(0, count($plaid->bodiesFor('/item/get')), 'premise: the health checks asked Plaid');
        $items = array_column($this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data'), null, 'id');
        $this->assertSame(['not_consented', true], [$items[$dep]['statements']['state'], $items[$dep]['statements']['consent_offered']], 'Add statements is offered on the link with a deposit account');
        $this->assertSame(['not_applicable', false], [$items[$brk]['statements']['state'], $items[$brk]['statements']['consent_offered']], 'and not on the brokerage-only link');
        $refused = $this->actingAs($user, 'api')->postJson($this->api('/link-token'), ['item_id' => $brk, 'mode' => 'consent', 'product' => 'statements']);
        $this->assertSame(409, $refused->getStatusCode(), 'the step cannot be started on the other');
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'no step row');
        $this->assertSame(0, $this->statementRows(), 'no statement row of any kind');

        // The bank now reports the product for both links.
        $this->grantStatementsByHealthCheck($plaid);
        $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $dep)->value('consented_products'), 'premise: the health check recorded it');
        $this->assertSame([], $this->statementRequests($plaid), 'the health check itself asks for nothing');
        $this->runStatementDownloads();

        $listTokens = array_count_values(array_map(fn (array $b) => (string) ($b['access_token'] ?? ''), $this->statementRequests($plaid, self::STATEMENTS_LIST_PATH)));
        $this->assertSame([$this->accessTokenFor('dep') => 1], $listTokens, 'the link with a deposit account was listed once, the other never');
        $this->assertSame(['stmt-dep-1'], array_column($this->statementRequests($plaid, self::STATEMENTS_DOWNLOAD_PATH), 'statement_id'), 'and its one document was asked for once');
        $this->assertSame([], $plaid->unscriptedCalls());
        $this->assertSame('current', array_column($this->actingAs($user, 'api')->getJson($this->api('/items'))->json('data'), null, 'id')[$dep]['statements']['state']);
    }
}
