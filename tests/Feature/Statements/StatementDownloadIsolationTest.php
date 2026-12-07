<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * A statement document that fails, is oversized, is slow or is refused
 * costs nothing elsewhere (G29, FR-018, US4.6): the transaction downloads of
 * its own link and of another link keep their outcome, cursor and timing,
 * the next statement is still downloaded, Refresh still answers 202 and the
 * liability and investment checks keep what they recorded. Every failure
 * comes from the stand-in through the real client.
 */
class StatementDownloadIsolationTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private User $other;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->sentinelCredentials($this->other);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** @return array<string, array<string, mixed>> the check rows of the other products, by table */
    private function otherChecks(string $itemId): array
    {
        $rows = [];
        foreach (['plaid_liability_checks', 'plaid_investment_checks', 'plaid_recurring_checks'] as $table) {
            $row = DB::table($table)->where('plaid_item_id', $itemId)->first();
            $this->assertNotNull($row, "premise: {$table} has a row for the link");
            $rows[$table] = (array) $row;
        }

        return $rows;
    }

    #[Test]
    public function failing_oversized_slow_and_refused_documents_leave_every_other_download_and_check_unchanged_and_the_next_document_is_still_taken(): void
    {
        config(['plaid-integration.statements_max_document_bytes' => 1048576]);
        $a = $this->consentedStatementLink($this->owner, $this->plaid);
        $this->recordStatementConsent([$a], 'statements,liabilities,investments,transactions');
        $b = $this->linkStatementsLink($this->other, $this->plaid, 'b');
        $server = $this->downloadStandIn(['mode' => 'statement_pdf'], 1.0);
        $server->scriptFor('/liabilities/get', ['mode' => 'liabilities', 'account_ids' => ['credit' => 'acc-card', 'student' => 'acc-loan', 'mortgage' => 'acc-loan']]);
        $server->scriptFor('/investments/holdings/get', ['mode' => 'investment_holdings']);
        $server->scriptFor('/investments/transactions/get', ['mode' => 'investment_transactions']);
        $server->scriptFor('/transactions/recurring/get', ['mode' => 'recurring_streams']);
        foreach (['plaid:check-liabilities', 'plaid:check-investments', 'plaid:check-recurring'] as $command) {
            Artisan::call($command);
        }
        $checksBefore = $this->otherChecks($a);
        $snapshotsBefore = [$this->linkSnapshot($a), $this->linkSnapshot($b)];

        $this->runStatementCheck();
        foreach ([
            ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => null],
            ['mode' => 'statement_pdf', 'size' => 2097152],
            ['mode' => 'statement_pdf', 'sleep_past_timeout' => 3],
            ['mode' => 'statement_pdf', 'not_pdf' => 'html'],
        ] as $behaviour) {
            $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, $behaviour);
            if ($this->queuedDownloadJobs() === 0) {
                $this->runStatementCheck();
            }
            $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: a job is queued for each failure');
            $this->workStatementQueueOnce();
        }
        $this->assertNoFailedJobs();
        $this->assertCount(4, $this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH), 'premise: all four reached the stand-in');
        $this->assertSame([], $this->plaidIdsInState('stored'), 'premise: none was stored');

        $this->assertSame($snapshotsBefore[0], $this->linkSnapshot($a), 'link A: its transaction download state, cursor and stamps are untouched');
        $this->assertSame($snapshotsBefore[1], $this->linkSnapshot($b), 'link B: likewise');
        $this->assertSame($checksBefore, $this->otherChecks($a), 'the liability, investment and recurring checks keep what they recorded');

        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $this->assertCount(1, $this->plaidIdsInState('stored'), 'the next statement of the same link is still downloaded');

        $refresh = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$a.'/refresh'));
        $this->assertSame(202, $refresh->getStatusCode(), 'Refresh still answers 202');
    }
}
