<?php

namespace Tests\Feature\Statements;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Events\PlaidStatementsChanged;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\StatementCases;
use Tests\TestCase;

/**
 * Each Plaid answer to /statements/list and /statements/refresh, produced by
 * the package's real Guzzle client against the local Plaid stand-in, never by
 * a hand-written error string: the check row's outcome and sentence, the
 * memo and its period, the link's own state, the statements already stored
 * and openable, and the link's ordinary download. Every error answer echoes
 * the request's secret and access token and carries 300 characters of
 * display_message. The command under test is the real `plaid:check-statements`.
 *
 * Already pinned elsewhere and not repeated here:
 * - the memo edge to the second (StatementCadenceTest::a_refusal_holds_the_link_until_its_memo_has_run_out_and_the_second_it_has_the_link_is_asked_again);
 * - four lists in 24 hours at most and the strict hour (StatementCadenceTest, StatementCallsBudgetTest);
 * - a granted consent lifting a plan memo and a refused list followed by a consent
 *   (StatementConsentJourneyTest::a_statements_memo_older_than_the_granted_step_is_lifted_and_the_next_run_lists_and_forgets_it,
 *   ::a_consent_completed_ten_minutes_after_a_refused_list_waits_for_the_strict_interval_and_then_lists_once);
 * - a refresh refused for the plan or the institution being held off seven days and never a memo
 *   (StatementRefreshTest::a_refresh_that_fails_temporarily_is_recorded_and_not_asked_again_before_the_next_routine_check,
 *   ::a_refresh_refused_for_the_plan_or_the_institution_holds_only_the_refresh_off_for_seven_days_and_the_list_keeps_working,
 *   ::the_hold_off_ends_exactly_seven_days_after_the_refusal_and_its_sentence_goes_with_it);
 * - no refresh after a failed list on a first check (StatementCallsBudgetTest).
 */
class StatementFailurePathTest extends TestCase
{
    use FailsStatements;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFailLink();
    }

    public static function storedKindCases(): array
    {
        return StatementCases::names(['unavailable', 'keys', 'temporary', 'not_ready']);
    }

    public static function retriedCases(): array
    {
        return StatementCases::names(['keys', 'temporary', 'not_ready']);
    }

    public static function linkCases(): array
    {
        return StatementCases::names(['link']);
    }

    public static function everyCase(): array
    {
        return StatementCases::names();
    }

    /** The statements the owner can still open, as the document route serves them: Plaid statement id => bytes. */
    private function openableBytes(): array
    {
        $out = [];
        foreach (['stmt-checking-old', 'stmt-savings-new'] as $plaidId) {
            $response = $this->documentOf($this->owner, $plaidId);
            $response->assertOk();
            $out[$plaidId] = $this->servedBytes($response);
            $this->assertStringStartsWith('%PDF-', $out[$plaidId], "premise: {$plaidId} is a document");
        }

        return $out;
    }

    private function recordOfItem(): array
    {
        $row = DB::table('plaid_items')->where('id', $this->itemId)->first(['consented_products', 'consented_products_at']);

        return [$row->consented_products, $row->consented_products_at];
    }

    #[Test]
    public function the_stand_ins_plaid_shaped_answers_produce_a_list_and_two_documents_through_the_real_client(): void
    {
        $this->observe();

        $this->firstSuccessfulCheck();

        $requests = $this->standInRequestsFor(self::STATEMENTS_LIST_PATH);
        $this->assertArrayHasKey('access_token', $requests[0]['body'], 'the real client sent the link\'s access token');
        $this->assertStringStartsWith(self::SENTINEL_ACCESS_TOKEN, $requests[0]['body']['access_token']);
        $this->assertSame(200, $requests[0]['status']);
        $view = $this->statementsView();
        $this->assertSame(['current', null, null, self::zulu($this->t0), self::zulu($this->t0), null, false, false], array_values($view));
        $check = $this->checkRowOf($this->itemId);
        $this->assertSame(['idle', 'ok', null], [$check['state'], $check['outcome'], $check['message']]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'a success keeps no memo');
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
        $this->assertNoFailedJobs();
    }

    /** G10, G11, FR-022, US5.1 to US5.3: each list answer, as the owner sees it, and what it leaves untouched. */
    #[DataProvider('storedKindCases')]
    #[Test]
    public function each_list_answer_gives_its_sentence_and_changes_only_the_check_row_and_the_memo(string $name): void
    {
        $case = StatementCases::table()[$name];
        $this->observe();
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY_SECONDS);
        $this->travelTo($t1);
        $baseline = $this->checkRowOf($this->itemId);
        $stored = $this->storedStatementData();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $recordBefore = $this->recordOfItem();
        $openable = $this->openableBytes();
        $transactionsBefore = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent();
        $listsBefore = $this->listsAsked();
        $this->recorder->reset();

        $this->bindListFailure($case);
        $this->runStatementCheck();

        // One list, or none at all for a refused port; no refresh follows a failed list.
        $this->assertSame($listsBefore + ($case['behaviour'] === null ? 0 : 1), $this->listsAsked(), 'the real client sent one request to the stand-in');
        $this->assertStandInAnswerCarriedTheText($case, self::STATEMENTS_LIST_PATH);
        $this->assertSame(0, $this->refreshesAsked(), 'a failed list is never followed by a refresh');
        $this->assertSame(0, $this->queuedDownloadJobs(), 'and queues no download');

        // The sentence the owner sees.
        $view = $this->statementsView();
        $this->assertSame($case['state'], $view['state'], "state for {$name}");
        $this->assertSame($case['reason'], $view['reason'], "reason for {$name}");
        $this->assertSame($case['sentence'][0], $view['message'], "the sentence for {$name}");
        $this->assertLessThanOrEqual(255, mb_strlen((string) $view['message']));
        $this->assertSame(self::zulu($this->t0), $view['checked_at'], 'checked_at stays the last complete check');
        $this->assertSame(self::zulu($this->t0), $view['last_stored_at'], 'last_stored_at is the newest stored document');
        $nextCheck = in_array($case['memo'], ['plan', 'institution'], true) ? self::zulu($t1->copy()->addSeconds($case['hours'] * 3600 + 1)) : null;
        $this->assertSame($nextCheck, $view['next_check_at'], 'next_check_at is the memo\'s retry_at for a plan or institution answer, absent otherwise');
        $this->assertFalse($view['downloading']);
        $this->assertSame($case['offered'], $view['consent_offered'], "the consent action is offered for {$name} only when consent was refused");
        $screen = $this->statementsScreenLink();
        $this->assertSame($view, $screen['status'], 'GET /statements says what the Links screen says');

        // The stored outcome.
        $check = $this->checkRowOf($this->itemId);
        $this->assertSame('idle', $check['state']);
        $this->assertSame($case['outcome'], $check['outcome'], "outcome for {$name}");
        $this->assertSame($case['sentence'][0], $check['message']);
        $this->assertSame($t1->getTimestamp(), Carbon::parse((string) $check['requested_at'])->getTimestamp(), 'requested_at is the claim');
        $this->assertSame($baseline['completed_at'], $check['completed_at'], 'the check row keeps the last complete time');
        $this->assertSame($baseline['first_listed_at'], $check['first_listed_at']);
        $this->assertSame([$this->t0->getTimestamp(), $t1->getTimestamp()], $this->recentRequestsOf($check), 'a failed request still counts in its window');
        $this->assertSame($baseline['refreshed_at'], $check['refreshed_at'], 'a failed list asks for no refresh and records none');

        // The memo: only "not available" makes one, from the claim plus one second.
        $memo = $this->memoRow();
        if ($case['memo'] === null) {
            $this->assertNull($memo, 'no other answer is remembered');
            $this->assertSame(0, DB::table('plaid_action_memos')->count());
        } else {
            $this->assertNotNull($memo, 'a not-available answer is remembered');
            $this->assertSame($case['memo'], $memo->kind);
            $this->assertSame($case['sentence'][0], $memo->message);
            $this->assertSame($case['code'], $memo->last_error_code);
            $this->assertSame($t1->getTimestamp() + $case['hours'] * 3600 + 1, $this->retryAtOf($memo), 'retry_at is requested_at + the period + 1 s');
        }
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'a list answer is never remembered for the keys');

        // Stored data, the link, the record and the other screens: unchanged.
        $this->assertSame($stored, $this->storedStatementData(), 'the statement rows, download rows and files are byte-identical');
        $this->assertSame($openable, $this->openableBytes(), 'every stored statement still opens, byte for byte');
        $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'the link\'s sync state, row, cursor, accounts and transactions are byte-identical');
        $this->assertSame($recordBefore, $this->recordOfItem(), 'the record of consented products is never written from a statements answer');
        $this->assertSame($transactionsBefore, (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent(), 'GET /transactions is byte-identical');
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('status'), 'the link is never stopped by a statements answer');
        $this->assertNull(DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('attention_reason'));

        // Announced to open screens, never as a link change.
        $announced = $this->broadcastsOf(PlaidStatementsChanged::class);
        $this->assertNotEmpty($announced, 'the open screens are told');
        $this->assertSame(array_fill(0, count($announced), ['item_id' => $this->itemId]), $announced, 'only the link id is announced');
        $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class), 'the link did not change');

        // Nothing of Plaid's text, a token or a key anywhere; every column within its bound.
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
        $this->assertNoFailedJobs();

        // The link's own download still works, and a statements answer changed nothing about it.
        $this->downloadViaStandIn($this->itemId, 'cursor-after-failed-list');
        $this->assertSame('cursor-after-failed-list', DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('cursor'), 'the download ran and succeeded');
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('status'));
    }

    /** @return list<int> */
    private function recentRequestsOf(array $check): array
    {
        $decoded = json_decode((string) $check['recent_requests'], true);
        $this->assertIsArray($decoded, 'recent_requests is a JSON list');

        return array_values(array_map('intval', $decoded));
    }

    /** FR-029, G10: a failure is not retried before the hour; a "not available" memo holds longer; a success afterwards clears the sentence. */
    #[DataProvider('storedKindCases')]
    #[Test]
    public function a_failed_list_is_not_asked_again_inside_the_hour_and_a_retried_one_clears_the_sentence(string $name): void
    {
        $case = StatementCases::table()[$name];
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY_SECONDS);
        $this->travelTo($t1);
        $this->bindListFailure($case);
        $this->runStatementCheck();
        $this->assertNotSame('ok', $this->checkRowOf($this->itemId)['outcome'], 'premise: the answer failed as the case says');
        $stored = $this->storedStatementData();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $this->server->bind($this->app, 2.0);
        $before = $this->listsAsked();

        for ($second = 300; $second <= 3600; $second += 300) {
            $this->travelTo($t1->copy()->addSeconds($second));
            $this->runStatementCheck();
        }
        $this->assertSame($before, $this->listsAsked(), 'nothing is asked inside the hour, at +3600 s included');
        $this->assertSame($stored, $this->storedStatementData(), 'the stored statements are untouched meanwhile');

        $this->travelTo($t1->copy()->addSeconds(3601));
        $this->runStatementCheck();
        if (in_array($name, array_keys(self::retriedCases()), true)) {
            $this->assertSame($before + 1, $this->listsAsked(), 'a failed or not-ready list is asked once, right after the hour');
            $this->assertSame('ok', $this->checkRowOf($this->itemId)['outcome']);
            $view = $this->statementsView();
            $this->assertSame(['current', null, null], [$view['state'], $view['message'], $view['reason']]);
            $this->assertSame(self::zulu($t1->copy()->addSeconds(3601)), $view['checked_at']);
        } else {
            $this->assertSame($before, $this->listsAsked(), 'a not-available answer holds the link for its memo, not for the hour');
            $this->assertNotNull($this->memoRow(), 'and is still remembered');
        }
    }

    /** G12, FR-023: an answer that describes the link changes it exactly as a download receiving it does, and announces it. */
    #[DataProvider('linkCases')]
    #[Test]
    public function an_answer_that_describes_the_link_gives_the_state_a_download_gives_and_announces_it(string $name): void
    {
        $case = StatementCases::table()[$name];
        // A second link whose ordinary download receives the same answer, made before the stand-in is bound.
        $this->plaid->bind($this->app);
        $second = $this->linkStatementsLink($this->owner, $this->plaid, 'second');
        $this->server->scriptFor('/transactions/sync', $case['behaviour']);
        $this->server->scriptFor('/accounts/get', $case['behaviour']);
        $this->server->bind($this->app, 2.0);
        $this->requestSync($second);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertNotSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $second)->value('status'), 'premise: the download of the second link met the answer');

        $this->observe();
        $this->server->bind($this->app, 2.0);
        $this->firstSuccessfulCheck();
        $t1 = Carbon::now()->addSeconds(self::DAY_SECONDS);
        $this->travelTo($t1);
        $this->recorder->reset();
        $stored = $this->storedStatementData();
        $openable = $this->openableBytes();

        $this->bindListFailure($case);
        $this->runStatementCheck();
        $this->assertStandInAnswerCarriedTheText($case, self::STATEMENTS_LIST_PATH);
        $this->assertSame(0, $this->refreshesAsked());

        // The same state, sentence and retry schedule a download writes.
        $this->assertNotSame('active', $this->problemOf($this->itemId)['status'], 'the link changed state');
        $this->assertSame($this->problemOf($second), $this->problemOf($this->itemId), 'status, attention reason, message, retry schedule and secret equal what a download writes');
        $view = fn (string $id) => array_intersect_key($this->statementLinkOf($this->owner, $id), array_flip(['status', 'attention_reason', 'message', 'revoke_unconfirmed']));
        $this->assertSame($view($second), $view($this->itemId), 'the owner sees the same status, reason and message');

        // The screen: paused; the check row carries the link's own sentence.
        $statements = $this->statementsView();
        $this->assertSame([$case['state'], $case['sentence'][0], $case['offered'], null], [$statements['state'], $statements['message'], $statements['consent_offered'], $statements['next_check_at']]);
        $check = $this->checkRowOf($this->itemId);
        $this->assertSame(['idle', 'link_error'], [$check['state'], $check['outcome']]);
        $this->assertSame($this->problemOf($second)['last_error_message'], $check['message'], 'the check row holds the link\'s own sentence');
        $this->assertNotSame('', (string) $check['message']);
        $this->assertNull($this->memoRow(), 'no memo');
        $this->assertSame($stored, $this->storedStatementData(), 'stored statements and files are untouched');
        $this->assertSame($openable, $this->openableBytes(), 'and still open');

        // One announcement of the link, and the statements announcement.
        $this->assertCount(1, $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId), 'one PlaidItemStatusChanged for the link');
        $this->assertNotEmpty($this->broadcastsOf(PlaidStatementsChanged::class, $this->itemId));
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();

        // The link is no longer asked, however long it waits.
        $asked = $this->listsAsked();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $this->server->bind($this->app, 2.0);
        $this->travelTo($t1->copy()->addDays(3));
        $this->runStatementCheck();
        $this->assertSame($asked, $this->listsAsked(), 'a link that cannot download is not asked');
    }

    /** G10, FR-023: a refresh's failure, every code of the table, on a link whose list has just been recorded. */
    #[DataProvider('everyCase')]
    #[Test]
    public function each_refresh_answer_is_recorded_beside_the_list_it_followed_and_never_writes_a_memo(string $name): void
    {
        $case = StatementCases::table()[$name];
        $isLink = $case['kind'] === 'link';
        $second = null;
        if ($isLink) {
            $this->plaid->bind($this->app);
            $second = $this->linkStatementsLink($this->owner, $this->plaid, 'second');
            $this->server->scriptFor('/transactions/sync', $case['behaviour']);
            $this->server->scriptFor('/accounts/get', $case['behaviour']);
            $this->server->bind($this->app, 2.0);
            $this->requestSync($second);
            $this->workQueueOnce();
            $this->assertNotSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $second)->value('status'), 'premise: the second link met the answer');
            $this->server->bind($this->app, 2.0);
        }
        $this->observe();
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY_SECONDS);
        $this->travelTo($t1);
        $this->recorder->reset();
        $stored = $this->storedStatementData();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $record = $this->recordOfItem();
        $listsBefore = $this->listsAsked();

        $this->bindRefreshFailure($case);
        $this->runStatementCheck();

        $this->assertSame($listsBefore + 1, $this->listsAsked(), 'the list was asked and answered');
        $this->assertSame($case['behaviour'] === null ? 0 : 1, $this->refreshesAsked(), 'the stale account owed one refresh (a refused port never reaches the stand-in)');
        $this->assertStandInAnswerCarriedTheText($case, self::STATEMENTS_REFRESH_PATH);
        $row = $this->checkRowOf($this->itemId);
        $expected = StatementCases::refreshOutcome($case);
        $this->assertSame($expected, $row['refresh_outcome'], "refresh_outcome for {$name}");
        $this->assertSame($t1->getTimestamp(), Carbon::parse((string) $row['refreshed_at'])->getTimestamp(), 'the time of the call is kept whatever the answer');
        $this->assertSame($isLink ? 'link_error' : 'ok', $row['outcome'], 'the list stays the check\'s outcome unless the refresh showed the link needs the owner');
        $this->assertSame($expected === 'unavailable' ? $t1->getTimestamp() + 7 * self::DAY_SECONDS : null, $row['refresh_unavailable_until'] === null ? null : Carbon::parse((string) $row['refresh_unavailable_until'])->getTimestamp(), 'only a refusal of the plan or the institution holds the refresh off, for seven days');
        $this->assertNull($this->memoRow(), 'a refresh answer never writes the memo');
        $this->assertSame(0, DB::table('plaid_action_memos')->count());
        $this->assertSame(0, DB::table('plaid_product_refusals')->count());
        $this->assertSame($stored, $this->storedStatementData(), 'the stored statements are as the list left them');
        $this->assertSame($record, $this->recordOfItem());

        $view = $this->statementsView();
        if ($isLink) {
            $this->assertSame($this->problemOf($second), $this->problemOf($this->itemId), 'the link\'s state is what a download writes');
            $this->assertSame(['paused', StatementCases::PAUSED_LINK], [$view['state'], $view['message']]);
            $this->assertCount(1, $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId));
            $this->assertSame($this->problemOf($second)['last_error_message'], $row['message'], 'the check row holds the link\'s own sentence');
        } else {
            $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'the link is byte-identical');
            $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class));
            $this->assertSame(['current', null, $expected === 'unavailable' ? StatementStatus::REFRESH_UNAVAILABLE_MESSAGE : null, false], [$view['state'], $view['reason'], $view['message'], $view['consent_offered']]);
            $this->assertNull($row['message'], 'a refresh sentence is the view\'s, never a stored failure message');
        }
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
        $this->assertNoFailedJobs();

        // Not asked again inside the day; a paused link is never asked.
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, ['mode' => 'statements_refresh']);
        $this->server->bind($this->app, 2.0);
        $asked = [$this->listsAsked(), $this->refreshesAsked()];
        foreach ([3600, 6 * 3600, 23 * 3600] as $after) {
            $this->travelTo($t1->copy()->addSeconds($after));
            $this->runStatementCheck();
        }
        $this->assertSame($asked, [$this->listsAsked(), $this->refreshesAsked()], 'nothing is owed inside the day');
    }

    /** US5.1: a list answer that is not a list is a failed check with the plain sentence, and nothing of it is written. */
    public static function malformedLists(): array
    {
        return [
            'an object with no accounts key'  => [['statements' => []]],
            'accounts that is a string'       => [['accounts' => 'none']],
            'accounts that is an object'      => [['accounts' => ['acc-checking' => ['statements' => []]]]],
            'accounts that is null'           => [['accounts' => null]],
        ];
    }

    #[DataProvider('malformedLists')]
    #[Test]
    public function a_malformed_200_list_is_a_failed_check_with_the_plain_sentence_and_nothing_written(mixed $body): void
    {
        $this->observe();
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY_SECONDS);
        $this->travelTo($t1);
        $stored = $this->storedStatementData();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, ['mode' => 'ok_json', 'body' => $body]);
        $this->server->bind($this->app, 2.0);

        $this->runStatementCheck();

        $this->assertSame(2, $this->listsAsked(), 'premise: the list was asked');
        $requests = $this->standInRequestsFor(self::STATEMENTS_LIST_PATH);
        $this->assertSame(200, (int) end($requests)['status'], 'premise: Plaid answered 200');
        $row = $this->checkRowOf($this->itemId);
        $this->assertSame(['idle', 'failed', StatementCases::PLAIN['list']], [$row['state'], $row['outcome'], $row['message']]);
        $this->assertNull($this->memoRow(), 'a malformed answer is not remembered');
        $this->assertSame($stored, $this->storedStatementData());
        $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId));
        $view = $this->statementsView();
        $this->assertSame(['failed', StatementCases::PLAIN['list']], [$view['state'], $view['message']]);
        $this->assertSame(0, $this->refreshesAsked(), 'a list that was not a list is a failed list, and a failed list is never followed by the billed refresh');
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
    }

    /** FR-022: "no statements" is a success with no sentence; what is stored is never deleted. */
    #[Test]
    public function an_answer_with_no_statements_is_a_success_with_no_sentence_and_deletes_nothing(): void
    {
        $this->observe();
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY_SECONDS);
        $this->travelTo($t1);
        $stored = $this->storedStatementData();
        $openable = $this->openableBytes();
        $this->server->changeStatements(['drop' => ['stmt-checking-old', 'stmt-savings-new']]);
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, ['mode' => 'statements_list', 'no_statements' => true]);
        $this->server->bind($this->app, 2.0);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->runStatementCheck();

        $this->assertSame(2, $this->listsAsked());
        $row = $this->checkRowOf($this->itemId);
        $this->assertSame(['idle', 'ok', null], [$row['state'], $row['outcome'], $row['message']]);
        $this->assertSame($t1->getTimestamp(), Carbon::parse((string) $row['completed_at'])->getTimestamp(), 'the check counts as answered');
        $view = $this->statementsView();
        $this->assertSame(['current', null, null, self::zulu($t1)], [$view['state'], $view['reason'], $view['message'], $view['checked_at']]);
        $this->assertSame($stored, $this->storedStatementData(), 'nothing stored is deleted or changed');
        $this->assertSame($openable, $this->openableBytes());
        $this->assertSame(0, DB::table('plaid_action_memos')->count());
        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, 'plaid_statement_checks')), 'premise: the listener saw the check\'s own writes');
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => preg_match('/delete\s+from\s+["`]?plaid_action_memos/i', $sql) === 1)), 'with no memo present, no memo delete is issued (a delete of a missing row takes a gap lock)');
        $this->assertNothingForbidden($this->statementSurfaces());
    }

    /** G11, FR-022: a refusal for missing consent offers the step although the record names statements, and a granted step lets the next run ask. */
    #[Test]
    public function a_refusal_for_missing_consent_offers_the_step_and_a_granted_step_lets_the_next_run_ask(): void
    {
        $case = StatementCases::table()['consent ADDITIONAL_CONSENT_REQUIRED'];
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY_SECONDS);
        $this->travelTo($t1);
        $this->bindListFailure($case);
        $this->runStatementCheck();
        $this->assertSame('consent', $this->memoRow()?->kind, 'premise: the refusal is remembered as consent');
        $this->assertSame('statements,transactions', $this->recordOfItem()[0], 'premise: the record still names statements (only a health check or a consent writes it)');
        $view = $this->statementsView();
        $this->assertSame(['not_consented', null, StatementCases::CONSENT, true], [$view['state'], $view['reason'], $view['message'], $view['consent_offered']]);

        // The owner goes to Link a little over an hour later; Plaid now grants and lists.
        $this->travel(61)->minutes();
        $this->server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-1')['body']]);
        $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['statements', 'transactions']]);
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $this->server->bind($this->app, 2.0);

        $start = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'consent', 'product' => 'statements']);
        $start->assertOk();
        $this->assertSame('link-sandbox-consent-1', $start->json('link_token'), 'the start is 200, not 409 already_consented');
        $this->travel(31)->seconds();
        $finish = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'consent', 'product' => 'statements']);
        $finish->assertOk();
        $this->assertSame('granted', $finish->json('consent.outcome'));
        $this->assertFalse($this->statementsView()['consent_offered'], 'the action is no longer offered');

        // The next run asks once, not 24 hours later.
        $asked = $this->listsAsked();
        $this->runStatementCheck();
        $this->assertSame($asked + 1, $this->listsAsked(), 'exactly one request at the next run');
        $this->runStatementCheck();
        $this->assertSame($asked + 1, $this->listsAsked(), 'and not another');
        $view = $this->statementsView();
        $this->assertSame(['current', null, false], [$view['state'], $view['message'], $view['consent_offered']]);
        $this->assertNull($this->memoRow(), 'the success deleted the memo');
        $this->assertNothingForbidden($this->statementSurfaces());
    }
}
