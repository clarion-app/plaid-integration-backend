<?php

namespace Tests\Feature\Health;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What an owner sees over the days a link lives, from links made the way
 * users make them (POST /items, then the queued download). Plaid's answers
 * to the health calls are scripted from a field the test changes between
 * steps; everything else is the real endpoints, command and client.
 */
class HealthJourneyTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    private const SERVER_SENTENCE = 'Plaid had a temporary problem when Clarion checked this connection. It will check again later.';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    /** What /item/get answers: an array body, or a Throwable / error array. Null means a healthy answer without an expiry. */
    private mixed $answer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($this->plaid, fn (array $body) => $this->answer ?? $this->healthyItemAnswer($body));
    }

    /** An /item/get answer for the link made with $key. */
    private function itemAnswer(string $key, ?Carbon $expires, ?string $lastSuccess = '2026-12-05T08:00:00Z', ?string $lastFailure = null, array $omit = []): array
    {
        return PlaidResponses::itemGet(
            $expires?->toIso8601ZuluString(),
            $lastSuccess,
            $lastFailure,
            $this->healthInstitutions[$this->accessTokenFor($key)],
            [],
            $omit,
        );
    }

    private function item(string $id): array
    {
        foreach ($this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data') as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        $this->fail("item {$id} is not listed");
    }

    /** POST /link-token (repair) then POST /items/{id}/repaired, as the browser does after Link succeeds. */
    private function repair(string $id)
    {
        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate());
        $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair'])->assertOk();

        return $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
    }

    private function itemCallsSince(Carbon $from, string $key): int
    {
        return count(array_filter($this->callTimes('/item/get', $key), fn (Carbon $t) => $t->greaterThanOrEqualTo($from)));
    }

    /** The last broadcast payload for the item, as the browser merges it. */
    private function lastBroadcast(RecordingBroadcaster $broadcasts, string $id): array
    {
        $payloads = array_values(array_filter($broadcasts->payloadsFor(PlaidItemStatusChanged::class), fn (array $p) => $p['id'] === $id));
        $this->assertNotSame([], $payloads, 'premise: the item was broadcast');

        return end($payloads);
    }

    #[Test]
    public function predating_link_gains_its_expiry_bank_times_and_institution_without_a_relink(): void
    {
        $withId = $this->linkPollable($this->owner, $this->plaid, 'pre', 'ins_pre');
        $withoutId = $this->linkPollable($this->owner, $this->plaid, 'old', 'ins_old');
        $this->predateHealth($withId);
        $this->predateHealth($withoutId, true);
        $expires = Carbon::now()->addDays(40);
        $this->answer = $this->itemAnswer('pre', $expires, '2026-12-04T08:00:00Z', '2026-12-05T01:00:00Z');
        $relinkCalls = count($this->plaid->bodiesFor('/item/public_token/exchange'));
        $tokenCalls = count($this->plaid->bodiesFor('/link/token/create'));

        foreach ([$withId, $withoutId] as $id) {
            $this->assertNull($this->item($id)['institution'], 'premise: nothing is known about the institution before the first run');
        }

        $this->assertSame(0, $this->runHealthCheck());

        foreach ([$withId, $withoutId] as $id) {
            $institution = $this->item($id)['institution'];
            $this->assertSame('First Platypus Bank', $institution['name']);
            $this->assertSame('https://www.platypus.example', $institution['website']);
            $this->assertFalse($institution['oauth']);
            $this->assertSame('healthy', $institution['health']);
            $this->assertNotNull($institution['health_checked_at']);
            $this->assertFalse($institution['problem_reported']);
        }
        foreach ([$withId, $withoutId] as $id) {
            $row = $this->itemRow($id);
            $this->assertSame($expires->toDateString(), $row->consent_expires_at?->toDateString());
            $this->assertSame('2026-12-04 08:00:00', $row->bank_last_success_at?->toDateTimeString());
            $this->assertSame('2026-12-05 01:00:00', $row->bank_last_failure_at?->toDateTimeString());
            $this->assertNotNull($row->health_checked_at);
            $health = $this->item($id)['connection_health'];
            $this->assertSame('ok', $health['consent_state']);
            $this->assertNotNull($health['checked_at']);
        }
        $this->assertSame('ins_pre', $this->itemRow($withId)->institution_id);
        $this->assertNotNull($this->itemRow($withoutId)->institution_id, 'the missing institution id is filled from /item/get');
        $this->assertSame($relinkCalls, count($this->plaid->bodiesFor('/item/public_token/exchange')), 'no re-link');
        $this->assertSame($tokenCalls, count($this->plaid->bodiesFor('/link/token/create')), 'no link token');
    }

    #[Test]
    public function expiring_link_repaired_shows_the_warning_then_awaits_the_check_then_clears_it(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'exp', 'ins_exp');
        $this->predateHealth($id);
        $this->answer = $this->itemAnswer('exp', Carbon::now()->addDays(5));
        $this->assertSame(0, $this->runHealthCheck());

        $before = $this->item($id);
        $this->assertSame('active', $before['status']);
        $this->assertSame('expiring_soon', $before['connection_health']['consent_state']);
        $this->assertTrue($before['connection_health']['consent_warning']);

        $this->travelTo(Carbon::now()->addMinutes(10));
        $broadcasts = $this->recordBroadcasts();
        DB::table('jobs')->delete();
        $repairedAt = Carbon::now();
        $response = $this->repair($id);

        $this->assertSame('awaiting_check', $response->json('data.connection_health.consent_state'));
        $this->assertFalse($response->json('data.connection_health.consent_warning'));
        $this->assertSame('active', $response->json('data.status'), 'a renewal never changes the status');
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('status'));
        $this->assertSame(1, DB::table('jobs')->count(), 'a download was requested');
        $this->assertSame($repairedAt->toDateTimeString(), $this->itemRow($id)->repaired_at?->toDateTimeString());
        $this->assertSame('awaiting_check', $this->item($id)['connection_health']['consent_state']);

        $this->answer = $this->itemAnswer('exp', Carbon::now()->addDays(92));
        $this->travelTo($repairedAt->copy()->addMinutes(2));
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(1, $this->itemCallsSince($repairedAt, 'exp'), 'one /item/get for the recheck');
        $after = $this->item($id)['connection_health'];
        $this->assertSame('ok', $after['consent_state']);
        $this->assertFalse($after['consent_warning']);
        $this->assertSame($after, $this->lastBroadcast($broadcasts, $id)['connection_health'], 'the broadcast says the same');
    }

    #[Test]
    public function expiring_link_repaired_but_still_reported_with_the_old_date_gets_its_warning_back_after_the_recheck(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'same', 'ins_same');
        $this->predateHealth($id);
        $this->answer = $this->itemAnswer('same', Carbon::now()->addDays(5));
        $this->assertSame(0, $this->runHealthCheck());
        $storedExpiry = $this->itemRow($id)->consent_expires_at->toDateTimeString();

        $this->travelTo(Carbon::now()->addMinutes(10));
        $repairedAt = Carbon::now();
        $this->repair($id);
        $this->assertSame('awaiting_check', $this->item($id)['connection_health']['consent_state']);

        $broadcasts = $this->recordBroadcasts();
        $this->travelTo($repairedAt->copy()->addMinutes(2));
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame($storedExpiry, $this->itemRow($id)->consent_expires_at->toDateTimeString(), 'premise: Plaid sent the same date');
        $this->assertTrue($this->itemRow($id)->health_checked_at->greaterThan($this->itemRow($id)->repaired_at), 'the recheck still moved the check time past the repair');
        $health = $this->item($id)['connection_health'];
        $this->assertSame('expiring_soon', $health['consent_state']);
        $this->assertTrue($health['consent_warning'], 'the warning is truthful again');
        $this->assertSame($health, $this->lastBroadcast($broadcasts, $id)['connection_health']);
    }

    #[Test]
    public function expiring_link_repaired_whose_expiry_is_now_absent_shows_no_expiry(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'none', 'ins_none');
        $this->predateHealth($id);
        $this->answer = $this->itemAnswer('none', Carbon::now()->addDays(5));
        $this->assertSame(0, $this->runHealthCheck());
        $this->travelTo(Carbon::now()->addMinutes(10));
        $repairedAt = Carbon::now();
        $this->repair($id);

        $this->answer = $this->itemAnswer('none', null);
        $this->travelTo($repairedAt->copy()->addMinutes(2));
        $this->assertSame(0, $this->runHealthCheck());

        $health = $this->item($id)['connection_health'];
        $this->assertNull($health['consent_expires_at']);
        $this->assertNull($health['consent_state']);
        $this->assertFalse($health['consent_warning']);
    }

    #[Test]
    public function expired_link_repaired_recheck_fails_awaits_for_thirteen_hours_then_shows_expired_again_and_recovers(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'dead', 'ins_dead');
        $this->predateHealth($id);
        $this->answer = $this->itemAnswer('dead', Carbon::now()->subDay());
        $this->assertSame(0, $this->runHealthCheck());
        $overlay = $this->item($id);
        $this->assertSame('consent_expired', $overlay['attention_reason'], 'premise: the expired overlay');

        $this->travelTo(Carbon::now()->addMinutes(10));
        $repairedAt = Carbon::now();
        $this->repair($id);
        $this->answer = PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500);

        $this->travelTo($repairedAt->copy()->addMinutes(2));
        $this->assertSame(0, $this->runHealthCheck());
        $item = $this->item($id);
        $this->assertSame('awaiting_check', $item['connection_health']['consent_state']);
        $this->assertSame(self::SERVER_SENTENCE, $item['connection_health']['problem']);
        $this->assertSame('active', $item['status'], 'the overlay is lifted while awaiting the check');

        $this->travelTo($repairedAt->copy()->addHours(12)->addMinutes(59));
        $this->assertSame(0, $this->runHealthCheck());
        $item = $this->item($id);
        $this->assertSame('awaiting_check', $item['connection_health']['consent_state']);
        $this->assertSame(self::SERVER_SENTENCE, $item['connection_health']['problem']);

        $this->travelTo($repairedAt->copy()->addHours(13));
        $this->assertSame(0, $this->runHealthCheck());
        $item = $this->item($id);
        $this->assertSame('needs_attention', $item['status']);
        $this->assertSame('consent_expired', $item['attention_reason']);
        $this->assertSame(ErrorCatalog::CONSENT_EXPIRED_MESSAGE, $item['message']);
        $this->assertSame(self::SERVER_SENTENCE, $item['connection_health']['problem'], 'the problem is still shown');

        $this->answer = $this->itemAnswer('dead', Carbon::now()->addDays(90));
        $this->travelTo($repairedAt->copy()->addHours(26));
        $this->assertSame(0, $this->runHealthCheck());
        $item = $this->item($id);
        $this->assertSame('active', $item['status']);
        $this->assertSame('ok', $item['connection_health']['consent_state']);
        $this->assertFalse($item['connection_health']['consent_warning']);
        $this->assertNull($item['connection_health']['problem']);
    }

    #[Test]
    public function link_becomes_stale_when_plaid_stops_updating_and_clears_after_a_fresh_success_while_downloads_continue(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'bank', 'ins_bank');
        $mask = $this->maskFor('bank');
        $page = 0;
        $this->plaid->routeAlways('/transactions/sync', function () use (&$page) {
            return PlaidResponses::syncPage(nextCursor: 'cursor-bank-'.(++$page), updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
        });
        $this->plaid->routeAlways('/accounts/get', fn (RequestInterface $r) => PlaidResponses::accountsGet([PlaidResponses::account('acc-bank', mask: $mask)]));
        $this->predateHealth($id);
        $reported = Carbon::now()->subHour();
        $this->answer = $this->itemAnswer('bank', null, $reported->toIso8601ZuluString());
        $this->assertSame(0, $this->runHealthCheck());

        $health = $this->item($id)['connection_health'];
        $this->assertFalse($health['stale'], 'a bank update an hour old is current');
        $this->assertFalse($health['bank_latest_failed']);

        $start = Carbon::now();
        $lastDownload = Carbon::parse($this->item($id)['last_success_at']);
        for ($hour = 1; $hour <= 50; $hour++) {
            $this->travelTo($start->copy()->addHours($hour));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if (DB::table('jobs')->count() > 0) {
                $this->workQueueOnce();
            }
            $this->assertSame(0, $this->runHealthCheck());
            if ($hour === 40) {
                $this->assertFalse($this->item($id)['connection_health']['stale'], 'not yet 48 hours since the bank update');
            }
        }
        $this->assertNoFailedJobs();

        $item = $this->item($id);
        $this->assertSame($reported->toDateTimeString(), $this->itemRow($id)->bank_last_success_at->toDateTimeString(), 'premise: Plaid kept reporting the same success time');
        $this->assertTrue($item['connection_health']['stale'], 'more than 48 hours without a bank update');
        $this->assertFalse($item['connection_health']['bank_latest_failed']);
        $this->assertSame('active', $item['status'], 'staleness does not touch the status');
        $this->assertGreaterThan($lastDownload->getTimestamp(), Carbon::parse($item['last_success_at'])->getTimestamp(), 'downloads continued');

        $this->answer = $this->itemAnswer('bank', null, Carbon::now()->subMinutes(5)->toIso8601ZuluString());
        $this->travelTo(Carbon::now()->addHours(13));
        $this->assertSame(0, $this->runHealthCheck());

        $after = $this->item($id);
        $this->assertFalse($after['connection_health']['stale'], 'a fresh success clears the mark');
        $this->assertSame('active', $after['status']);
    }

    #[Test]
    public function predating_link_without_institution_joins_duplicate_detection_once_the_first_check_fills_its_id(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'dup', 'ins_dup');
        $this->predateHealth($id, true);
        $this->assertNull($this->itemRow($id)->institution_id, 'premise');
        $mask = $this->maskFor('dup');
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $body = $this->linkRequestBody('ins_dup', 'Fixture Bank dup', [
            ['id' => 'acc-new', 'mask' => $mask, 'type' => 'depository', 'subtype' => 'checking'],
        ], 'public-sandbox-again');

        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame('ins_dup', $this->itemRow($id)->institution_id, 'the first check fills the institution id');

        $before = count($this->plaid->bodiesFor('/item/remove'));
        $this->postItem($this->owner, $this->plaid, $body, 'item-again', $this->accessTokenFor('again'))
            ->assertStatus(409)
            ->assertExactJson(['error' => 'already_linked', 'item_id' => $id]);
        $this->assertSame($before + 1, count($this->plaid->bodiesFor('/item/remove')), 'the new Item was removed at Plaid');
        $this->assertContains('/item/remove', $this->plaid->paths());
    }

    #[Test]
    public function expired_link_keeps_downloading_while_it_shows_the_expired_overlay(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'keep', 'ins_keep');
        $mask = $this->maskFor('keep');
        $page = 0;
        $this->plaid->routeAlways('/transactions/sync', function () use (&$page) {
            return PlaidResponses::syncPage(nextCursor: 'cursor-keep-'.(++$page), updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
        });
        $this->plaid->routeAlways('/accounts/get', fn (RequestInterface $r) => PlaidResponses::accountsGet([PlaidResponses::account('acc-keep', mask: $mask)]));
        $this->predateHealth($id);
        $this->answer = $this->itemAnswer('keep', Carbon::now()->addHours(5));
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame('expiring_soon', $this->item($id)['connection_health']['consent_state'], 'premise');

        $start = Carbon::now();
        for ($hour = 1; $hour <= 8; $hour++) {
            $this->travelTo($start->copy()->addHours($hour));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if (DB::table('jobs')->count() > 0) {
                $this->workQueueOnce();
            }
        }
        $this->assertNoFailedJobs();

        $item = $this->item($id);
        $this->assertSame('needs_attention', $item['status']);
        $this->assertSame('consent_expired', $item['attention_reason']);
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('status'));
        $this->assertGreaterThan(Carbon::parse($start)->addHours(6)->getTimestamp(), Carbon::parse($item['last_success_at'])->getTimestamp(), 'downloads kept succeeding after the expiry');
    }

    #[Test]
    public function an_institution_outage_prefixes_a_failed_download_and_keeps_the_original_sentence(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'outage', 'ins_outage');
        $this->predateHealth($id);
        $this->plaid->routeAlways('/institutions/get_by_id', fn (RequestInterface $r) => PlaidResponses::institution('ins_outage', 'Outage Bank', transactionsStatus: 'DEGRADED'));
        $this->assertSame(0, $this->runHealthCheck());

        $before = $this->item($id);
        $this->assertSame('degraded', $before['institution']['health']);
        $this->assertTrue($before['institution']['problem_reported']);
        $this->assertSame('active', $before['status']);
        $this->assertNull($before['message'], 'an outage alone changes neither the status nor the message');

        // A real transient failure of the download, produced by the real client against the stand-in.
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']);
        $server->bind($this->app);
        $this->requestSync($id);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $stored = (string) DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('last_error_message');
        $this->assertNotSame('', $stored, 'premise: the download failed and stored its sentence');
        $after = $this->item($id);
        $this->assertSame('failed', $after['status']);
        $this->assertSame('Plaid reports that Outage Bank is having problems right now. '.$stored, $after['message']);
        $this->assertStringNotContainsString('Plaid reports that', $stored, 'the prefix is never stored');
        $this->assertTrue($after['institution']['problem_reported']);
    }

    #[Test]
    public function partial_answer_keeps_stored_values_and_a_failed_check_keeps_them_and_sets_the_problem(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'part', 'ins_part');
        $this->predateHealth($id);
        $expires = Carbon::now()->addDays(30);
        $this->answer = $this->itemAnswer('part', $expires, '2026-12-04T08:00:00Z', '2026-12-05T01:00:00Z');
        $this->assertSame(0, $this->runHealthCheck());
        $stored = $this->itemRow($id);
        $expiry = $stored->consent_expires_at->toDateTimeString();
        $success = $stored->bank_last_success_at->toDateTimeString();

        $this->answer = $this->itemAnswer('part', null, null, null, ['item.consent_expiration_time', 'status']);
        $this->travelTo(Carbon::now()->addHours(13));
        $this->assertSame(0, $this->runHealthCheck());
        $row = $this->itemRow($id);
        $this->assertSame($expiry, $row->consent_expires_at?->toDateTimeString(), 'an absent expiry keeps the stored one');
        $this->assertSame($success, $row->bank_last_success_at?->toDateTimeString());
        $this->assertNull($row->health_problem);
        $this->assertSame('ok', $this->item($id)['connection_health']['consent_state']);

        $this->answer = PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500);
        $this->travelTo(Carbon::now()->addHours(13));
        $this->assertSame(0, $this->runHealthCheck());
        $row = $this->itemRow($id);
        $this->assertSame($expiry, $row->consent_expires_at?->toDateTimeString());
        $this->assertSame($success, $row->bank_last_success_at?->toDateTimeString());
        $this->assertSame(self::SERVER_SENTENCE, $this->item($id)['connection_health']['problem']);
        $this->assertSame($expiry, Carbon::parse($this->item($id)['connection_health']['consent_expires_at'])->toDateTimeString());
    }

    #[Test]
    public function a_check_asked_before_a_repair_and_answered_after_it_does_not_confirm_the_repair(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'mid', 'ins_mid');
        $this->predateHealth($id);
        $oldExpiry = Carbon::now()->addDays(5);
        $this->answer = $this->itemAnswer('mid', $oldExpiry);
        $this->assertSame(0, $this->runHealthCheck());

        $this->travelTo(Carbon::now()->addHours(12)->addMinute());
        $repairedAt = null;
        // The scheduled check is asked; while Plaid answers, the owner repairs.
        $this->plaid->route('/item/get', function () use ($id, $oldExpiry, &$repairedAt) {
            $this->travelTo(Carbon::now()->addSecond());
            $repairedAt = Carbon::now();
            $this->repair($id);
            $this->travelTo(Carbon::now()->addSeconds(2));

            return $this->itemAnswer('mid', $oldExpiry);
        });
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertNotNull($repairedAt, 'premise: the repair happened during the call');
        $this->assertSame('awaiting_check', $this->item($id)['connection_health']['consent_state'], 'an answer asked for before the repair says nothing about it');
        $this->assertFalse($this->item($id)['connection_health']['consent_warning']);

        $this->answer = $this->itemAnswer('mid', Carbon::now()->addDays(92));
        $this->travelTo($repairedAt->copy()->addMinutes(2));
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(1, $this->itemCallsSince($repairedAt->copy()->addMinutes(2), 'mid'), 'the recheck the repair scheduled ran');
        $this->assertSame('ok', $this->item($id)['connection_health']['consent_state']);
    }

    #[Test]
    public function a_check_answered_in_the_same_second_just_before_a_repair_does_not_confirm_the_repair(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'sec', 'ins_sec');
        $this->predateHealth($id);
        $oldExpiry = Carbon::now()->addDays(5);
        $this->answer = $this->itemAnswer('sec', $oldExpiry);
        $this->assertSame(0, $this->runHealthCheck());

        $this->travelTo(Carbon::now()->addHours(12)->addMinute());
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(Carbon::now()->toDateTimeString(), $this->itemRow($id)->health_checked_at->toDateTimeString(), 'premise: the scheduled check ran this second');

        $repairedAt = Carbon::now();
        $response = $this->repair($id);

        $this->assertSame('awaiting_check', $response->json('data.connection_health.consent_state'), 'the check came before the repair, in the same second');
        $this->assertSame('awaiting_check', $this->item($id)['connection_health']['consent_state']);

        $this->answer = $this->itemAnswer('sec', Carbon::now()->addDays(92));
        $this->travelTo($repairedAt->copy()->addMinutes(2));
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame('ok', $this->item($id)['connection_health']['consent_state']);
    }

    #[Test]
    public function a_check_asked_in_the_same_second_just_after_a_repair_never_leaves_the_repair_awaiting_past_its_recheck(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'aft', 'ins_aft');
        $this->predateHealth($id);
        // The repair did not renew: Plaid keeps reporting the old date.
        $this->answer = $this->itemAnswer('aft', Carbon::now()->addDays(5));
        $firstCheck = Carbon::now();
        $this->assertSame(0, $this->runHealthCheck());

        // The scheduled check falls due in the very second of the repair.
        $this->travelTo($firstCheck->copy()->addHours(12));
        $repairedAt = Carbon::now();
        $this->repair($id);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(1, $this->itemCallsSince($repairedAt, 'aft'), 'premise: the scheduled check ran in the repair\'s second');

        $this->travelTo($repairedAt->copy()->addMinutes(2));
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(1, $this->itemCallsSince($repairedAt->copy()->addMinutes(2), 'aft'), 'the repair\'s recheck still ran');
        $health = $this->item($id)['connection_health'];
        $this->assertSame('expiring_soon', $health['consent_state'], 'the truthful warning is back after the recheck, not hidden for 13 h');
        $this->assertTrue($health['consent_warning']);
    }

    #[Test]
    public function an_answer_asked_for_earlier_never_overwrites_a_newer_one_stored_while_it_was_in_flight(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'old', 'ins_old');
        $this->predateHealth($id);
        $oldExpiry = Carbon::now()->addDays(5);
        $this->answer = $this->itemAnswer('old', $oldExpiry);
        $this->assertSame(0, $this->runHealthCheck());

        $this->travelTo(Carbon::now()->addHours(12)->addMinute());
        $newExpiry = Carbon::now()->addDays(92);
        // A slow scheduled check; meanwhile the owner repairs and a second run
        // makes the post-repair recheck, which Plaid answers with the new date.
        $this->plaid->route('/item/get', function () use ($id, $oldExpiry, $newExpiry) {
            $this->travelTo(Carbon::now()->addSecond());
            $repairedAt = Carbon::now();
            $this->repair($id);
            $this->answer = $this->itemAnswer('old', $newExpiry);
            $this->travelTo($repairedAt->copy()->addMinutes(2));
            Artisan::call('plaid:check-health');
            $this->assertSame($newExpiry->toDateTimeString(), $this->itemRow($id)->consent_expires_at?->toDateTimeString(), 'premise: the recheck stored the new date');

            return $this->itemAnswer('old', $oldExpiry);
        });
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame($newExpiry->toDateTimeString(), $this->itemRow($id)->consent_expires_at?->toDateTimeString(), 'the late, older answer is not stored over the newer one');
        $this->assertSame('ok', $this->item($id)['connection_health']['consent_state']);
    }
}
