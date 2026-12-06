<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidLiabilitiesChanged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The live update after a liability check (G26, R12, FR-008): Laravel's real
 * broadcast pipeline runs from the real `plaid:check-liabilities`; only the
 * transport at its end is a recorder (or one that throws). A broadcast that
 * fails never changes what the command stored or returned, nor what a consent
 * completion answered.
 */
class LiabilityBroadcastTest extends TestCase
{
    use ChecksLiabilities;

    private const EVENT = PlaidLiabilitiesChanged::class;
    private const DOWN = 'The broadcaster is down (test).';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkWithLiabilityAccounts($this->owner, $this->plaid);
        $this->grantByHealthCheck($this->plaid);
    }

    private function answerOk(): void
    {
        $this->answerLiabilities($this->plaid, PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-card')],
            student: [PlaidResponses::studentLiability('acc-student')],
            mortgage: [PlaidResponses::mortgageLiability('acc-mortgage')],
        ));
    }

    /** @return list<array{channels: list<string>, event: string, payload: array}> the liability events only */
    private function liabilityEvents(RecordingBroadcaster $recorder): array
    {
        return array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === self::EVENT));
    }

    private function assertOneAnnouncement(RecordingBroadcaster $recorder, string $why): void
    {
        $events = $this->liabilityEvents($recorder);
        $this->assertCount(1, $events, $why);
        $this->assertSame(['private-User.'.$this->owner->id], $events[0]['channels'], 'on the owner\'s private channel only');
        $this->assertSame(['item_id' => $this->itemId], $events[0]['payload'], 'the payload is exactly {item_id}');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($recorder->broadcasts));
        $this->assertStringNotContainsString('Fixture Direct Loan', json_encode($recorder->broadcasts), 'no liability value rides in the push');
    }

    #[Test]
    public function a_stored_answer_is_announced_once_on_the_owners_channel_with_only_the_link_id(): void
    {
        $this->answerOk();
        $recorder = $this->recordBroadcasts();

        $this->runLiabilityCheck();

        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'premise: the command asked');
        $this->assertSame(3, DB::table('plaid_liabilities')->count(), 'premise: the detail was stored');
        $this->assertOneAnnouncement($recorder, 'one announcement after the record commits');
        $other = $this->makeUser();
        $this->assertStringNotContainsString('private-User.'.$other->id, json_encode($recorder->broadcasts));
    }

    #[Test]
    public function a_failed_check_is_announced_too_so_an_open_screen_shows_the_sentence(): void
    {
        $this->plaid->routeAlways(self::LIABILITIES_PATH, fn () => PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $recorder = $this->recordBroadcasts();

        $this->runLiabilityCheck();

        $this->assertSame('failed', DB::table('plaid_liability_checks')->where('plaid_item_id', $this->itemId)->value('outcome'), 'premise: the check failed');
        $this->assertOneAnnouncement($recorder, 'a failure is a record commit too');
    }

    #[Test]
    public function a_check_that_finds_the_link_removed_meanwhile_is_stopped_and_still_announced(): void
    {
        $this->plaid->routeAlways(self::LIABILITIES_PATH, function () {
            // The removal commits while Plaid is answering.
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update(['status' => 'removing']);

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-card')]);
        });
        $recorder = $this->recordBroadcasts();

        $this->runLiabilityCheck();

        $this->assertSame('stopped', DB::table('plaid_liability_checks')->where('plaid_item_id', $this->itemId)->value('outcome'), 'premise: the record was stopped');
        $this->assertSame(0, DB::table('plaid_liabilities')->count(), 'premise: nothing was stored');
        $this->assertOneAnnouncement($recorder, 'a stopped record is a record commit too');
    }

    #[Test]
    public function a_stale_record_sends_nothing(): void
    {
        $this->plaid->routeAlways(self::LIABILITIES_PATH, function () {
            // Another claim took over while this request was in flight: this attempt is stale.
            DB::table('plaid_liability_checks')->where('plaid_item_id', $this->itemId)->update(['attempt_id' => (string) Str::uuid()]);

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-card')]);
        });
        $recorder = $this->recordBroadcasts();

        $this->runLiabilityCheck();

        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'premise: the request was made');
        $this->assertSame(0, DB::table('plaid_liabilities')->count(), 'premise: the stale answer wrote nothing');
        $this->assertSame([], $this->liabilityEvents($recorder), 'a stale record announces nothing');
    }

    #[Test]
    public function a_broadcast_that_throws_changes_nothing_the_command_stored_or_returned_nor_the_consent_completion_and_only_the_exception_class_is_logged(): void
    {
        $this->answerOk();
        $other = $this->linkCardLink($this->owner, $this->plaid, 'again');
        $this->recordConsent([$other], 'transactions');
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $recorder = $this->recordBroadcasts(throws: true);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = ['level' => $message->level, 'message' => $message->message, 'context' => $message->context];
        });

        $this->runLiabilityCheck(); // asserts the exit code is 0

        $this->assertGreaterThanOrEqual(1, $recorder->attempts, 'premise: the event reached the throwing transport');
        $this->assertSame(3, DB::table('plaid_liabilities')->where('plaid_item_id', $this->itemId)->count(), 'the detail is stored');
        $check = DB::table('plaid_liability_checks')->where('plaid_item_id', $this->itemId)->first();
        $this->assertNotNull($check, 'the check row is written');
        $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome]);
        $this->assertNotNull($check->received_at);
        $this->assertSame('current', $this->listedItem($this->owner, $this->itemId)['liabilities']['state'], 'and it reads as current');

        // The consent completion, with the same broken broadcaster.
        $attemptsBefore = $recorder->attempts;
        $response = $this->completeConsent($this->owner, $other);
        $response->assertOk();
        $this->assertSame('granted', $response->json('consent.outcome'), 'the completion still answers granted');
        $this->assertSame(['liabilities', 'transactions'], $response->json('data.consented_products'), 'with the stored record');
        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $other)->value('consented_products'), 'the record is stored');
        $this->assertGreaterThan($attemptsBefore, $recorder->attempts, 'premise: the completion\'s own broadcast reached the throwing transport too');

        $warnings = array_values(array_filter($logged, fn (array $line) => $line['level'] === 'warning' && array_key_exists('exception', $line['context'])));
        $this->assertNotSame([], $warnings, 'the failure is logged');
        $liability = array_values(array_filter($warnings, fn (array $line) => stripos($line['message'], 'liabilit') !== false));
        $this->assertNotSame([], $liability, 'the liability broadcast\'s failure is logged');
        foreach ($warnings as $line) {
            $this->assertSame(\RuntimeException::class, $line['context']['exception'], 'only the exception class is logged');
        }
        $this->assertStringNotContainsString(self::DOWN, json_encode($logged), 'not the exception message');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($logged));

        // And nothing is owed again: a later run inside the hour asks nothing more of the first link.
        $asked = count($this->liabilityRequests($this->plaid));
        $this->travel(10)->minutes();
        $this->runLiabilityCheck();
        $this->assertSame(
            1,
            count(array_filter($this->liabilityRequestTokens($this->plaid), fn (string $token) => $token === self::SENTINEL_ACCESS_TOKEN)),
            'the first link was asked once',
        );
        $this->assertGreaterThanOrEqual($asked, count($this->liabilityRequests($this->plaid)));
    }
}
