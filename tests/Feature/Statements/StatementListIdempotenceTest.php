<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What a second statements check does with what the first one recorded, from
 * links made through POST /items: nothing, when nothing changed at Plaid; one
 * row in place, when a period or a date did; never a deletion. Plaid's
 * answers are scripted at the HTTP transport from a list the test edits, the
 * command is the real `plaid:check-statements`, and the bridge records what
 * is published.
 */
class StatementListIdempotenceTest extends TestCase
{
    use ChecksStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private RecordingMultiChain $bridge;

    /** @var list<array> Plaid's account entries at this moment */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->bridge = $this->enableRecordingBridge();
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** Plaid answers every list with $this->accounts as it is when asked. */
    private function answerFromAccounts(): void
    {
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, fn () => PlaidResponses::statementsList($this->accounts));
    }

    /** The link, consented, with the full fixture answer; nothing checked yet. */
    private function consentedLink(): string
    {
        $itemId = $this->linkWithStatementAccounts($this->owner, $this->plaid);
        $this->grantStatementsByHealthCheck($this->plaid);
        $this->accounts = $this->fullStatementAccounts();
        $this->answerFromAccounts();

        return $itemId;
    }

    /**
     * The check now asks for a download of what it found. These tests work the
     * queue for the sync of a link, so the download job is taken off first.
     */
    private function dropQueuedDownloads(): void
    {
        DB::table('jobs')->where('payload', 'like', '%DownloadStatementJob%')->delete();
        DB::table('cache_locks')->delete();
    }

    private function nextDay(): void
    {
        $this->travelTo(Carbon::now()->addDay()->addMinute());
    }

    private function row(string $plaidStatementId, ?User $owner = null): array
    {
        $row = DB::table('plaid_statements')->where('id', DeterministicId::statement((string) ($owner ?? $this->owner)->id, $plaidStatementId))->first();
        $this->assertNotNull($row, "premise: a row for {$plaidStatementId}");

        return (array) $row;
    }

    /** @return array<string, string> updated_at per statement id */
    private function stamps(): array
    {
        return DB::table('plaid_statements')->orderBy('id')->pluck('updated_at', 'id')->all();
    }

    private function setAccount(string $accountId, callable $edit): void
    {
        foreach ($this->accounts as $i => $account) {
            if ($account['account_id'] === $accountId) {
                $this->accounts[$i] = $edit($account);

                return;
            }
        }
        $this->fail("premise: Plaid's answer has account {$accountId}");
    }

    #[Test]
    public function a_second_check_with_nothing_changed_at_plaid_saves_and_publishes_nothing(): void
    {
        $this->consentedLink();
        $this->runStatementCheck();
        $this->assertCount(7, DB::table('plaid_statements')->get(), 'premise: seven statements recorded');
        $this->assertCount(7, $this->bridge->payloadsFor('plaid_statements'), 'premise: the first check published each');
        $before = $this->stamps();
        $this->assertNotEmpty($before, 'premise: rows to compare');
        $this->bridge->reset();

        $this->nextDay();
        $this->runStatementCheck();

        $this->assertCount(2, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'premise: the second check asked Plaid again');
        $this->assertSame(0, count($this->bridge->payloadsFor('plaid_statements')), 'nothing published');
        $this->assertSame($before, $this->stamps(), 'no row saved');
        $this->assertCount(7, DB::table('plaid_statements')->get(), 'and none added');
    }

    #[Test]
    public function a_changed_period_or_date_is_brought_in_line_in_place_with_one_publish_per_row_and_the_document_untouched(): void
    {
        $this->consentedLink();
        $this->runStatementCheck();
        $first = $this->row('stmt-checking-2026-01');
        DB::table('plaid_statements')->where('id', $first['id'])->update(['document_state' => 'stored', 'document_bytes' => 4096, 'stored_at' => Carbon::now()]);
        $stored = $this->row('stmt-checking-2026-01');
        $this->assertSame('stored', $stored['document_state'], 'premise: this one has its document');
        $others = DB::table('plaid_statements')->where('id', '<>', $first['id'])->orderBy('id')->pluck('updated_at', 'id')->all();
        $this->assertCount(6, $others, 'premise: six other rows');
        $this->bridge->reset();

        $this->setAccount('acc-checking', function (array $account) {
            $account['statements'][0] = PlaidResponses::statement('stmt-checking-2026-01', 12, 2025, '2026-01-02');

            return $account;
        });
        $this->nextDay();
        $this->runStatementCheck();

        $after = $this->row('stmt-checking-2026-01');
        $this->assertSame($first['id'], $after['id'], 'the same row, in place');
        $this->assertSame([2025, 12, '2026-01-02'], [(int) $after['period_year'], (int) $after['period_month'], Carbon::parse((string) $after['posted_on'])->toDateString()], 'period and date brought in line');
        $this->assertSame(['stored', 4096], [$after['document_state'], (int) $after['document_bytes']], 'the document is not touched');
        $this->assertNotNull($after['stored_at']);
        $published = $this->bridge->payloadsFor('plaid_statements');
        $this->assertCount(1, $published, 'one publish, for the changed row');
        $this->assertSame($first['id'], $published[0]['tableData']['id']);
        $this->assertSame($others, DB::table('plaid_statements')->where('id', '<>', $first['id'])->orderBy('id')->pluck('updated_at', 'id')->all(), 'the other six were not saved');
        $this->assertCount(7, DB::table('plaid_statements')->get(), 'no new row');
    }

    #[Test]
    public function a_statement_plaid_stops_listing_is_kept_and_still_listed(): void
    {
        $itemId = $this->consentedLink();
        $this->runStatementCheck();
        $id = DeterministicId::statement((string) $this->owner->id, 'stmt-checking-2026-01');
        $this->bridge->reset();

        $this->setAccount('acc-checking', function (array $account) {
            $account['statements'] = array_values(array_filter($account['statements'], fn (array $s) => $s['statement_id'] !== 'stmt-checking-2026-01'));

            return $account;
        });
        $this->nextDay();
        $this->runStatementCheck();

        $row = $this->row('stmt-checking-2026-01');
        $this->assertNull($row['deleted_at'], 'not trashed');
        $this->assertSame($itemId, $row['plaid_item_id']);
        $this->assertCount(7, DB::table('plaid_statements')->whereNull('deleted_at')->get(), 'nothing deleted');
        $this->assertSame(0, count($this->bridge->payloadsFor('plaid_statements')), 'nothing published');
        $listed = $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-checking')['statements'];
        $this->assertContains($id, array_column($listed, 'id'), 'still listed');
        $this->assertCount(4, $listed);
    }

    #[Test]
    public function a_statement_id_already_held_by_another_link_of_the_owner_is_skipped_for_the_second_link_and_the_rest_of_that_answer_is_recorded(): void
    {
        $a = $this->linkStatementsLink($this->owner, $this->plaid, 'a');
        $b = $this->linkStatementsLink($this->owner, $this->plaid, 'b');
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) {
            $key = $this->statementLinkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', array_merge(
                    [PlaidResponses::statement('stmt-shared', 3, 2026, '2026-04-01')],
                    $key === 'b' ? [PlaidResponses::statement('stmt-b-only', 2, 2026, '2026-03-01')] : [],
                )),
            ]);
        });
        $this->recordStatementConsent([$a]);
        $this->runStatementCheck();
        $first = $this->row('stmt-shared');
        $this->assertSame($a, $first['plaid_item_id'], 'premise: the first link recorded it');
        $this->assertSame(1, DB::table('plaid_statements')->count(), 'premise: only the first link was checked');
        $this->recordStatementConsent([$b]);
        $this->bridge->reset();

        $this->runStatementCheck();

        $this->assertCount(2, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'premise: the second link asked too');
        $after = $this->row('stmt-shared');
        $this->assertSame($first, $after, 'the first link\'s row is unchanged');
        $only = $this->row('stmt-b-only');
        $this->assertSame($b, $only['plaid_item_id'], 'the rest of the second answer is recorded');
        $this->assertSame(DeterministicId::account((string) $this->owner->id, 'acc-b-checking'), $only['plaid_account_id']);
        $this->assertSame(2, DB::table('plaid_statements')->count());
        $this->assertCount(1, $this->bridge->payloadsFor('plaid_statements'), 'one publish, for the new row');
        $this->assertSame('ok', DB::table('plaid_statement_checks')->where('plaid_item_id', $b)->value('outcome'), 'a skipped entry is not a failure');
    }

    #[Test]
    public function the_same_statement_id_for_another_owner_is_that_owners_own_row(): void
    {
        $this->consentedLink();
        $this->runStatementCheck();
        $this->dropQueuedDownloads();
        $second = $this->makeUser();
        $this->sentinelCredentials($second);
        $link = $this->linkStatementsLink($second, $this->plaid, 'second');
        $this->recordStatementConsent([$link]);
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, fn () => PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-second-checking', [PlaidResponses::statement('stmt-checking-2026-03', 3, 2026, '2026-04-01')]),
        ]));

        $this->runStatementCheck();

        $mine = $this->row('stmt-checking-2026-03');
        $theirs = $this->row('stmt-checking-2026-03', $second);
        $this->assertNotSame($mine['id'], $theirs['id']);
        $this->assertSame((string) $second->id, $theirs['user_id']);
        $this->assertSame($link, $theirs['plaid_item_id']);
        $this->assertSame((string) $this->owner->id, $mine['user_id'], 'the first owner\'s row is unchanged');
        $this->assertCount(8, DB::table('plaid_statements')->get(), 'seven of the first owner and one of the second');
    }

    #[Test]
    public function a_long_answer_is_recorded_in_transactions_of_at_most_a_hundred_saves_and_the_check_row_is_written_only_in_the_last(): void
    {
        $itemId = $this->linkWithStatementAccounts($this->owner, $this->plaid);
        $this->grantStatementsByHealthCheck($this->plaid);
        $statements = [];
        for ($i = 0; $i < 250; $i++) {
            $statements[] = PlaidResponses::statement('stmt-bulk-'.$i, ($i % 12) + 1, 2010 + intdiv($i, 12), null);
        }
        $this->accounts = [PlaidResponses::statementAccount('acc-checking', $statements)];
        $this->answerFromAccounts();

        $inserts = 0;
        $recorded = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$inserts) {
            if (str_starts_with(strtolower($query->sql), 'insert into "plaid_statements"') || str_starts_with(strtolower($query->sql), 'insert into `plaid_statements`')) {
                $inserts++;
            }
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$inserts, &$recorded) {
            if ($event->connection->transactionLevel() !== 0 || $inserts === 0) {
                return;
            }
            $recorded[] = ['saves' => $inserts, 'completed' => DB::table('plaid_statement_checks')->value('completed_at')];
            $inserts = 0;
        });

        $this->runStatementCheck();

        $this->assertSame(250, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->count(), 'premise: every statement recorded');
        $this->assertCount(3, $recorded, 'three record transactions');
        $this->assertSame([100, 100, 50], array_column($recorded, 'saves'), 'at most a hundred bridged saves each');
        $this->assertNull($recorded[0]['completed'], 'the check row is not written by the first');
        $this->assertNull($recorded[1]['completed'], 'nor by the second');
        $this->assertNotNull($recorded[2]['completed'], 'only by the last');
        $this->assertSame('ok', DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->value('outcome'));
    }

    #[Test]
    public function an_account_added_to_the_link_has_its_statements_recorded_at_the_next_check(): void
    {
        $itemId = $this->consentedLink();
        $this->accounts[] = PlaidResponses::statementAccount('acc-new', [
            PlaidResponses::statement('stmt-new-2026-03', 3, 2026, '2026-04-01'),
        ], ['account_mask' => '5555', 'account_name' => 'Fixture New']);
        $this->runStatementCheck();
        $this->assertSame(0, DB::table('plaid_statements')->where('plaid_statement_id', 'stmt-new-2026-03')->count(), 'premise: an account the link does not hold yet is skipped');
        $this->dropQueuedDownloads();

        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-stmt-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], array_merge(
            PlaidResponses::statementAccountList(),
            [PlaidResponses::account('acc-new', name: 'Fixture New', mask: '5555', type: 'depository', subtype: 'savings')]
        ));
        $this->assertSame(1, DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('plaid_account_id', 'acc-new')->count(), 'premise: a real accounts update added it');
        $this->nextDay();
        $this->runStatementCheck();

        $row = $this->row('stmt-new-2026-03');
        $this->assertSame(DeterministicId::account((string) $this->owner->id, 'acc-new'), $row['plaid_account_id']);
        $this->assertSame('waiting', $row['document_state']);
        $this->assertCount(1, $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-new')['statements']);
    }

    #[Test]
    public function an_account_dropped_from_the_link_keeps_its_statements_and_a_final_statement_plaid_lists_later_is_recorded(): void
    {
        $itemId = $this->consentedLink();
        $this->runStatementCheck();
        $closedStatements = DB::table('plaid_statements')->where('plaid_statement_id', 'stmt-closed-2026-02')->count();
        $this->assertSame(1, $closedStatements, 'premise: the account has a recorded statement');
        $this->dropQueuedDownloads();

        $accounts = array_values(array_filter(PlaidResponses::statementAccountList(), fn (array $a) => $a['account_id'] !== 'acc-checking'));
        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-stmt-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $accounts);
        $dropped = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('plaid_account_id', 'acc-checking')->first();
        $this->assertNotNull($dropped, 'premise: the account row is kept');
        $this->assertNotNull($dropped->closed_at, 'premise: a real accounts update closed it');
        $this->assertNull($dropped->deleted_at);

        $listed = $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-checking');
        $this->assertCount(4, $listed['statements'], 'its stored statements stay listed');

        $this->setAccount('acc-checking', function (array $account) {
            $account['statements'][] = PlaidResponses::statement('stmt-checking-2026-04-final', 4, 2026, '2026-05-01');

            return $account;
        });
        $this->nextDay();
        $this->runStatementCheck();

        $final = $this->row('stmt-checking-2026-04-final');
        $this->assertSame(DeterministicId::account((string) $this->owner->id, 'acc-checking'), $final['plaid_account_id'], 'a final statement of a closed account is recorded');
        $this->assertSame('waiting', $final['document_state']);
        $this->assertCount(5, $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-checking')['statements']);
    }
}
