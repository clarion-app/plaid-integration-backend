<?php

namespace Tests\Feature\Statements;

use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\RefreshesStatements;
use Tests\Support\StatementCases;
use Tests\TestCase;

/**
 * When a statements check is owed and when it is not, each comparison decided
 * on a whole second tested a second either side of its edge. The link is made
 * through POST /items and the queued first download; the command under test is
 * the real `plaid:check-statements`; Plaid's answers (successes and every
 * failure) come from the local stand-in through the real Guzzle client.
 *
 * Rule b (a consent confirmed in a later second than the last request) and the
 * memo lifted by a granted consent are pinned in StatementConsentJourneyTest
 * and not repeated; the one-hour spacing after a refusal in the same file.
 */
class StatementCadenceTest extends TestCase
{
    use RefreshesStatements;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRefresh();
    }

    #[Test]
    public function a_link_never_completed_is_owed_a_check_and_a_completed_one_is_not_owed_again_within_the_day(): void
    {
        $id = $this->refreshLink();
        $this->assertNull(DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->value('completed_at'), 'premise: no check row has completed');

        $this->runAt(0);
        $this->assertSame(1, $this->listsAsked(), 'rule a: the first check is made');
        $this->assertNotNull($this->checkRowOf($id)['completed_at'], 'premise: it completed');

        foreach ([60, 3601, 7200, 36000, self::DAY_SECONDS - 1] as $second) {
            $this->runAt($second);
        }
        $this->assertSame(1, $this->listsAsked(), 'nothing is owed again until the day is over');
    }

    #[Test]
    public function the_routine_check_is_made_at_exactly_twenty_four_hours_after_the_last_complete_one_and_not_a_second_before(): void
    {
        $id = $this->refreshLink();
        $this->runAt(0);
        $this->assertSame($this->t0->getTimestamp(), Carbon::parse((string) $this->checkRowOf($id)['completed_at'])->getTimestamp(), 'premise: completed at T0');

        $this->runAt(self::DAY_SECONDS - 1);
        $this->assertSame(1, $this->listsAsked(), 'one second before the day is over: nothing is asked');

        $this->runAt(self::DAY_SECONDS);
        $this->assertSame(2, $this->listsAsked(), 'at +24 h exactly: asked once');

        $this->runAt(self::DAY_SECONDS + 300);
        $this->assertSame(2, $this->listsAsked(), 'five minutes later nothing is owed again');
    }

    /** @return array<string, array{0: string}> */
    public static function retryableAnswers(): array
    {
        return ['a temporary failure' => ['serverFailure'], 'not ready' => ['notReadyAnswer']];
    }

    #[Test]
    #[DataProvider('retryableAnswers')]
    public function a_failed_or_not_ready_check_of_a_completed_link_is_retried_after_more_than_an_hour_and_not_again_once_it_succeeds(string $answer): void
    {
        $id = $this->refreshLink();
        $this->runAt(0);
        $this->assertSame(1, $this->listsAsked(), 'premise: the first check completed');
        $completedAt = Carbon::parse((string) $this->checkRowOf($id)['completed_at']);

        // The owner completes the consent step again two hours later (rule b), and Plaid cannot answer.
        $this->grantConsentStep($id, $this->t0->copy()->addSeconds(7200));
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->{$answer}());
        $this->runAt(7200);
        $this->assertSame(2, $this->listsAsked(), 'premise: the consent made the check owed');
        $row = $this->checkRowOf($id);
        $this->assertSame($answer === 'notReadyAnswer' ? 'not_ready' : 'failed', $row['outcome'], 'premise: the check did not succeed');
        $this->assertSame($completedAt->getTimestamp(), Carbon::parse((string) $row['completed_at'])->getTimestamp(), 'premise: so only the retry rule owes the next one, not the daily one or the consent');

        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $this->runAt(7200 + 3600);
        $this->assertSame(2, $this->listsAsked(), 'at exactly requested_at + 3600: nothing');

        $this->runAt(7200 + 3601);
        $this->assertSame(3, $this->listsAsked(), 'one second more than an hour after: asked again');
        $this->assertSame('ok', $this->checkRowOf($id)['outcome'], 'and it succeeded');

        $this->runAt(7200 + 3601 + 7200);
        $this->runAt(7200 + 3601 + 36000);
        $this->assertSame(3, $this->listsAsked(), 'a success is not retried and the daily rule is not yet due');
    }

    #[Test]
    #[DataProvider('retryableAnswers')]
    public function the_fifth_claim_waits_until_the_first_is_more_than_twenty_four_hours_old_and_every_claim_is_more_than_an_hour_after_the_one_before(string $answer): void
    {
        $this->refreshLink();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->{$answer}());

        foreach ([0, 3600, 3601, 7202, 10803] as $second) {
            $this->runAt($second);
        }
        $this->assertSame(4, $this->listsAsked(), 'four requests, each more than an hour after the one before (the run at exactly +3600 asks nothing)');

        $this->runAt(self::DAY_SECONDS - 1);
        $this->assertSame(4, $this->listsAsked(), 'the first is still inside the window');

        $this->runAt(self::DAY_SECONDS);
        $this->assertSame(4, $this->listsAsked(), 'at exactly 86400 s the first still counts: at most four in the window');

        $this->runAt(self::DAY_SECONDS + 1);
        $this->assertSame(5, $this->listsAsked(), 'one second more: the first has left the window');
    }

    #[Test]
    public function a_check_that_has_not_moved_counts_as_running_up_to_the_second_before_its_bound_and_not_at_it(): void
    {
        $id = $this->refreshLink();
        $this->runAt(0);
        $this->assertSame(1, $this->listsAsked(), 'premise: the first check completed');
        $bound = (int) config('plaid-integration.statements_list_timeout_seconds') + (int) config('plaid-integration.statements_refresh_timeout_seconds')
            + (int) config('plaid-integration.statements_http_connect_timeout_seconds') + 60;
        $this->assertSame(130, $bound, 'premise: the bound is 130 s with the shipped timeouts');

        // A run that died after its claim and moved no further: the row says it is still requesting, and the
        // last answer failed, so that rule c owes a check; the interval and the day are long past.
        $progressAt = $this->t0->copy()->addSeconds(7200);
        DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->update([
            'state' => 'requesting', 'attempt_id' => (string) \Illuminate\Support\Str::uuid(), 'outcome' => 'failed', 'progress_at' => $progressAt,
        ]);

        $this->travelTo($progressAt->copy()->addSeconds($bound - 1));
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'one second before the bound: the check still counts as running, nothing is asked');

        $this->travelTo($progressAt->copy()->addSeconds($bound));
        $this->runStatementCheck();
        $this->assertSame(2, $this->listsAsked(), 'at the bound it has not moved for long enough: the next claim takes over');
        $this->assertSame('ok', $this->checkRowOf($id)['outcome'], 'and records its answer');
    }

    #[Test]
    public function a_refusal_holds_the_link_until_its_memo_has_run_out_and_the_second_it_has_the_link_is_asked_again(): void
    {
        $id = $this->refreshLink();
        $row = StatementCases::table()['plan PRODUCT_NOT_ENABLED'];
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $row['behaviour']);
        $this->runAt(0);
        $this->assertSame(1, $this->listsAsked(), 'premise: the first request was refused');
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->first();
        $this->assertNotNull($memo, 'premise: the refusal was remembered');
        $retryAt = Carbon::parse((string) $memo->retry_at);
        $this->assertSame($this->t0->getTimestamp() + $row['hours'] * 3600 + 1, $retryAt->getTimestamp(), 'premise: the memo lasts its hours from the claim and one second more');
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());

        $this->travelTo($retryAt->copy()->subSecond());
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'one second before retry_at the memo still holds the link');

        $this->travelTo($retryAt);
        $this->runStatementCheck();
        $this->assertSame(2, $this->listsAsked(), 'at retry_at the memo is dead and the link is asked');
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'and the answer forgets it');
    }

    #[Test]
    public function a_check_whose_run_budget_ended_between_its_claim_and_its_call_is_stopped_asks_nothing_and_still_counts_in_its_window(): void
    {
        $id = $this->refreshLink();
        $armed = true;
        \Illuminate\Support\Facades\Event::listen(TransactionCommitted::class, function () use (&$armed, $id): void {
            $row = DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->first();
            if ($armed && $row !== null && $row->state === 'requesting') {
                $armed = false;
                $this->travelTo(Carbon::now()->addSeconds((int) config('plaid-integration.statements_run_seconds') + 1));
            }
        });

        $this->runAt(0);
        $this->assertFalse($armed, 'premise: the claim was made and the run budget used up after it');
        $this->assertSame(0, $this->listsAsked(), 'no request was made after the budget ended');
        $row = $this->checkRowOf($id);
        $this->assertSame('stopped', $row['outcome'], 'the claim was released as stopped');
        $this->assertSame('idle', $row['state']);
        $this->assertSame($this->t0->getTimestamp(), Carbon::parse((string) $row['requested_at'])->getTimestamp(), 'its request time is kept');
        $this->assertSame([$this->t0->getTimestamp()], json_decode((string) $row['recent_requests'], true), 'and the window counts it');

        $this->runAt(3600);
        $this->assertSame(0, $this->listsAsked(), 'a stopped check is held to the interval too: nothing at exactly +3600');
        $this->runAt(3601);
        $this->assertSame(1, $this->listsAsked(), 'a stopped check is owed again, and is asked once the interval has passed');
        $this->assertCount(2, json_decode((string) $this->checkRowOf($id)['recent_requests'], true), 'both claims count in the window');
    }
}
