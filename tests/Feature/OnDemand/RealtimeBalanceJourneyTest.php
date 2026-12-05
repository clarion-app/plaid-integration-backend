<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Events\PlaidAccountChanged;
use ClarionApp\PlaidIntegration\Jobs\ReadRealtimeBalanceJob;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T043: one account's real-time balance, start to finish, over a link
 * made through POST /items and its queued first download (quickstart section 4,
 * G12, FR-007/008/009/013, SC-002, user story 2 scenarios 1 and 6). Only
 * Plaid's HTTP answers are scripted; the queued job is run by a real worker and
 * billed calls are counted at the Plaid transport.
 *
 * The large value is 15 integer digits and one fraction digit: exact in a PHP
 * double, which is all the SQLite fast suite can hold. The 19-digit value is
 * proven on MariaDB in RealDatabase/BalanceDownloadRaceTest.
 */
class RealtimeBalanceJourneyTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    #[Test]
    public function asking_answers_202_with_the_account_in_progress_queues_one_job_and_broadcasts_the_queued_state(): void
    {
        $this->setUpBalanceLink();
        $recorder = $this->recordBroadcasts();
        $this->scriptReading('acc-2', 400.5, 599.5);

        $response = $this->postBalance('acc-2');

        $response->assertStatus(202);
        $account = $response->json('data');
        $this->assertSame($this->accountId('acc-2'), $account['id']);
        $this->assertSame('in_progress', $account['realtime_balance']['state']);
        $this->assertFalse($account['realtime_balance']['offered']);
        $this->assertSame('in_progress', $account['realtime_balance']['reason']);
        $this->assertNotNull($account['realtime_balance']['in_progress_until']);
        $this->assertSame('cached', $account['balance_source']);
        $this->assertSame('250.0000', $account['current_balance'], 'nothing is replaced before the bank answers');

        $this->assertSame(1, DB::table('jobs')->count(), 'exactly one job is queued');
        $job = $this->queuedReading();
        $this->assertInstanceOf(ReadRealtimeBalanceJob::class, $job);
        $this->assertSame($this->accountId('acc-2'), $job->accountId);
        $this->assertSame($this->readingRow()->attempt_id, $job->attemptId, 'the payload is the account and the claim');
        $this->assertSame(0, $this->balanceCalls(), 'the request itself makes no call (FR-008)');

        $events = $recorder->broadcasts;
        $this->assertCount(1, $events, 'one PlaidAccountChanged for the queued state');
        $this->assertSame(PlaidAccountChanged::class, $events[0]['event']);
        $this->assertSame(['private-User.'.$this->user->id], $events[0]['channels']);
        $this->assertSame($this->projection($account), $this->sorted($events[0]['payload']));
    }

    #[Test]
    public function the_reading_replaces_the_cached_balance_marks_it_real_time_and_tells_the_open_screens(): void
    {
        $this->setUpBalanceLink();
        $bridge = $this->enableRecordingBridge();
        $recorder = $this->recordBroadcasts();
        $before = $this->accountRow('acc-2');
        $cachedAt = $before->balance_updated_at;
        $snapshot = null;
        $this->plaid->route(self::BALANCE_PATH, function (RequestInterface $request) use (&$snapshot) {
            // The call is in flight: the reading has started, so the screen shows it as such.
            $snapshot = $this->accountJson('acc-2');

            return PlaidResponses::balanceGet([PlaidResponses::account('acc-2', current: 400.5, available: 599.5)]);
        });
        $posted = $this->requestReading('acc-2');
        $this->travel(5)->seconds();
        $readAt = Carbon::now();
        $bridge->reset();

        $this->runReadingJob();

        $this->assertSame(1, $this->balanceCalls(), 'exactly one /accounts/balance/get');
        $this->assertSame(['acc-2'], $this->plaid->bodiesFor(self::BALANCE_PATH)[0]['options']['account_ids'], 'only the requested account is asked for');
        $account = $this->accountJson('acc-2');
        $this->assertSame('400.5000', $account['current_balance'], "Plaid's exact current");
        $this->assertSame('599.5000', $account['available_balance'], "Plaid's exact available");
        $this->assertSame('realtime', $account['balance_source']);
        $this->assertNotNull($account['balance_realtime_at']);
        $this->assertTrue(Carbon::parse($account['balance_realtime_at'])->equalTo($readAt), 'the mark carries the reading time');
        $this->assertTrue(Carbon::parse($account['balance_updated_at'])->equalTo($readAt), 'balance_updated_at is the reading time too');
        $this->assertFalse(Carbon::parse($account['balance_updated_at'])->equalTo(Carbon::parse($cachedAt)), 'premise: it moved');
        $this->assertSame('1000.0000', $account['credit_limit'], 'the limit is untouched (FR-013)');
        $this->assertSame(40, $account['credit_utilization'], 'utilisation is computed from the new balance: 400.5 of 1000');
        $this->assertSame('ended', $account['realtime_balance']['state']);
        $this->assertSame('ok', $account['realtime_balance']['outcome']);
        $this->assertTrue(Carbon::parse($account['realtime_balance']['ended_at'])->equalTo($readAt));

        $row = $this->readingRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('ok', $row->outcome);
        $this->assertNull($row->message);

        // Three pushes on the owner's channel: queued, started, ended; each is
        // the account as GET /items shows it at that moment, plus item_id.
        $events = $recorder->broadcasts;
        $this->assertCount(3, $events, 'PlaidAccountChanged for queued, started and ended');
        foreach ($events as $event) {
            $this->assertSame(PlaidAccountChanged::class, $event['event']);
            $this->assertSame(['private-User.'.$this->user->id], $event['channels'], 'the owner only');
        }
        $this->assertSame($this->projection($posted->json('data')), $this->sorted($events[0]['payload']), 'queued');
        $this->assertNotNull($snapshot, 'premise: the call was made while the reading was under way');
        $this->assertSame('in_progress', $snapshot['realtime_balance']['state']);
        $this->assertSame($this->projection($snapshot), $this->sorted($events[1]['payload']), 'started');
        $this->assertSame($this->projection($account), $this->sorted($events[2]['payload']), 'ended');

        // The bridge publishes the account with its mark, and nothing of the reading row.
        $published = array_values(array_filter(
            $bridge->payloadsFor('plaid_accounts'),
            fn (array $entry) => ($entry['tableData']['id'] ?? null) === $this->accountId('acc-2')
        ));
        $this->assertNotSame([], $published, 'the account is published');
        $last = end($published)['tableData'];
        $this->assertArrayHasKey('balance_realtime_at', $last);
        $this->assertNotNull($last['balance_realtime_at']);
        $this->assertSame('400.5000', (string) $last['current_balance']);
        foreach (['baseline', 'attempt_id', 'balance_read'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $bridge->allPayloadText(), "no published payload carries {$forbidden}");
        }
    }

    #[Test]
    public function only_the_requested_account_changes_and_the_other_has_no_mark(): void
    {
        $this->setUpBalanceLink();
        $other = $this->accountRow('acc-1');

        $this->readBalance('acc-2', 400.5, 599.5);

        $this->assertEquals($other, $this->accountRow('acc-1'), 'the other account row is byte-identical (D2)');
        $account = $this->accountJson('acc-1');
        $this->assertSame('cached', $account['balance_source']);
        $this->assertNull($account['balance_realtime_at']);
        $this->assertSame('idle', $account['realtime_balance']['state']);
        $this->assertNull($this->readingRow('acc-1'), 'no reading row exists for it');
    }

    #[Test]
    public function an_exact_large_value_is_stored_as_plaid_sent_it(): void
    {
        $this->setUpBalanceLink();
        $answer = PlaidResponses::balanceGet([PlaidResponses::account('acc-1', current: 0, available: 0)]);
        $answer['body'] = str_replace(
            ['"available":0', '"current":0'],
            ['"available":123456789012345.5', '"current":123456789012344.5'],
            json_encode($answer['body'])
        );
        $this->assertStringContainsString('"current":123456789012344.5', $answer['body'], 'premise: the wire carries the exact token');
        $this->plaid->route(self::BALANCE_PATH, $answer);

        $this->requestReading('acc-1');
        $this->travel(5)->seconds();
        $this->runReadingJob();

        $account = $this->accountJson('acc-1');
        $this->assertSame('123456789012344.5000', $account['current_balance']);
        $this->assertSame('123456789012345.5000', $account['available_balance']);
        $this->assertSame('realtime', $account['balance_source']);
    }

    #[Test]
    public function an_answer_without_available_stores_null_for_it_and_is_still_marked_real_time(): void
    {
        $this->setUpBalanceLink();
        $this->assertSame('100.0000', $this->accountJson('acc-1')['available_balance'], 'premise: a cached available exists');

        $this->readBalance('acc-1', 120.5, null);

        $account = $this->accountJson('acc-1');
        $this->assertSame('120.5000', $account['current_balance']);
        $this->assertNull($account['available_balance'], 'an omitted value is stored as null, shown as not known');
        $this->assertSame('realtime', $account['balance_source']);
        $this->assertSame('ok', $account['realtime_balance']['outcome']);
    }

    #[Test]
    public function an_answer_without_the_account_is_account_missing(): void
    {
        $this->setUpBalanceLink();
        $bridge = $this->enableRecordingBridge();
        $recorder = $this->recordBroadcasts();
        $before = $this->accountRow('acc-2');
        // Plaid answers 200, but its accounts[] holds only the other account of the link.
        $this->plaid->route(self::BALANCE_PATH, PlaidResponses::balanceGet([PlaidResponses::account('acc-1', current: 1.5, available: 1.5)]));
        $this->requestReading('acc-2');
        $this->travel(5)->seconds();
        $bridge->reset();

        $this->runReadingJob();

        $this->assertSame(1, $this->balanceCalls());
        $this->assertSame(['acc-2'], $this->plaid->bodiesFor(self::BALANCE_PATH)[0]['options']['account_ids']);
        $row = $this->readingRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('account_missing', $row->outcome);
        $this->assertSame(self::ACCOUNT_MISSING_BALANCE, $row->message);
        $after = $this->accountRow('acc-2');
        foreach (['current_balance', 'available_balance', 'balance_updated_at', 'balance_realtime_at'] as $column) {
            $this->assertSame($before->$column, $after->$column, "{$column} is byte-identical");
        }
        $this->assertNull($after->balance_realtime_at, 'no mark is written');
        $this->assertSame([], $bridge->payloadsFor('plaid_accounts'), 'the account is not published');
        $this->assertSame('110.0000', $this->accountJson('acc-1')['current_balance'], "the answer's other account is not applied either");

        $account = $this->accountJson('acc-2');
        $this->assertSame('ended', $account['realtime_balance']['state']);
        $this->assertSame('account_missing', $account['realtime_balance']['outcome']);
        $this->assertSame(self::ACCOUNT_MISSING_BALANCE, $account['realtime_balance']['message']);
        $this->assertSame('cached', $account['balance_source']);

        $last = end($recorder->broadcasts);
        $this->assertSame(PlaidAccountChanged::class, $last['event'], 'the end is pushed');
        $this->assertSame('account_missing', $last['payload']['realtime_balance']['outcome']);
    }

    #[Test]
    public function an_account_that_is_still_a_placeholder_is_refused_not_ready(): void
    {
        $this->setUpBalanceLink();
        // The first download stored the account from a transaction before /accounts/get filled it in.
        DB::table('plaid_accounts')->where('id', $this->accountId('acc-2'))->update(['type' => '']);

        $response = $this->postBalance('acc-2');

        $response->assertStatus(409);
        $this->assertSame('account_not_ready', $response->json('error'));
        $this->assertSame(self::NOT_READY_BALANCE, $response->json('message'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, $this->balanceCalls());
        $this->assertNull($this->readingRow()?->requested_at);
    }

    #[Test]
    public function a_closed_or_soft_deleted_account_is_refused_unavailable(): void
    {
        $this->setUpBalanceLink();
        DB::table('plaid_accounts')->where('id', $this->accountId('acc-1'))->update(['closed_at' => Carbon::now()]);
        DB::table('plaid_accounts')->where('id', $this->accountId('acc-2'))->update(['deleted_at' => Carbon::now()]);

        foreach (['acc-1', 'acc-2'] as $plaidId) {
            $response = $this->postBalance($plaidId);

            $response->assertStatus(409);
            $this->assertSame('account_unavailable', $response->json('error'), $plaidId);
            $this->assertSame(self::UNAVAILABLE_ACCOUNT, $response->json('message'));
        }
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, $this->balanceCalls());
    }

    #[Test]
    public function a_reading_is_allowed_while_the_link_is_still_downloading_its_history(): void
    {
        $this->setUpBalanceLink();
        PlaidItemSyncState::where('plaid_item_id', $this->itemId)->update([
            'status' => PlaidItemSyncState::STATUS_SYNCING_HISTORY, 'update_status' => 'INITIAL_UPDATE_COMPLETE',
        ]);

        $this->readBalance('acc-1', 120.5, 119.5);

        $this->assertSame('realtime', $this->sourceOf('acc-1'));
        $this->assertSame('120.5000', $this->accountJson('acc-1')['current_balance']);
        $this->assertSame(
            PlaidItemSyncState::STATUS_SYNCING_HISTORY,
            PlaidItemSyncState::where('plaid_item_id', $this->itemId)->value('status'),
            'a reading does not change the link'
        );
    }
}
