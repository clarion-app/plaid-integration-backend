<?php

namespace Tests\Feature\Statements;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\RefreshesStatements;
use Tests\Support\StatementCases;
use Tests\TestCase;

/**
 * The billed `/statements/refresh` a check makes after its list, and only
 * when it is plausibly useful: never on a link's first completed check, only
 * when an open account that has a statement is stale (or an empty open account
 * is due), at most once a day, over a range that never covers what is already
 * held. Every answer, success or failure, comes from the local stand-in through
 * the real Guzzle client; the command under test is the real
 * `plaid:check-statements` and the queued download job is the real worker's.
 *
 * Open statement accounts are acc-checking and acc-savings. Staleness is read
 * from the statements held when the check is claimed, so each test lists its
 * statements at the first check already.
 */
class StatementRefreshTest extends TestCase
{
    use RefreshesStatements;

    private const CHECKING = 'acc-checking';
    private const SAVINGS = 'acc-savings';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRefresh();
    }

    /** The date $days before the day that is $secondsAfterT0 after T0. */
    private function daysBefore(int $days, int $secondsAfterT0 = 0): string
    {
        return $this->t0->copy()->addSeconds($secondsAfterT0)->subDays($days)->toDateString();
    }

    private function dateAt(int $secondsAfterT0): string
    {
        return $this->t0->copy()->addSeconds($secondsAfterT0)->toDateString();
    }

    /** Fresh statements for both open accounts, as of $secondsAfterT0. */
    private function freshStatements(int $secondsAfterT0 = 0): void
    {
        $this->addStatement(self::CHECKING, 'stmt-fresh-checking', $this->daysBefore(3, $secondsAfterT0));
        $this->addStatement(self::SAVINGS, 'stmt-fresh-savings', $this->daysBefore(3, $secondsAfterT0));
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function staleDays(): array
    {
        return ['24 days old: not stale' => [24, 0], '25 days old: stale' => [25, 1]];
    }

    // ---- never on the first completed check ---------------------------------

    #[Test]
    public function the_refresh_is_never_asked_on_a_links_first_completed_check_even_when_an_account_is_long_stale(): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-old-checking', $this->daysBefore(90));
        $this->addStatement(self::SAVINGS, 'stmt-old-savings', $this->daysBefore(90));
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->serverFailure());

        $this->runAt(0);
        $this->assertSame(1, $this->listsAsked(), 'premise: the first request failed');
        $this->assertNull($this->checkRowOf($id)['first_listed_at'], 'premise: no check has completed');
        $this->assertSame(0, $this->refreshesAsked(), 'a failed list is not followed by a refresh');

        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $this->runAt(3601);
        $this->assertSame(2, $this->listsAsked(), 'premise: the retry is the first completed check');
        $this->assertNotNull($this->checkRowOf($id)['first_listed_at'], 'premise: it completed');
        $this->assertSame(0, $this->refreshesAsked(), 'and it asks for no refresh although both accounts are stale');
        $this->assertSame(2, DB::table('plaid_statements')->where('plaid_item_id', $id)->count(), 'premise: the stale statements were listed');

        $this->runAt(3601 + self::DAY_SECONDS);
        $this->assertSame(1, $this->refreshesAsked(), 'the next check after it asks, after its list');
        $paths = array_values(array_filter(array_column($this->server->requests(), 'path'), fn (string $p) => in_array($p, [self::STATEMENTS_LIST_PATH, self::STATEMENTS_REFRESH_PATH], true)));
        $this->assertSame([self::STATEMENTS_LIST_PATH, self::STATEMENTS_LIST_PATH, self::STATEMENTS_LIST_PATH, self::STATEMENTS_REFRESH_PATH], $paths, 'the refresh follows the list in the same check');
    }

    // ---- staleness ----------------------------------------------------------

    #[Test]
    #[DataProvider('staleDays')]
    public function an_open_account_with_a_statement_makes_the_link_stale_at_exactly_twenty_five_days_and_not_at_twenty_four(int $age, int $expected): void
    {
        $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore($age, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->runAt(0);
        $this->assertSame(0, $this->refreshesAsked(), 'premise: nothing on the first check');

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(2, $this->listsAsked(), 'premise: the second check was made');
        $this->assertSame($expected, $this->refreshesAsked());
        if ($expected === 1) {
            $body = $this->refreshBodies()[0];
            $this->assertSame($this->dateAt(self::DAY_SECONDS), $body['end_date'], 'the range ends today');
            $this->assertSame($this->daysBefore($age - 1, self::DAY_SECONDS), $body['start_date'], 'and starts the day after the newest statement held');
        }
    }

    #[Test]
    public function the_list_and_the_refresh_are_each_made_by_the_client_built_for_them_and_never_by_another(): void
    {
        $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(25, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->runAt(0);
        $this->assertSame(0, $this->refreshesAsked(), 'premise: nothing on the first check');

        $factory = new class($this->app) extends PlaidClientFactory {
            /** @var list<string> */
            public array $built = [];

            public function forStatements(PlaidCredential $credential): PlaidClient
            {
                $this->built[] = 'list';

                return parent::forStatements($credential);
            }

            public function forStatementRefresh(PlaidCredential $credential): PlaidClient
            {
                $this->built[] = 'refresh';

                return parent::forStatementRefresh($credential);
            }
        };
        $this->app->instance(PlaidClientFactory::class, $factory);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked(), 'premise: the second check refreshed');
        $this->assertSame(['list', 'refresh'], $factory->built, 'one client for the list, then the refresh client for the refresh');
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> the first check's day, the second check's day and the refreshes expected */
    public static function periodEnds(): array
    {
        return [
            'the last day of the period is 24 days ago' => ['2026-11-23 09:00:00', 1, 0],
            'the last day of the period is 25 days ago' => ['2026-11-24 09:00:00', 1, 1],
        ];
    }

    #[Test]
    #[DataProvider('periodEnds')]
    public function an_account_whose_newest_statement_has_no_issue_date_is_stale_by_the_last_day_of_its_period(string $firstCheck, int $days, int $expected): void
    {
        $this->setUpRefresh($firstCheck);
        $id = $this->refreshLink();
        // October 2026 ends on 2026-10-31.
        $this->addStatement(self::CHECKING, 'stmt-no-date', '2026-10-15', unknownDate: true, year: 2026, month: 10);
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, $days * self::DAY_SECONDS));
        $this->runAt(0);
        $this->assertNull(DB::table('plaid_statements')->where('plaid_item_id', $id)->where('plaid_statement_id', 'stmt-no-date')->value('posted_on'), 'premise: the issue date is unknown');
        $this->assertSame(0, $this->refreshesAsked());

        $this->runAt($days * self::DAY_SECONDS);

        $this->assertSame(2, $this->listsAsked(), 'premise: the second check was made on '.$this->today());
        $this->assertSame($expected, $this->refreshesAsked());
    }

    #[Test]
    public function a_closed_account_and_a_card_never_make_a_link_stale(): void
    {
        $id = $this->refreshLink();
        $this->addStatement('acc-closed', 'stmt-closed', $this->daysBefore(100, self::DAY_SECONDS));
        $this->addStatement('acc-card', 'stmt-card', $this->daysBefore(100, self::DAY_SECONDS));
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(3, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(3, self::DAY_SECONDS));
        $this->runAt(0);
        $this->assertSame(2, DB::table('plaid_statements')->where('plaid_item_id', $id)->whereIn('plaid_statement_id', ['stmt-closed', 'stmt-card'])->count(), 'premise: the closed account\'s and the card\'s statements are held');

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(2, $this->listsAsked(), 'premise: the second check was made');
        $this->assertSame(0, $this->refreshesAsked(), 'the closed account and the card are 100 days old and make nothing stale');
    }

    // ---- the range ----------------------------------------------------------

    #[Test]
    public function the_range_starts_the_day_after_the_oldest_of_the_open_accounts_newest_statements_and_never_earlier_than_730_days(): void
    {
        $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(40, self::DAY_SECONDS));
        $this->addStatement(self::CHECKING, 'stmt-checking-older', $this->daysBefore(70, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(30, self::DAY_SECONDS));
        $this->addStatement('acc-closed', 'stmt-closed', $this->daysBefore(200, self::DAY_SECONDS));
        $this->runAt(0);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked());
        $body = $this->refreshBodies()[0];
        $this->assertSame($this->dateAt(self::DAY_SECONDS), $body['end_date'], 'end = today');
        $this->assertSame($this->daysBefore(39, self::DAY_SECONDS), $body['start_date'], 'start = the day after min(newest 40 days ago, newest 30 days ago)');
        $this->assertSame([], array_diff(array_keys($body), ['client_id', 'secret', 'access_token', 'start_date', 'end_date']), 'nothing else is asked');
    }

    #[Test]
    public function a_very_old_newest_statement_cannot_stretch_the_range_beyond_730_days(): void
    {
        $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-ancient', $this->daysBefore(800, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(800, self::DAY_SECONDS));
        $this->runAt(0);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked());
        $body = $this->refreshBodies()[0];
        $this->assertSame($this->dateAt(self::DAY_SECONDS), $body['end_date']);
        $this->assertSame($this->daysBefore(730, self::DAY_SECONDS), $body['start_date'], 'start = end - 730 days');
    }

    #[Test]
    public function with_no_statement_on_any_open_account_the_range_is_the_last_62_days(): void
    {
        $this->refreshLink();
        $this->addStatement('acc-closed', 'stmt-closed', $this->daysBefore(90, self::DAY_SECONDS));
        $this->runAt(0);
        $this->assertSame(0, $this->refreshesAsked(), 'premise: not on the first check');

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked(), 'the empty open accounts are due: nothing was ever refreshed');
        $body = $this->refreshBodies()[0];
        $this->assertSame($this->dateAt(self::DAY_SECONDS), $body['end_date']);
        $this->assertSame($this->daysBefore(62, self::DAY_SECONDS), $body['start_date'], 'only the closed account has a statement, and it counts for nothing: the last 62 days');
    }

    // ---- at most one a day --------------------------------------------------

    /** @return array<string, array{0: int, 1: int}> */
    public static function dayEdge(): array
    {
        return ['one second before 24 hours after the refresh' => [self::DAY_SECONDS - 1, 1], 'exactly 24 hours after the refresh' => [self::DAY_SECONDS, 2]];
    }

    #[Test]
    #[DataProvider('dayEdge')]
    public function a_second_refresh_waits_until_24_hours_after_the_last_one_even_when_other_checks_are_owed(int $afterRefresh, int $expected): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(60, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->runAt(0);
        $this->runAt(self::DAY_SECONDS);
        $refreshedAt = self::DAY_SECONDS;
        $this->assertSame(1, $this->refreshesAsked(), 'premise: the stale account was refreshed');
        $this->assertSame($this->t0->getTimestamp() + $refreshedAt, Carbon::parse((string) $this->checkRowOf($id)['refreshed_at'])->getTimestamp(), 'premise: refreshed_at is the refresh time');

        // The owner completes the consent step again (rule b) twice; the account is still stale.
        $this->grantConsentStep($id, $this->t0->copy()->addSeconds($refreshedAt + 3600));
        $this->runAt($refreshedAt + 7200);
        $this->assertSame(3, $this->listsAsked(), 'premise: rule b made a check');
        $this->assertSame(1, $this->refreshesAsked(), 'a check two hours after the refresh lists but does not refresh again');
        $this->grantConsentStep($id, $this->t0->copy()->addSeconds($refreshedAt + 7300));

        $this->runAt($refreshedAt + $afterRefresh);

        $this->assertSame(4, $this->listsAsked(), 'premise: the check was made');
        $this->assertSame($expected, $this->refreshesAsked());
    }

    // ---- a failed refresh ---------------------------------------------------

    #[Test]
    public function a_refresh_that_fails_temporarily_is_recorded_and_not_asked_again_before_the_next_routine_check(): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(60, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, StatementCases::table()['API 500 INTERNAL_SERVER_ERROR']['behaviour']);
        $this->runAt(0);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked(), 'premise: the refresh was asked');
        $row = $this->checkRowOf($id);
        $this->assertSame('failed', $row['refresh_outcome']);
        $this->assertSame('ok', $row['outcome'], 'the list was recorded and stays the check\'s outcome');
        $this->assertNull($row['refresh_unavailable_until'], 'a temporary failure holds nothing off');
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'and remembers nothing');

        // Checks owed within the day (the owner completes the consent step again) never repeat the billed call.
        foreach ([3, 9] as $n) {
            $this->grantConsentStep($id, $this->t0->copy()->addSeconds(self::DAY_SECONDS + $n * 3600 - 60));
            $this->runAt(self::DAY_SECONDS + $n * 3600);
        }
        $this->assertSame(4, $this->listsAsked(), 'premise: two more checks were made');
        $this->assertSame(1, $this->refreshesAsked(), 'the failed refresh is not retried before the next routine check');

        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, ['mode' => 'statements_refresh']);
        $this->runAt(2 * self::DAY_SECONDS + 9 * 3600);
        $this->assertSame(2, $this->refreshesAsked(), 'the routine check a day after the last refresh asks again');
        $this->assertSame('ok', $this->checkRowOf($id)['refresh_outcome']);
    }

    #[Test]
    public function a_refresh_that_stalls_past_its_clients_time_is_a_failed_refresh_and_the_list_stays_recorded(): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(60, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->runAt(0);
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, StatementCases::table()['a stalled connection']['behaviour']);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked(), 'premise: the refresh was asked');
        $row = $this->checkRowOf($id);
        $this->assertSame('failed', $row['refresh_outcome'], 'a refresh that never answers is a temporary failure');
        $this->assertSame('ok', $row['outcome'], 'and the list of the same check stays recorded');
        $this->assertSame('idle', $row['state'], 'the check is over');
        $this->assertSame(2, $this->listsAsked());
    }

    // ---- a refused refresh --------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function refusals(): array
    {
        return [
            'plan PRODUCT_NOT_ENABLED'           => ['plan PRODUCT_NOT_ENABLED'],
            'plan INVALID_PRODUCT'               => ['plan INVALID_PRODUCT'],
            'institution PRODUCTS_NOT_SUPPORTED' => ['institution PRODUCTS_NOT_SUPPORTED'],
        ];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_refresh_refused_for_the_plan_or_the_institution_holds_only_the_refresh_off_for_seven_days_and_the_list_keeps_working(string $case): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(60, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, StatementCases::table()[$case]['behaviour']);
        $this->runAt(0);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked(), 'premise: the refresh was asked and refused');
        $row = $this->checkRowOf($id);
        $this->assertSame('unavailable', $row['refresh_outcome']);
        $this->assertSame($this->t0->getTimestamp() + self::DAY_SECONDS + 7 * self::DAY_SECONDS, Carbon::parse((string) $row['refresh_unavailable_until'])->getTimestamp(), 'held off for 7 days from the refusal');
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'the product is not remembered as unavailable');
        $this->assertSame('ok', $row['outcome'], 'the list was recorded');
        $block = $this->statementLinkOf($this->owner, $id)['statements'];
        $this->assertSame('current', $block['state'], 'the statements still show as current');
        $this->assertSame(StatementStatus::REFRESH_UNAVAILABLE_MESSAGE, $block['message'], 'with the refresh sentence');
        $this->assertNull($this->checkRowOf($id)['message'], 'the sentence is the view\'s, not a stored failure message');

        // Daily lists go on, with no more refresh until the hold-off has run out.
        for ($day = 2; $day <= 7; $day++) {
            $this->runAt($day * self::DAY_SECONDS);
        }
        $this->assertSame(8, $this->listsAsked(), 'the list keeps working every day');
        $this->assertSame(1, $this->refreshesAsked(), 'and the refresh is not asked inside the seven days');
        $this->assertSame(StatementStatus::REFRESH_UNAVAILABLE_MESSAGE, $this->statementLinkOf($this->owner, $id)['statements']['message']);
    }

    /** @return array<string, array{0: int, 1: int, 2: bool}> */
    public static function holdOffEdge(): array
    {
        return [
            'one second before the seven days are over' => [-1, 1, true],
            'exactly when the seven days are over'      => [0, 2, false],
        ];
    }

    #[Test]
    #[DataProvider('holdOffEdge')]
    public function the_hold_off_ends_exactly_seven_days_after_the_refusal_and_its_sentence_goes_with_it(int $offset, int $expected, bool $sentence): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(60, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, StatementCases::table()['plan PRODUCT_NOT_ENABLED']['behaviour']);
        $this->runAt(0);
        $this->runAt(self::DAY_SECONDS);
        $this->assertSame(1, $this->refreshesAsked(), 'premise: refused on day 1');
        for ($day = 2; $day <= 7; $day++) {
            $this->runAt($day * self::DAY_SECONDS);
        }
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, ['mode' => 'statements_refresh']);
        $edge = 8 * self::DAY_SECONDS;
        if ($offset < 0) {
            $this->grantConsentStep($id, $this->t0->copy()->addSeconds(7 * self::DAY_SECONDS + 60));
        }

        $this->runAt($edge + $offset);

        $this->assertSame($expected, $this->refreshesAsked());
        $message = $this->statementLinkOf($this->owner, $id)['statements']['message'];
        if ($sentence) {
            $this->assertSame(StatementStatus::REFRESH_UNAVAILABLE_MESSAGE, $message, 'the sentence is still shown');
        } else {
            $this->assertNull($message, 'the sentence is gone with the hold-off');
            $this->assertSame('ok', $this->checkRowOf($id)['refresh_outcome']);
        }
    }

    // ---- a refresh that shows the link needs the owner ----------------------

    #[Test]
    public function a_refresh_that_reports_a_link_error_pauses_the_link_through_the_recorder_and_ends_the_check_as_a_link_error(): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking', $this->daysBefore(60, self::DAY_SECONDS));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(2, self::DAY_SECONDS));
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, StatementCases::table()['link ITEM_LOGIN_REQUIRED']['behaviour']);
        $this->runAt(0);
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('status'), 'premise: the link is active');

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked(), 'premise: the refresh was asked');
        $state = DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->first();
        $this->assertSame('needs_attention', $state->status, 'the link needs the owner');
        $this->assertSame('ITEM_LOGIN_REQUIRED', $state->attention_reason);
        $this->assertSame('link_error', $this->checkRowOf($id)['outcome']);
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'refresh never writes the memo');

        $this->runAt(3 * self::DAY_SECONDS);
        $this->assertSame(2, $this->listsAsked(), 'a paused link is asked nothing more');
        $this->assertSame(1, $this->refreshesAsked());
    }

    // ---- simulated days (SC-003) --------------------------------------------

    #[Test]
    public function a_statement_issued_after_a_refresh_is_listed_within_two_days_and_its_document_stored_with_no_owner_action(): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking-old', $this->daysBefore(20));
        $this->addStatement(self::SAVINGS, 'stmt-savings', $this->daysBefore(1));
        $issuedOn = null;
        $newRow = fn () => DB::table('plaid_statements')->where('plaid_item_id', $id)->where('plaid_statement_id', 'stmt-checking-new')->first();

        for ($day = 0; $day <= 8; $day++) {
            $this->at($day * self::DAY_SECONDS);
            $this->runStatementDownloads();
            if ($issuedOn === null && $this->refreshesAsked() === 1) {
                $issuedOn = $day;
                $this->assertNull($newRow(), 'premise: the statement is issued after the refresh and Plaid lists nothing new yet');
                $this->addStatement(self::CHECKING, 'stmt-checking-new', $this->dateAt($day * self::DAY_SECONDS));
            }
        }
        $this->assertNoFailedJobs();

        $this->assertSame(5, $issuedOn, 'premise: the checking account went stale on day 5 (20 days old on day 0) and was refreshed then');
        $this->assertSame(1, $this->refreshesAsked(), 'and nothing was refreshed after the new statement arrived');
        $row = $newRow();
        $this->assertNotNull($row, 'the new statement is listed');
        $this->assertSame('stored', $row->document_state, 'and its document stored, with no owner action');
        $this->assertNotNull($row->stored_at);
        $this->assertLessThanOrEqual(
            $issuedOn * self::DAY_SECONDS + 2 * self::DAY_SECONDS,
            Carbon::parse((string) $row->created_at)->getTimestamp() - $this->t0->getTimestamp(),
            'listed by the second day after it was issued'
        );
        $this->assertSame(3, DB::table('plaid_statements')->where('plaid_item_id', $id)->where('document_state', 'stored')->count(), 'every listed document was stored once');
        $this->assertSame([], array_filter($this->server->statementDownloads(), fn (int $n) => $n !== 1), 'each downloaded exactly once');
        $this->assertTrue(
            DeterministicId::statement((string) $this->owner->id, 'stmt-checking-new') === $row->id,
            'premise: the row carries the deterministic id'
        );
    }

    // ---- an account Plaid never lists (D53, U1) --------------------------------

    /** The newest issue date held for acc-checking, before the next check. */
    private function newestHeldChecking(): ?string
    {
        $account = DeterministicId::account((string) $this->owner->id, self::CHECKING);
        $newest = DB::table('plaid_statements')->where('plaid_account_id', $account)->whereNull('deleted_at')->max('posted_on');

        return $newest === null ? null : Carbon::parse((string) $newest)->toDateString();
    }

    #[Test]
    public function an_empty_open_account_costs_at_most_one_refresh_in_25_days_and_no_range_covers_the_statements_held(): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking-0', $this->dateAt(0));
        $refreshedOnDays = [];
        $ranges = [];

        // The command every three hours for 75 days; the stand-in adds a statement of the checking account every 20 days
        // and never lists the savings account.
        for ($tick = 0; $tick <= 75 * 8; $tick++) {
            $at = $tick * 3 * 3600;
            $day = intdiv($at, self::DAY_SECONDS);
            if ($at % self::DAY_SECONDS === 0 && $day > 0 && $day % 20 === 0) {
                $this->addStatement(self::CHECKING, 'stmt-checking-'.$day, $this->dateAt($at));
            }
            $before = $this->refreshesAsked();
            $held = $this->newestHeldChecking();
            $this->at($at);
            $this->runStatementCheck();
            if ($this->refreshesAsked() > $before) {
                $refreshedOnDays[] = $at / self::DAY_SECONDS;
                $ranges[] = [$this->refreshBodies()[$before], $held];
            }
        }
        $this->assertNoFailedJobs();

        $this->assertSame([1.0, 26.0, 51.0], array_map('floatval', $refreshedOnDays), 'exactly three refreshes in 75 days: on days 1, 26 and 51 after the first check');
        foreach ($ranges as [$body, $held]) {
            $this->assertNotNull($held, 'premise: the checking account held a statement');
            $this->assertGreaterThan($held, $body['start_date'], 'the range starts after the newest statement the checking account holds');
            $this->assertSame(1, (int) Carbon::parse($held)->diffInDays(Carbon::parse($body['start_date'])), 'on the day after it');
        }
        $this->assertSame('ok', $this->checkRowOf($id)['refresh_outcome']);
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function twentyFiveDayEdge(): array
    {
        return [
            'one second before 25 days after the last refresh' => [-1, 1],
            'exactly 25 days after the last refresh'           => [0, 2],
        ];
    }

    #[Test]
    #[DataProvider('twentyFiveDayEdge')]
    public function an_empty_accounts_refresh_is_due_exactly_25_days_after_the_links_last_refresh(int $offset, int $expected): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking-0', $this->dateAt(0));
        $this->runAt(0);
        $this->runAt(self::DAY_SECONDS);
        $this->assertSame(1, $this->refreshesAsked(), 'premise: the empty savings account was due on day 1');
        $refreshedAt = self::DAY_SECONDS;
        // The checking account stays fresh.
        $this->addStatement(self::CHECKING, 'stmt-checking-15', $this->dateAt(15 * self::DAY_SECONDS));
        $this->runAt(16 * self::DAY_SECONDS);
        $this->assertSame(1, $this->refreshesAsked(), 'premise: nothing more on day 16');
        if ($offset < 0) {
            $this->grantConsentStep($id, $this->t0->copy()->addSeconds(17 * self::DAY_SECONDS));
        }
        $edge = $refreshedAt + 25 * self::DAY_SECONDS + $offset;

        $this->runAt($edge);

        $this->assertSame(4, $this->listsAsked(), 'premise: the check was made');
        $this->assertSame($expected, $this->refreshesAsked());
        $this->assertSame($this->dateAt($edge), $this->refreshesAsked() > 1 ? $this->refreshBodies()[1]['end_date'] : $this->dateAt($edge));
    }

    #[Test]
    public function with_no_statement_on_any_open_account_the_range_is_the_last_62_days_and_the_next_refresh_is_25_days_later(): void
    {
        $this->refreshLink();
        $this->runAt(0);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(1, $this->refreshesAsked());
        $body = $this->refreshBodies()[0];
        $this->assertSame($this->dateAt(self::DAY_SECONDS), $body['end_date']);
        $this->assertSame($this->daysBefore(62, self::DAY_SECONDS), $body['start_date'], 'only empty accounts: the last 62 days');
        for ($day = 2; $day <= 25; $day++) {
            $this->runAt($day * self::DAY_SECONDS);
        }
        $this->assertSame(1, $this->refreshesAsked(), 'one a day is not what an empty account costs');
        $this->runAt(26 * self::DAY_SECONDS);
        $this->assertSame(2, $this->refreshesAsked(), 'one every 25 days');
    }

    #[Test]
    public function a_link_whose_checking_goes_stale_while_the_savings_stays_empty_refreshes_daily_only_until_the_new_statement_is_listed(): void
    {
        $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking-old', $this->daysBefore(30));
        $this->runAt(0);
        $this->assertSame(0, $this->refreshesAsked(), 'premise: not on the first check');

        $this->runAt(self::DAY_SECONDS);
        $this->assertSame(1, $this->refreshesAsked(), 'day 1: the checking account is stale');
        $this->runAt(2 * self::DAY_SECONDS);
        $this->assertSame(2, $this->refreshesAsked(), 'day 2: still stale, refreshed again a day later');
        $this->addStatement(self::CHECKING, 'stmt-checking-new', $this->dateAt(2 * self::DAY_SECONDS));

        for ($day = 3; $day <= 10; $day++) {
            $this->runAt($day * self::DAY_SECONDS);
        }
        $this->assertSame(2, $this->refreshesAsked(), 'once the new statement is listed the empty savings account adds nothing');
        $this->assertSame(11, $this->listsAsked(), 'premise: a list a day');
    }

    #[Test]
    #[DataProvider('twentyFiveDayEdge')]
    public function the_25_days_of_an_empty_account_run_from_the_last_refresh_even_when_staleness_caused_it(int $offset, int $expected): void
    {
        $id = $this->refreshLink();
        $this->addStatement(self::CHECKING, 'stmt-checking-old', $this->daysBefore(30));
        $this->runAt(0);
        $this->runAt(self::DAY_SECONDS);
        $this->runAt(2 * self::DAY_SECONDS);
        $this->assertSame(2, $this->refreshesAsked(), 'premise: two stale refreshes, the last on day 2');
        $this->addStatement(self::CHECKING, 'stmt-checking-new', $this->dateAt(2 * self::DAY_SECONDS));
        $this->runAt(3 * self::DAY_SECONDS);
        $this->addStatement(self::CHECKING, 'stmt-checking-20', $this->dateAt(20 * self::DAY_SECONDS));
        $this->runAt(20 * self::DAY_SECONDS);
        $this->assertSame(2, $this->refreshesAsked(), 'premise: no refresh while the account is fresh and the empty one is not yet due');
        if ($offset < 0) {
            $this->grantConsentStep($id, $this->t0->copy()->addSeconds(20 * self::DAY_SECONDS + 60));
        }

        $this->runAt(2 * self::DAY_SECONDS + 25 * self::DAY_SECONDS + $offset);

        $this->assertSame($expected + 1, $this->refreshesAsked(), 'the empty account is due 25 days after the refresh a stale account caused, and not before');
    }
}
