<?php

namespace Tests\Feature\Health;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * Both new Plaid calls fail the way a real network fails: the package's real
 * Guzzle client talks to a local server that answers with Plaid-shaped
 * errors, a rate limit, an HTML 502, a stalled connection and a closed port.
 * The stand-in echoes the request's own secret and access token inside its
 * error text, so anything that kept Plaid's text would leak them.
 */
class HealthCheckFailurePathTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    private const SENTENCES = [
        'network'      => 'Clarion could not reach Plaid to check this connection. It will check again later.',
        'server'       => 'Plaid had a temporary problem when Clarion checked this connection. It will check again later.',
        'rate_limited' => 'Plaid asked Clarion to slow down while checking this connection. It will check again later.',
        'other'        => 'Clarion could not check this connection with Plaid. It will check again later.',
    ];

    /** Text that must appear nowhere the owner, a peer, a log or the bridge could read it. */
    private const FORBIDDEN = [
        self::SENTINEL_SECRET,
        self::SENTINEL_ACCESS_TOKEN,
        self::SENTINEL_CLIENT_ID,
        'Plaid stand-in rejected',
        'The login details of this item have changed',
        '<html',
        'Bad Gateway',
        '<h1>',
    ];

    /** @return array<string, array{0: ?array, 1: string, 2: string}> behaviour, catalogue key, poll error code */
    public static function failures(): array
    {
        return [
            'a Plaid error with an echoing message' => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED'], 'other', 'ITEM_LOGIN_REQUIRED'],
            'rate limited'                          => [['mode' => 'rate_limited'], 'rate_limited', 'TRANSACTIONS_SYNC_LIMIT'],
            'an HTML 502'                           => [['mode' => 'html_502'], 'server', 'server'],
            'a stalled connection'                  => [['mode' => 'sleep_past_timeout', 'seconds' => 3], 'network', 'network'],
            'a refused port'                        => [null, 'network', 'network'],
        ];
    }

    private function everything(string $itemId, string $ownerId, $broadcasts, $bridge, array $logged): string
    {
        $owner = \ClarionApp\Backend\Models\User::findOrFail($ownerId);
        $api = $this->actingAs($owner, 'api')->getJson($this->api('/items'))->getContent();

        return implode("\n", [
            json_encode(DB::table('plaid_items')->get()),
            json_encode(DB::table('plaid_institutions')->get()),
            json_encode(DB::table('plaid_item_health_polls')->get()),
            json_encode(DB::table('plaid_institution_polls')->get()),
            $api,
            json_encode($broadcasts->broadcasts),
            $bridge->allPayloadText(),
            implode("\n", $logged),
        ]);
    }

    #[DataProvider('failures')]
    #[Test]
    public function each_failure_is_one_catalogue_sentence_with_nothing_of_plaids_text_and_nothing_else_changes(?array $behaviour, string $sentence, string $pollCode): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);
        $id = $this->linkPollable($owner, $plaid, 'fail', 'ins_fail');
        $second = $this->linkPollable($owner, $plaid, 'attn', 'ins_attn');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $second)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        // A first, healthy check stores the earlier values.
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertNotNull($this->itemRow($id)->health_checked_at, 'premise');
        $institutionsBefore = DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(2, $institutionsBefore, 'premise: both institutions are stored');
        $stateBefore = $this->rowOf('plaid_item_sync_states', 'plaid_item_id', $id);
        $secretBefore = $this->rowOf('plaid_item_secrets', 'plaid_item_id', $id);
        $checkedBefore = $this->rowOf('plaid_items', 'id', $id);

        // Plaid now fails, for real.
        $server = null;
        if ($behaviour === null) {
            PlaidStandInServer::bindRefused($this->app);
        } else {
            $server = $this->startPlaidStandIn();
            $server->script($behaviour);
            $server->bind($this->app);
        }
        $broadcasts = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });

        $this->travelTo(Carbon::parse(self::T0)->addHours(25));
        $this->assertSame(0, $this->runHealthCheck(), 'a failing check never fails the command');

        if ($server !== null) {
            $paths = array_map(fn (array $r) => $r['path'], $server->requests());
            $this->assertContains('/item/get', $paths, 'the real client reached the stand-in for the link');
            $this->assertContains('/institutions/get_by_id', $paths, 'and for the institution');
        }

        $problem = DB::table('plaid_items')->where('id', $id)->value('health_problem');
        $this->assertSame(self::SENTENCES[$sentence], $problem, 'health_problem is exactly one catalogue sentence');
        $this->assertLessThanOrEqual(255, mb_strlen((string) $problem));

        $this->assertSame($stateBefore, $this->rowOf('plaid_item_sync_states', 'plaid_item_id', $id), 'sync state unchanged');
        $this->assertSame($secretBefore, $this->rowOf('plaid_item_secrets', 'plaid_item_id', $id), 'secret unchanged');
        $unchanged = fn (array $row) => array_diff_key($row, array_flip(['health_problem', 'updated_at']));
        $this->assertSame($unchanged($checkedBefore), $unchanged($this->rowOf('plaid_items', 'id', $id)), 'only health_problem changed');

        $this->assertSame($institutionsBefore, DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'a failed institution check changes no institution value');
        foreach (DB::table('plaid_institution_polls')->get() as $poll) {
            $this->assertSame($pollCode, $poll->last_error_code);
            $this->assertSame(1, (int) $poll->consecutive_failures);
            $this->assertLessThanOrEqual(64, mb_strlen((string) $poll->last_error_code));
        }
        $itemPoll = $this->pollRow($id);
        $this->assertSame($pollCode, $itemPoll->last_error_code);
        $this->assertSame(1, (int) $itemPoll->consecutive_failures);

        $text = $this->everything($id, $owner->id, $broadcasts, $bridge, $logged);
        $this->assertNotSame('', $bridge->allPayloadText(), 'premise: the failure was published');
        $this->assertNotSame([], $broadcasts->broadcasts, 'premise: the failure was broadcast');
        foreach (self::FORBIDDEN as $needle) {
            $this->assertStringNotContainsString($needle, $text, "nothing stored, served, broadcast, published or logged contains: {$needle}");
        }
        $this->assertStringContainsString(self::SENTENCES[$sentence], $bridge->allPayloadText(), 'peers receive the sentence, and only the sentence');

        // The owner reads the same sentence, in the list and in the broadcast.
        $listed = collect($this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame(self::SENTENCES[$sentence], $listed['connection_health']['problem'], 'GET /items carries the stored sentence');
        $broadcast = array_values(array_filter($broadcasts->payloadsFor(\ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged::class), fn (array $p) => $p['id'] === $id));
        $this->assertNotSame([], $broadcast, 'premise: the failure was broadcast for the link');
        $this->assertSame(self::SENTENCES[$sentence], end($broadcast)['connection_health']['problem'], 'the broadcast carries the stored sentence');

        // The user's next actions still work, with Plaid answering normally again.
        $ok = $this->startPlaidStandIn();
        $ok->bind($this->app);
        $page = PlaidResponses::syncPage(nextCursor: 'cursor-after', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body'];
        $accounts = PlaidResponses::accountsGet([PlaidResponses::account('acc-fail', mask: $this->maskFor('fail'))])['body'];
        $ok->script(['mode' => 'ok_json', 'body' => $page], ['mode' => 'ok_json', 'body' => $accounts]);

        $this->requestSync($id);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $state = PlaidItemSyncState::where('plaid_item_id', $id)->sole();
        $this->assertSame('active', $state->status, 'a download requested right after the failure succeeds');
        $this->assertSame('cursor-after', $state->cursor);

        $ok->script(['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-repair')['body']]);
        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $second])
            ->assertOk()->assertJsonPath('link_token', 'link-sandbox-repair');

        $ok->script(['mode' => 'ok_json', 'body' => PlaidResponses::itemRemove()['body']]);
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$id.'?keep_data=false'))->assertStatus(202);
    }
}
