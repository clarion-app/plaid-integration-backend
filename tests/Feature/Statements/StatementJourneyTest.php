<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What the first statements check finds and what the owner then reads, from a
 * link made the way a user makes it (POST /items and its queued first
 * download), asked for by the real `plaid:check-statements` and read through
 * the real routes. Successes of /statements/list are scripted at the HTTP
 * transport, or come from the local stand-in through the real client; no
 * document is downloaded here.
 */
class StatementJourneyTest extends TestCase
{
    use ChecksStatements;

    private const T0 = '2026-12-06 09:00:00';

    private const BLOCK_KEYS = ['state', 'reason', 'message', 'checked_at', 'last_stored_at', 'next_check_at', 'downloading', 'consent_offered'];

    private const LINK_KEYS = ['item_id', 'institution_name', 'status'];

    private const ACCOUNT_KEYS = ['account_id', 'item_id', 'name', 'mask', 'type', 'subtype', 'statements'];

    private const STATEMENT_KEYS = ['id', 'period', 'posted_on', 'document'];

    private const DOCUMENT_KEYS = ['state', 'message', 'bytes', 'stored_at', 'openable'];

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /**
     * The link with its history complete, its closed account closed by a real
     * accounts update, consent recorded by a health check and the list
     * scripted. Nothing checked yet.
     */
    private function consentedLink(): string
    {
        $itemId = $this->linkWithStatementAccounts($this->owner, $this->plaid);
        $this->closeTheClosedAccount($itemId);
        $this->grantStatementsByHealthCheck($this->plaid);
        $this->answerStatementsList($this->plaid, $this->fullStatementsAnswer());

        return $itemId;
    }

    /** A later download in which Plaid no longer lists acc-closed: the node closes it. */
    private function closeTheClosedAccount(string $itemId): void
    {
        $accounts = array_values(array_filter(
            PlaidResponses::statementAccountList(),
            fn (array $account) => $account['account_id'] !== 'acc-closed'
        ));
        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-stmt-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $accounts);
        $closed = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('plaid_account_id', 'acc-closed')->first();
        $this->assertNotNull($closed, 'premise: the account row exists');
        $this->assertNotNull($closed->closed_at, 'premise: a real accounts update closed it');
    }

    private function listRequests(): array
    {
        return $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH);
    }

    private function statementRow(string $plaidStatementId): array
    {
        $row = DB::table('plaid_statements')->where('id', DeterministicId::statement((string) $this->owner->id, $plaidStatementId))->first();
        $this->assertNotNull($row, "premise: a row for {$plaidStatementId}");

        return (array) $row;
    }

    #[Test]
    public function nothing_is_asked_before_the_history_completes_and_one_list_follows_once_it_has(): void
    {
        $itemId = $this->linkWithStatementAccounts($this->owner, $this->plaid, historyComplete: false);
        $this->grantStatementsByHealthCheck($this->plaid);
        $this->answerStatementsList($this->plaid, $this->fullStatementsAnswer());
        $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: the record names the product');

        $this->runStatementCheck();
        $this->assertSame([], $this->statementRequests($this->plaid), 'no statements request while the first history is still downloading');
        $this->assertSame(0, DB::table('plaid_statements')->count(), 'and nothing stored');
        $this->assertSame('waiting', $this->statementLinkOf($this->owner, $itemId)['statements']['state'], 'the screen says the statements wait for the history');

        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-stmt-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], PlaidResponses::statementAccountList());
        $this->runStatementCheck();

        $this->assertCount(1, $this->listRequests(), 'exactly one list once the history completed');
        $this->assertSame([], $this->statementRequests($this->plaid, self::STATEMENTS_REFRESH_PATH), 'and no refresh on the first check');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function the_first_check_records_each_listed_statement_of_a_held_account_once_with_its_deterministic_id_and_waiting(): void
    {
        $itemId = $this->consentedLink();

        $this->runStatementCheck();

        $this->assertCount(1, $this->listRequests(), 'premise: one list');
        $snapshot = $this->statementSnapshot($itemId, allowEmpty: true); // no download rows exist yet; the statements and the check row are asserted below
        $this->assertCount(7, $snapshot['statements'], 'four of the checking account (two for March), the card, the closed account and the brokerage account');
        $this->assertNotEmpty($snapshot['check'], 'the check row exists');
        $this->assertSame('ok', $snapshot['check']['outcome']);

        $account = fn (string $plaidAccountId) => DeterministicId::account((string) $this->owner->id, $plaidAccountId);
        $expected = [
            'stmt-checking-2026-01'   => ['acc-checking', 2026, 1, '2026-02-01'],
            'stmt-checking-2026-02'   => ['acc-checking', 2026, 2, '2026-03-01'],
            'stmt-checking-2026-03'   => ['acc-checking', 2026, 3, '2026-04-01'],
            'stmt-checking-2026-03-b' => ['acc-checking', 2026, 3, '2026-04-02'],
            'stmt-card-2026-03'       => ['acc-card', 2026, 3, '2026-04-01'],
            'stmt-closed-2026-02'     => ['acc-closed', 2026, 2, '2026-03-01'],
            'stmt-brokerage-2026-03'  => ['acc-brokerage', 2026, 3, '2026-04-01'],
        ];
        foreach ($expected as $plaidId => [$plaidAccount, $year, $month, $posted]) {
            $row = $this->statementRow($plaidId);
            $this->assertSame($plaidId, $row['plaid_statement_id']);
            $this->assertSame((string) $this->owner->id, $row['user_id']);
            $this->assertSame($itemId, $row['plaid_item_id']);
            $this->assertSame($account($plaidAccount), $row['plaid_account_id'], "{$plaidId} is under Clarion's account, not Plaid's id");
            $this->assertSame([$year, $month], [(int) $row['period_year'], (int) $row['period_month']], "{$plaidId} period");
            $this->assertSame($posted, Carbon::parse((string) $row['posted_on'])->toDateString(), "{$plaidId} posted_on");
            $this->assertSame('waiting', $row['document_state'], "{$plaidId} waits for its document");
            $this->assertNull($row['document_bytes']);
            $this->assertNull($row['stored_at']);
            $this->assertNull($row['deleted_at']);
        }

        $this->assertSame(0, DB::table('plaid_statements')->where('plaid_statement_id', 'stmt-unknown-2026-03')->count(), 'an account this link does not hold is skipped');
        $this->assertNotSame(
            $this->statementRow('stmt-checking-2026-03')['id'],
            $this->statementRow('stmt-checking-2026-03-b')['id'],
            'two statements of one period keep their own rows'
        );
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function the_list_has_exactly_the_documented_keys_in_the_documented_order_and_no_plaid_text(): void
    {
        $itemId = $this->consentedLink();
        $this->runStatementCheck();

        $json = $this->listStatements($this->owner);

        $this->assertSame(['links', 'accounts'], array_keys($json), 'exactly links and accounts');
        $this->assertCount(1, $json['links']);
        $this->assertSame(self::LINK_KEYS, array_keys($json['links'][0]), 'exactly the keys of a link entry');
        $this->assertSame($itemId, $json['links'][0]['item_id']);
        $this->assertSame('First Platypus Bank', $json['links'][0]['institution_name']);
        $this->assertEqualsCanonicalizing(self::BLOCK_KEYS, array_keys($json['links'][0]['status']), 'the status is the item\'s statements block');
        $this->assertSame($this->statementLinkOf($this->owner, $itemId)['statements'], $json['links'][0]['status'], 'the same block as GET /items');

        $names = array_column($json['accounts'], 'name');
        $this->assertSame(['Fixture Brokerage', 'Fixture Card', 'Fixture Checking', 'Fixture Old Checking', 'Fixture Savings'], $names, 'ordered by link, then account name');
        foreach ($json['accounts'] as $entry) {
            $this->assertSame(self::ACCOUNT_KEYS, array_keys($entry), 'exactly the keys of an account entry');
            $this->assertSame($itemId, $entry['item_id']);
            foreach ($entry['statements'] as $statement) {
                $this->assertSame(self::STATEMENT_KEYS, array_keys($statement), 'exactly the keys of Statement');
                $this->assertSame(['year', 'month'], array_keys($statement['period']));
                $this->assertSame(self::DOCUMENT_KEYS, array_keys($statement['document']), 'exactly the keys of the document block');
            }
        }

        $checking = $this->statementAccountIn($json, $this->owner, 'acc-checking');
        $this->assertSame(['Fixture Checking', '0000', 'depository', 'checking'], [$checking['name'], $checking['mask'], $checking['type'], $checking['subtype']]);
        $this->assertSame(
            [
                DeterministicId::statement((string) $this->owner->id, 'stmt-checking-2026-03-b'),
                DeterministicId::statement((string) $this->owner->id, 'stmt-checking-2026-03'),
                DeterministicId::statement((string) $this->owner->id, 'stmt-checking-2026-02'),
                DeterministicId::statement((string) $this->owner->id, 'stmt-checking-2026-01'),
            ],
            array_column($checking['statements'], 'id'),
            'newest period first; within March the later posted_on first'
        );
        $this->assertSame([['year' => 2026, 'month' => 3], '2026-04-02'], [$checking['statements'][0]['period'], $checking['statements'][0]['posted_on']]);

        $encoded = (string) json_encode($json);
        foreach (['stmt-', 'SENTINEL', 'attempt', 'file_name', 'plaid_statement_id', 'statement_id', '.cps', 'http'] as $needle) {
            $this->assertStringNotContainsString($needle, $encoded, "no Plaid statement id, file name, attempt id, official name or URL ({$needle}) in the answer");
        }
        foreach (['plaid_statement_id', 'file_name', 'attempt_id', 'official_name'] as $key) {
            $this->assertNotContains($key, $this->everyStatementKeyIn($json), "no {$key} key anywhere");
        }
    }

    #[Test]
    public function every_statement_account_of_the_link_is_listed_even_when_plaid_listed_none_and_a_card_or_brokerage_only_because_it_has_statements(): void
    {
        $this->consentedLink();
        $this->runStatementCheck();

        $json = $this->listStatements($this->owner);

        $savings = $this->statementAccountIn($json, $this->owner, 'acc-savings');
        $this->assertArrayHasKey('statements', $savings);
        $this->assertSame([], $savings['statements'], 'Plaid did not list the savings account: "No statements"');
        $closed = $this->statementAccountIn($json, $this->owner, 'acc-closed');
        $this->assertCount(1, $closed['statements'], 'a closed statement account is listed with its final statement');
        $this->assertCount(1, $this->statementAccountIn($json, $this->owner, 'acc-card')['statements'], 'the card is listed because it has a statement');
        $this->assertSame('credit', $this->statementAccountIn($json, $this->owner, 'acc-card')['type']);
        $this->assertCount(1, $this->statementAccountIn($json, $this->owner, 'acc-brokerage')['statements']);
        $loanId = DeterministicId::account((string) $this->owner->id, 'acc-loan');
        $this->assertNotContains($loanId, array_column($json['accounts'], 'account_id'), 'a loan without statements is not a statement account and is not listed');
        $this->assertCount(5, $json['accounts']);
    }

    #[Test]
    public function the_item_and_account_filters_narrow_the_answer(): void
    {
        $itemId = $this->consentedLink();
        $this->runStatementCheck();
        $other = $this->linkStatementsLink($this->owner, $this->plaid, 'other');
        $this->recordStatementConsent([$other]);
        $all = $this->listStatements($this->owner);
        $this->assertEqualsCanonicalizing([$itemId, $other], array_column($all['links'], 'item_id'), 'premise: both links in the unfiltered answer');

        $byItem = $this->listStatements($this->owner, ['item_id' => $itemId]);
        $this->assertSame([$itemId], array_column($byItem['links'], 'item_id'));
        $this->assertCount(5, $byItem['accounts']);

        $checkingId = DeterministicId::account((string) $this->owner->id, 'acc-checking');
        $byAccount = $this->listStatements($this->owner, ['account_id' => $checkingId]);
        $this->assertSame([$checkingId], array_column($byAccount['accounts'], 'account_id'));
        $this->assertCount(4, $byAccount['accounts'][0]['statements']);
        $this->assertSame([$itemId], array_column($byAccount['links'], 'item_id'), 'the link of the filtered account');
    }

    #[Test]
    public function a_statement_not_yet_downloaded_says_it_is_waiting_and_cannot_be_opened(): void
    {
        $this->consentedLink();
        $this->runStatementCheck();

        $json = $this->listStatements($this->owner);

        $seen = 0;
        foreach ($json['accounts'] as $account) {
            foreach ($account['statements'] as $statement) {
                $seen++;
                $this->assertSame(
                    ['state' => 'waiting', 'message' => 'This statement is waiting to be downloaded.', 'bytes' => null, 'stored_at' => null, 'openable' => false],
                    $statement['document']
                );
            }
        }
        $this->assertSame(7, $seen, 'premise: every statement was examined');
    }

    #[Test]
    public function the_items_statements_block_is_exactly_the_eight_keys_and_is_current_with_a_checked_time_after_the_check(): void
    {
        $itemId = $this->consentedLink();
        $this->runStatementCheck();

        $block = $this->statementLinkOf($this->owner, $itemId)['statements'];

        $this->assertEqualsCanonicalizing(self::BLOCK_KEYS, array_keys($block), 'exactly the eight keys of the API');
        $this->assertSame('current', $block['state']);
        $this->assertNull($block['reason']);
        $this->assertNull($block['message'], 'a successful check has no sentence');
        $this->assertSame(Carbon::now()->toIso8601ZuluString(), $block['checked_at']);
        $this->assertNull($block['last_stored_at'], 'no document is stored yet');
        $this->assertFalse($block['downloading']);
        $this->assertFalse($block['consent_offered']);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function emptyAnswers(): array
    {
        return [
            'no accounts at all'            => [['mode' => 'statements_list', 'empty' => true]],
            'accounts without any statement' => [['mode' => 'statements_list', 'no_statements' => true]],
        ];
    }

    #[Test]
    #[DataProvider('emptyAnswers')]
    public function an_answer_with_no_statements_is_a_successful_check_without_a_failure_sentence(array $behaviour): void
    {
        $itemId = $this->consentedLink();
        $server = $this->startPlaidStandIn();
        $server->scriptFor(self::STATEMENTS_LIST_PATH, $behaviour);
        $server->bind($this->app);

        $this->runStatementCheck();

        $this->assertCount(1, $this->statementRequests($server, self::STATEMENTS_LIST_PATH), 'premise: Plaid was asked once, through the real client');
        $this->assertSame(0, DB::table('plaid_statements')->count(), 'nothing to record');
        $check = (array) DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotEmpty($check, 'premise: the check row exists');
        $this->assertSame('ok', $check['outcome'], 'a link with no statements is a success');
        $this->assertNull($check['message']);
        $this->assertNotNull($check['completed_at']);

        $block = $this->statementLinkOf($this->owner, $itemId)['statements'];
        $this->assertSame('current', $block['state']);
        $this->assertNull($block['message'], 'no failure sentence');
        $this->assertSame(Carbon::now()->toIso8601ZuluString(), $block['checked_at']);
        $accounts = $this->listStatements($this->owner)['accounts'];
        $this->assertNotEmpty($accounts, 'the statement accounts are still listed');
        foreach ($accounts as $account) {
            $this->assertSame([], $account['statements'], 'each with "No statements"');
        }
    }

    #[Test]
    public function a_link_that_has_not_granted_statements_offers_them_and_asks_nothing(): void
    {
        $itemId = $this->linkWithStatementAccounts($this->owner, $this->plaid);
        $this->answerStatementsList($this->plaid, $this->fullStatementsAnswer());
        $this->assertStringNotContainsString('statements', (string) DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: not consented');

        $this->runStatementCheck();

        $this->assertSame([], $this->statementRequests($this->plaid), 'no request before consent');
        $this->assertSame(0, DB::table('plaid_statement_checks')->count(), 'and no check row');
        $block = $this->statementLinkOf($this->owner, $itemId)['statements'];
        $this->assertSame('not_consented', $block['state']);
        $this->assertSame("Add statements to keep this link's bank statements on this node.", $block['message']);
        $this->assertTrue($block['consent_offered']);
        $this->assertNull($block['checked_at']);
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }
}
