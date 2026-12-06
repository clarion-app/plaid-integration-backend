<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Events\PlaidAccountChanged;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T046: the live account update (research R12, G20). A broadcast that
 * throws never changes the 202, the stored reading or the job's result, and only
 * the exception class is logged. Laravel's real broadcast pipeline runs; only the
 * transport at its end is a recorder.
 */
class AccountBroadcastTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private const DOWN = 'The broadcaster is down (test).';

    #[Test]
    public function a_broadcast_that_throws_changes_neither_the_202_nor_the_stored_reading(): void
    {
        $this->setUpBalanceLink();
        $recorder = $this->recordBroadcasts(throws: true);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = ['level' => $message->level, 'message' => $message->message, 'context' => $message->context];
        });
        $this->scriptReading('acc-2', 400.5, 599.5);

        $response = $this->postBalance('acc-2');

        $response->assertStatus(202)->assertJsonPath('data.realtime_balance.state', 'in_progress');
        $this->assertGreaterThanOrEqual(1, $recorder->attempts, 'premise: the event reached the throwing transport');
        $this->assertSame('queued', $this->readingRow()->state, 'the claim is stored');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('jobs')->count(), 'and the job is queued');

        $this->travel(5)->seconds();
        $this->runReadingJob();

        $row = $this->readingRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('ok', $row->outcome, 'the job still stores the reading and ends ok');
        $account = $this->accountJson('acc-2');
        $this->assertSame('400.5000', $account['current_balance']);
        $this->assertSame('realtime', $account['balance_source']);

        $this->assertSame([], \Illuminate\Support\Facades\DB::table('failed_jobs')->get()->all(), 'the worker did not fail the job');
        $warnings = array_values(array_filter($logged, fn (array $line) => str_contains($line['message'], 'PlaidAccountChanged')));
        $this->assertNotSame([], $warnings, 'the failure is logged');
        foreach ($warnings as $line) {
            $this->assertSame('warning', $line['level']);
            $this->assertSame(\RuntimeException::class, $line['context']['exception'] ?? null, 'only the exception class is logged');
        }
        $this->assertStringNotContainsString(self::DOWN, json_encode($logged), 'not the exception message');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($logged));
    }

    /**
     * Reconciliation (spec 142 T094; research R5 step 4, API §Broadcasts): a
     * reading whose answer needs the owner changes the LINK's state, so open
     * screens must hear about the link through PlaidItemStatusChanged, as they
     * do when a download or a fetch meets the same answer.
     */
    #[Test]
    public function a_reading_that_leaves_the_link_needing_the_owner_announces_the_link(): void
    {
        $this->setUpBalanceLink();
        $recorder = $this->recordBroadcasts();
        $this->plaid->route(self::BALANCE_PATH, PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'));
        $this->requestReading('acc-2');
        $this->travel(5)->seconds();
        $before = count($recorder->payloadsFor(PlaidItemStatusChanged::class));

        $this->runReadingJob();

        $this->assertSame('link_error', $this->readingRow()->outcome, 'premise: the reading met a link error');
        $this->assertSame('needs_attention', $this->itemJson()['status'], 'premise: the link needs the owner');
        $after = array_slice($recorder->payloadsFor(PlaidItemStatusChanged::class), $before);
        $this->assertNotSame([], $after, 'the link\'s new state is broadcast');
        $last = end($after);
        $this->assertSame($this->itemId, $last['id']);
        $this->assertSame('needs_attention', $last['status']);
        $this->assertSame('ITEM_LOGIN_REQUIRED', $last['attention_reason']);
        foreach ($recorder->broadcasts as $event) {
            if ($event['event'] === PlaidItemStatusChanged::class) {
                $this->assertSame(['private-User.'.$this->user->id], $event['channels']);
            }
        }
    }

    #[Test]
    public function a_reading_that_succeeds_or_fails_without_touching_the_link_does_not_announce_the_link(): void
    {
        $this->setUpBalanceLink();
        $recorder = $this->recordBroadcasts();
        $this->plaid->route(self::BALANCE_PATH, PlaidResponses::error('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'));
        $this->requestReading('acc-2');
        $this->travel(5)->seconds();
        $before = count($recorder->payloadsFor(PlaidItemStatusChanged::class));

        $this->runReadingJob();

        $this->assertSame('failed', $this->readingRow()->outcome, 'premise: a temporary failure');
        $this->assertSame($before, count($recorder->payloadsFor(PlaidItemStatusChanged::class)), 'the link did not change, so it is not announced');
    }

    #[Test]
    public function the_event_goes_to_the_owners_private_channel_only(): void
    {
        $this->setUpBalanceLink();
        $other = $this->makeUser();
        $recorder = $this->recordBroadcasts();

        $this->readBalance('acc-2', 400.5, 599.5);

        $events = $recorder->broadcasts;
        $this->assertNotSame([], $events, 'premise: events were broadcast');
        $names = array_unique(array_column($events, 'event'));
        $this->assertContains(PlaidAccountChanged::class, $names);
        foreach ($events as $event) {
            if ($event['event'] === PlaidAccountChanged::class) {
                $this->assertSame(['private-User.'.$this->user->id], $event['channels']);
                $this->assertArrayHasKey('item_id', $event['payload']);
                $this->assertSame($this->itemId, $event['payload']['item_id']);
            }
        }
        $this->assertStringNotContainsString('private-User.'.$other->id, json_encode($events), "nothing goes to another user's channel");
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($events));
        $this->assertStringNotContainsString('attempt_id', json_encode($events));
        $this->assertStringNotContainsString('baseline', json_encode($events));
    }
}
