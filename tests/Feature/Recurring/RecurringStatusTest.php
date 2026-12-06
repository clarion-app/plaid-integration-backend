<?php

namespace Tests\Feature\Recurring;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Feature\Concerns\SeedsLogoRows;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecurringCases;
use Tests\TestCase;

/**
 * What the screen says per link, and that the stored streams are served
 * whatever Plaid or the link is doing (spec 143 G20, FR-006/007, US1
 * scenarios 4 and 6), through GET /recurring. The `unavailable`, `not_ready`,
 * `failed` and `paused`-after-an-error states are pinned by the tests at the
 * end (spec 143 T072), each answer produced by the real Guzzle client against
 * the local Plaid stand-in.
 */
class RecurringStatusTest extends TestCase
{
    use ChecksRecurring, SeedsLogoRows;

    private const T0 = '2026-12-05 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
    }

    /** @return array<string, array> the links of GET /recurring keyed by item id */
    private function linksOf(\ClarionApp\Backend\Models\User $user): array
    {
        $links = [];
        foreach ($this->recurringList($user)->assertOk()->json('links') as $link) {
            $this->assertSame(self::LINK_KEYS, array_keys($link), 'exactly the keys of API\'s RecurringLink');
            $links[$link['item_id']] = $link;
        }

        return $links;
    }

    #[Test]
    public function links_are_listed_once_each_in_creation_order_with_their_own_state_and_sentence(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);

        $waiting = $this->linkForRecurring($owner, $plaid, 'waiting', historyComplete: false);
        $this->travel(1)->minutes();
        $current = $this->linkForRecurring($owner, $plaid, 'current');
        $this->travel(1)->minutes();
        $attention = $this->linkForRecurring($owner, $plaid, 'attention');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $attention)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $this->answerStreams($plaid, [], [PlaidResponses::stream(['stream_id' => 'STATUS-CURRENT', 'account_id' => 'acc-current'])]);

        $this->runRecurringCheck();

        $this->assertSame([$this->accessTokenFor('current')], $this->streamRequestTokens($plaid), 'premise: only the current link was asked');
        $body = $this->recurringList($owner)->assertOk()->json();
        $this->assertSame([$waiting, $current, $attention], array_column($body['links'], 'item_id'), 'one entry per link, ordered by creation');

        $links = $this->linksOf($owner);
        $this->assertSame(['waiting', self::NOT_YET_SENTENCE, null], [$links[$waiting]['state'], $links[$waiting]['message'], $links[$waiting]['received_at']]);
        $this->assertSame(['current', null, Carbon::now()->toIso8601ZuluString()], [$links[$current]['state'], $links[$current]['message'], $links[$current]['received_at']]);
        $this->assertSame(['paused', self::PAUSED_LINK_SENTENCE, null], [$links[$attention]['state'], $links[$attention]['message'], $links[$attention]['received_at']]);
        foreach ($links as $link) {
            $this->assertNull($link['reason']);
            $this->assertNull($link['next_check_at']);
        }
        $this->assertSame('Fixture Bank current', $links[$current]['institution_name']);
    }

    #[Test]
    public function keys_missing_and_keys_changed_pause_the_link_with_the_keys_sentence(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $this->answerStreams($plaid);

        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $deleted = $this->linkForRecurring($deleter, $plaid, 'deleted');
        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();

        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $changed = $this->linkForRecurring($changer, $plaid, 'changed');
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();

        $this->runRecurringCheck();

        $this->assertSame([], $this->streamRequests($plaid), 'premise: neither link was asked');
        $missing = $this->linksOf($deleter);
        $this->assertArrayHasKey($deleted, $missing, 'the link is listed without keys');
        $this->assertSame(['paused', self::PAUSED_KEYS_SENTENCE], [$missing[$deleted]['state'], $missing[$deleted]['message']], 'keys missing');
        $differ = $this->linksOf($changer);
        $this->assertArrayHasKey($changed, $differ, 'the link is listed');
        $this->assertSame(['paused', self::PAUSED_KEYS_SENTENCE], [$differ[$changed]['state'], $differ[$changed]['message']], 'keys changed');
    }

    #[Test]
    public function a_request_in_progress_reads_checking_and_keeps_the_previous_sentence(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkForRecurring($owner, $plaid, 'busy');

        $seen = null;
        $plaid->route(
            self::STREAMS_PATH,
            PlaidResponses::error('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'),
            function () use ($owner, $itemId, &$seen) {
                $seen = $this->linksOf($owner)[$itemId] ?? null;

                return PlaidResponses::recurringGet([], [PlaidResponses::stream(['stream_id' => 'STATUS-BUSY', 'account_id' => 'acc-busy'])]);
            },
        );

        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($plaid), 'premise: the first request was made and failed');
        $this->assertSame(self::INSTITUTION_DOWN_SENTENCE, $this->linksOf($owner)[$itemId]['message'] ?? null, 'premise: the failed answer left its sentence');

        $this->travel(61)->minutes();
        $this->runRecurringCheck();

        $this->assertCount(2, $this->streamRequests($plaid), 'the second request was made after the hour');
        $this->assertNotNull($seen, 'the screen was read while Plaid was answering');
        $this->assertSame('checking', $seen['state']);
        $this->assertSame(self::INSTITUTION_DOWN_SENTENCE, $seen['message'], 'the previous sentence stays while a request runs');
        $this->assertNull($seen['received_at']);

        $after = $this->linksOf($owner)[$itemId] ?? [];
        $this->assertSame(['current', null], [$after['state'] ?? null, array_key_exists('message', $after) ? $after['message'] : 'missing'], 'the answer replaced the sentence');
    }

    /**
     * Spec 143 reconciliation: the screen and the claim share one in-progress
     * bound (contracts/recurring-checks.md §Claim step 5: busy while
     * now < requested_at + timeout + connect + 60 s), so from the bound's
     * second on the screen no longer says "checking" for a request the claim
     * already treats as dead.
     */
    #[Test]
    public function the_screen_stops_saying_checking_at_the_same_second_the_claim_stops_treating_the_request_as_in_progress(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkForRecurring($owner, $plaid, 'bound');

        $plaid->route(self::STREAMS_PATH, PlaidResponses::error('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'));
        $this->runRecurringCheck();
        $this->assertSame('failed', $this->linksOf($owner)[$itemId]['state'] ?? null, 'premise: the first request failed');

        $bound = (int) config('plaid-integration.recurring_http_timeout_seconds')
            + (int) config('plaid-integration.recurring_http_connect_timeout_seconds') + 60;
        $states = [];
        $plaid->route(self::STREAMS_PATH, function () use ($owner, $itemId, $bound, &$states) {
            $claimedAt = DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->value('requested_at');
            $this->travelTo(\Illuminate\Support\Carbon::parse($claimedAt)->addSeconds($bound - 1));
            $states['last second inside the bound'] = $this->linksOf($owner)[$itemId]['state'] ?? null;
            $this->travelTo(\Illuminate\Support\Carbon::parse($claimedAt)->addSeconds($bound));
            $states['the bound itself'] = $this->linksOf($owner)[$itemId]['state'] ?? null;

            return PlaidResponses::recurringGet([], []);
        });

        $this->travel(61)->minutes();
        $this->runRecurringCheck();

        $this->assertCount(2, $this->streamRequests($plaid), 'premise: the second request was made');
        $this->assertSame(['last second inside the bound' => 'checking', 'the bound itself' => 'failed'], $states);
    }

    #[Test]
    public function stored_streams_and_transactions_are_served_while_plaid_is_unreachable_and_for_failed_and_attention_links(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkTwoAccounts($owner, $plaid, [
            PlaidResponses::transaction('st-1', 'acc-1', date: '2026-11-01', name: 'STORED ONE'),
            PlaidResponses::transaction('st-2', 'acc-1', date: '2026-11-02', name: 'STORED TWO'),
        ]);
        $this->answerStreams($plaid, [], [PlaidResponses::stream(['stream_id' => 'STATUS-STORED', 'description' => 'STORED BILL', 'transaction_ids' => ['st-1', 'st-2']])]);
        $this->runRecurringCheck();
        $streamId = $this->streamUuid($owner, 'STATUS-STORED');
        $this->assertSame('STORED BILL', $this->recurringList($owner)->assertOk()->json('data.0.description'), 'premise: the stream is stored');

        PlaidStandInServer::bindRefused($this->app);

        foreach ([['failed', null], ['needs_attention', 'ITEM_LOGIN_REQUIRED']] as [$status, $reason]) {
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => $status, 'attention_reason' => $reason]);

            $body = $this->recurringList($owner)->assertOk()->json();
            $this->assertSame(['STORED BILL'], array_column($body['data'], 'description'), "a {$status} link still shows its stored streams");
            $this->assertSame('2026-12-05T09:00:00Z', $body['links'][0]['received_at'], 'with the time they were last received');

            $detail = $this->recurringDetail($owner, $streamId)->assertOk()->json('data');
            $this->assertSame(['STORED TWO', 'STORED ONE'], array_column($detail['transactions'], 'name'), "a {$status} link still lists the stream's transactions");
        }
        $this->assertSame('paused', ($this->linksOf($owner)[$itemId] ?? [])['state'] ?? null);
    }

    #[Test]
    public function a_link_removed_with_its_data_kept_still_lists_its_streams_marked_link_removed_and_says_so(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkTwoAccounts($owner, $plaid, [PlaidResponses::transaction('rk-1', 'acc-1', name: 'KEPT ROW')]);
        $this->answerStreams($plaid, [], [PlaidResponses::stream(['stream_id' => 'STATUS-KEPT', 'description' => 'KEPT BILL', 'transaction_ids' => ['rk-1']])]);
        $this->runRecurringCheck();
        $this->assertCount(1, $this->recurringList($owner)->assertOk()->json('data'), 'premise: the stream is stored');
        $this->assertFalse($this->recurringList($owner)->json('data.0.link_removed'), 'premise: not removed yet');

        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $body = $this->recurringList($owner)->assertOk()->json();
        $this->assertSame(['KEPT BILL'], array_column($body['data'], 'description'));
        $this->assertTrue($body['data'][0]['link_removed'], 'its link was removed with the data kept');
        $this->assertSame('removed', $body['links'][0]['state']);
        $this->assertSame(self::REMOVED_SENTENCE, $body['links'][0]['message']);

        $detail = $this->recurringDetail($owner, $body['data'][0]['id'])->assertOk()->json('data');
        $this->assertSame(['KEPT ROW'], array_column($detail['transactions'], 'name'));
        $this->assertSame('removed', $detail['link']['state']);
        $this->assertTrue($detail['link_removed']);
    }

    #[Test]
    public function a_peer_link_says_it_is_checked_on_the_other_node_and_shows_its_streams_with_the_time_received(): void
    {
        $owner = $this->makeUser();
        $received = Carbon::now()->subHours(3);
        $peer = new PlaidItem();
        $peer->forceFill([
            'user_id' => $owner->id, 'plaid_item_id' => 'item-peer-status', 'institution_id' => 'ins_peer',
            'institution_name' => 'Peer Bank', 'key_fingerprint' => str_repeat('b', 64), 'recurring_received_at' => $received,
        ])->save();
        $transactionId = $this->peerTransaction((string) $owner->id, null);
        $plaidTransactionId = (string) DB::table('plaid_transactions')->where('id', $transactionId)->value('plaid_transaction_id');
        $streamId = DeterministicId::recurringStream((string) $owner->id, 'PEER-STREAM-1');
        DB::table('plaid_recurring_streams')->insert([
            'id' => $streamId, 'user_id' => $owner->id, 'plaid_item_id' => $peer->id, 'plaid_account_id' => (string) Str::uuid(),
            'plaid_stream_id' => 'PEER-STREAM-1', 'direction' => 'outflow', 'description' => 'PEER BILL', 'frequency' => 'MONTHLY',
            'average_amount' => '10.0000', 'average_currency_code' => 'USD', 'average_currency_is_official' => 1,
            'last_amount' => '10.0000', 'last_currency_code' => 'USD', 'last_currency_is_official' => 1,
            'plaid_is_active' => 1, 'plaid_status' => 'MATURE', 'transaction_ids' => json_encode([$plaidTransactionId]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $body = $this->recurringList($owner)->assertOk()->json();

        $this->assertSame(['PEER BILL'], array_column($body['data'], 'description'));
        $this->assertSame([
            'item_id'          => (string) $peer->id,
            'institution_name' => 'Peer Bank',
            'state'            => 'other_node',
            'reason'           => null,
            'message'          => self::OTHER_NODE_SENTENCE,
            'received_at'      => $received->toIso8601ZuluString(),
            'next_check_at'    => null,
        ], $body['links'][0]);
        $detail = $this->recurringDetail($owner, $streamId)->assertOk()->json('data');
        $this->assertSame([$transactionId], array_column($detail['transactions'], 'id'), 'the peer resolves the stream\'s transactions from its own rows');
    }

    #[Test]
    public function the_list_reads_each_table_the_same_number_of_times_with_one_link_and_with_four(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->answerStreamsWith($plaid, fn (array $body) => PlaidResponses::recurringGet([], [
            PlaidResponses::stream(['stream_id' => 'Q-'.substr(sha1((string) $body['access_token']), 0, 12), 'account_id' => 'acc-'.substr((string) $body['access_token'], -4)]),
        ]));

        $this->linkForRecurring($owner, $plaid, 'q1');
        $this->runRecurringCheck();
        $this->assertCount(1, $this->recurringList($owner)->json('data'), 'premise: one stream stored');
        $one = $this->tableReads($this->statementsDuring(fn () => $this->recurringList($owner)->assertOk()));

        foreach (['q2', 'q3', 'q4'] as $key) {
            $this->linkForRecurring($owner, $plaid, $key);
        }
        $this->runRecurringCheck();
        $this->assertCount(4, $this->recurringList($owner)->json('data'), 'premise: four streams stored');
        $four = $this->tableReads($this->statementsDuring(fn () => $this->recurringList($owner)->assertOk()));

        $this->assertSame($one, $four, 'the same number of reads per table whatever the number of links');
        foreach (['plaid_recurring_checks', 'plaid_recurring_streams'] as $table) {
            $this->assertSame(1, $four[$table] ?? 0, "{$table} is read once for the whole list");
        }
        foreach (['plaid_item_sync_states', 'plaid_item_secrets', 'plaid_action_memos', 'plaid_credentials'] as $table) {
            $this->assertLessThanOrEqual(1, $four[$table] ?? 0, "{$table} is eager-loaded or read once, never per link");
        }
    }

    #[Test]
    public function the_detail_issues_one_transactions_query_and_one_logo_query(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $url = 'https://logos.example.test/status-detail.png';
        $held = [];
        $ids = [];
        foreach ([1, 2, 3, 4, 5, 6] as $i) {
            $ids[] = "dq-{$i}";
            $held[] = PlaidResponses::transaction("dq-{$i}", 'acc-1', date: sprintf('2026-11-%02d', $i), name: "DETAIL {$i}", logoUrl: $url);
        }
        $this->linkTwoAccounts($owner, $plaid, $held);
        DB::table('plaid_merchant_logos')->updateOrInsert(['url' => $url], [
            'id' => (string) Str::uuid(), 'status' => 'stored', 'attempts' => 0, 'image_id' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->answerStreams($plaid, [], [PlaidResponses::stream(['stream_id' => 'STATUS-DETAIL', 'transaction_ids' => $ids])]);
        $this->runRecurringCheck();
        $streamId = $this->streamUuid($owner, 'STATUS-DETAIL');

        $statements = $this->statementsDuring(fn () => $this->recurringDetail($owner, $streamId)->assertOk());

        $this->assertSame(1, $this->readsOf($statements, 'plaid_transactions'), 'one query for the six members, not one per row');
        $this->assertSame(1, $this->readsOf($statements, 'plaid_merchant_logos'), 'one query for their logos');
        $this->assertCount(6, $this->recurringDetail($owner, $streamId)->json('data.transactions'));
    }

    /**
     * @param list<string> $statements
     *
     * @return array<string, int> reads per table, tables sorted
     */
    private function tableReads(array $statements): array
    {
        $reads = [];
        foreach ($statements as $sql) {
            if (preg_match_all('/\bfrom "([a-z_]+)"/i', $sql, $m)) {
                foreach ($m[1] as $table) {
                    $reads[$table] = ($reads[$table] ?? 0) + 1;
                }
            }
        }
        ksort($reads);

        return $reads;
    }

    public static function everyFailureCase(): array
    {
        return RecurringCases::names();
    }

    /** A link of its own whose first streams request meets the case's answer. */
    private function linkAnsweredWith(array $case, string $key = 'fail'): array
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkForRecurring($owner, $plaid, $key);

        if ($case['behaviour'] === null) {
            PlaidStandInServer::bindRefused($this->app);
        } else {
            $server = $this->startPlaidStandIn();
            $server->scriptFor(self::STREAMS_PATH, $case['behaviour']);
            $server->bind($this->app, (float) ($case['timeout'] ?? 1.0));
        }
        $this->runRecurringCheck();

        return [$owner, $itemId];
    }

    #[DataProvider('everyFailureCase')]
    #[Test]
    public function a_first_request_that_fails_shows_its_state_reason_sentence_and_times(string $name): void
    {
        $case = RecurringCases::table()[$name];

        [$owner, $itemId] = $this->linkAnsweredWith($case);

        $link = $this->linksOf($owner)[$itemId] ?? $this->fail('the link is listed');
        $expectedNextCheck = $case['kind'] === 'unavailable' ? Carbon::now()->addSeconds(86401)->toIso8601ZuluString() : null;
        $this->assertSame([
            'item_id'          => $itemId,
            'institution_name' => 'Fixture Bank fail',
            'state'            => $case['state'],
            'reason'           => $case['reason'],
            'message'          => $case['message'],
            'received_at'      => null,
            'next_check_at'    => $expectedNextCheck,
        ], $link, "the link says what {$name} means, with nothing of Plaid's text");
        $this->assertSame([], $this->recurringList($owner)->json('data'), 'no stream was ever stored');
        $this->assertLessThanOrEqual(255, mb_strlen((string) $link['message']));
    }

    #[Test]
    public function a_link_error_while_the_link_is_usable_again_shows_the_links_own_sentence(): void
    {
        $case = RecurringCases::table()['link ITEM_LOGIN_REQUIRED'];
        [$owner, $itemId] = $this->linkAnsweredWith($case, 'repair');
        $this->assertSame(['paused', self::PAUSED_LINK_SENTENCE], [$this->linksOf($owner)[$itemId]['state'], $this->linksOf($owner)[$itemId]['message']], 'premise: the item error paused the link');
        $check = DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertSame('link_error', $check->outcome, 'premise: the answer was recorded as the link\'s');

        // The owner repaired the link: it can download again.
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => 'active', 'attention_reason' => null]);

        $link = $this->linksOf($owner)[$itemId];
        $this->assertSame('failed', $link['state'], 'usable again, with the last answer still a failure');
        $this->assertSame('Your institution needs you to sign in again. Use Repair to reconnect this link.', $link['message'], 'the link\'s own ErrorCatalog sentence');
        $this->assertNull($link['reason']);
        $this->assertNull($link['next_check_at']);
    }
}
