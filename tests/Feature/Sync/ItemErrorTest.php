<?php

namespace Tests\Feature\Sync;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T064 — Plaid item errors put a link in needs_attention or disconnected
 * (research R5; data-model.md §Link state machine; FR-020, FR-022, FR-023,
 * SC-007; the spec's "transactions unavailable" edge case).
 *
 * The link is built through the real POST /items and a queued first
 * download. The failing download is the queued SyncPlaidItemJob run by a
 * real worker, with the real Guzzle client talking to the php -S stand-in,
 * whose error bodies echo the request's secret and access token in
 * `error_message` (CLAUDE.md: external error text from the real failure path).
 */
class ItemErrorTest extends TestCase
{
    use LinksInstitutions;

    private const T0 = '2026-12-04 10:00:00';

    /** The stand-in's default display_message (300 characters). */
    private const STAND_IN_DISPLAY_MESSAGE = 'The login details of this item have changed';

    /** The start of the stand-in's echoed error_message. */
    private const STAND_IN_ECHO = 'Plaid stand-in rejected';

    private const TRANSACTIONS_UNAVAILABLE_MESSAGE = 'This institution does not provide transaction history through Plaid.';

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;
    private RecordingBroadcaster $broadcasts;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1'),
            PlaidResponses::transaction('tx-2', 'acc-1', amount: -10.0, name: 'Fixture Refund'),
        ], [PlaidResponses::account('acc-1')]);
        $this->assertSame('active', $this->state()->status, 'premise: the link is active');

        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
        $this->broadcasts = $this->recordBroadcasts();
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
    }

    private function snapshot(): array
    {
        return PlaidTransaction::withTrashed()->orderBy('id')->get()
            ->map(fn (PlaidTransaction $t) => $t->getAttributes())->all();
    }

    private function items(): array
    {
        return $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
    }

    /**
     * Request a download through the dispatcher and let a real worker run it
     * against the stand-in answering with the given Plaid error. Returns the
     * queued job's serialized payload and the GET /items response body.
     *
     * @return array{job: string, items: string}
     */
    private function failWithPlaidError(string $errorType, string $errorCode, int $status = 400): array
    {
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'plaid_error', 'status' => $status, 'error_type' => $errorType, 'error_code' => $errorCode]);
        $server->bind($this->app);

        $this->requestSync($this->itemId);
        $job = (string) json_encode($this->queuedJobPayloads());
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertCount(1, $server->requests(), 'premise: the real client reached the stand-in');
        $this->assertStringContainsString(self::SENTINEL_SECRET, (string) $server->lastResponseBody(),
            'premise: the stand-in echoed the secret in its error_message');

        return [
            'job'   => $job,
            'items' => (string) $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->getContent(),
        ];
    }

    /** SC-007: neither the sentinels nor Plaid's echoed error_message reach any surface. */
    private function assertNothingLeaked(array $surfaces): void
    {
        $surfaces['log'] = implode("\n", $this->logged);
        $surfaces['broadcasts'] = (string) json_encode($this->broadcasts->broadcasts);
        foreach (['plaid_credentials', 'plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts',
            'plaid_transactions', 'jobs', 'failed_jobs', 'cache'] as $table) {
            $surfaces["table {$table}"] = (string) json_encode(DB::table($table)->get());
        }

        foreach ($surfaces as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, self::STAND_IN_ECHO] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text, "{$where} carries {$forbidden}");
            }
        }
    }

    /** Every stored error string fits its data-model.md column. */
    private function assertErrorColumnsFit(PlaidItemSyncState $state): void
    {
        foreach (['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255] as $column => $max) {
            $value = $state->getAttribute($column);
            if ($value !== null) {
                $this->assertLessThanOrEqual($max, mb_strlen((string) $value), "{$column} fits its column ({$max})");
            }
        }
    }

    /** No retry is scheduled, now or by any later sweep. */
    private function assertNoRetry(): void
    {
        $state = $this->state();
        $this->assertNull($state->next_retry_at, 'no retry is scheduled');
        $this->assertSame(0, DB::table('jobs')->count(), 'the job never queues itself');

        foreach ([2, 90, 24 * 60] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->assertSame(0, DB::table('jobs')->count(), "the sweep requests nothing {$minutes} minutes later");
        }
    }

    private function assertStoredDataKept(array $rows): void
    {
        $this->assertSame($rows, $this->snapshot(), 'stored transactions are unchanged (FR-023)');
        $listed = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
        $this->assertCount(2, $listed, 'stored transactions stay listed');
        $this->assertCount(1, $this->items(), 'the link stays listed');
    }

    private function assertLastBroadcastShows(string $status): void
    {
        $payloads = $this->broadcasts->payloadsFor(PlaidItemStatusChanged::class);
        $this->assertNotEmpty($payloads, 'the status change is broadcast');
        $this->assertSame($status, end($payloads)['status'], 'the last broadcast carries the new status');
    }

    public static function attentionErrors(): array
    {
        return [
            'ITEM_LOGIN_REQUIRED'     => ['ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'],
            'PENDING_DISCONNECT'      => ['ITEM_ERROR', 'PENDING_DISCONNECT'],
            'PENDING_EXPIRATION'      => ['ITEM_ERROR', 'PENDING_EXPIRATION'],
            'INVALID_CREDENTIALS'     => ['ITEM_ERROR', 'INVALID_CREDENTIALS'],
            'ITEM_LOCKED'             => ['ITEM_ERROR', 'ITEM_LOCKED'],
            'USER_SETUP_REQUIRED'     => ['ITEM_ERROR', 'USER_SETUP_REQUIRED'],
            'PASSWORD_RESET_REQUIRED' => ['ITEM_ERROR', 'PASSWORD_RESET_REQUIRED'],
            'NO_ACCOUNTS'             => ['ITEM_ERROR', 'NO_ACCOUNTS'],
            'ACCESS_NOT_GRANTED'      => ['ITEM_ERROR', 'ACCESS_NOT_GRANTED'],
        ];
    }

    #[DataProvider('attentionErrors')]
    #[Test]
    public function an_item_error_sets_needs_attention_with_the_code_and_a_plain_message(string $type, string $code): void
    {
        $rows = $this->snapshot();
        $cursor = $this->state()->cursor;

        $surfaces = $this->failWithPlaidError($type, $code);

        $state = $this->state();
        $this->assertSame('needs_attention', $state->status, "{$code} needs the user (R5)");
        $this->assertSame($code, $state->attention_reason, 'attention_reason is the Plaid code');
        $this->assertSame($code, $state->last_error_code);

        $message = $state->last_error_message;
        $this->assertIsString($message, 'a plain message from the catalogue is stored');
        $this->assertNotSame('', trim($message));
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        $this->assertStringNotContainsString($code, $message, 'the message is plain language, not the code');
        $this->assertStringNotContainsString(self::STAND_IN_DISPLAY_MESSAGE, $message, 'not Plaid\'s display_message (R6)');
        $this->assertDoesNotMatchRegularExpression('/will try again/i', $message,
            'nothing is retried until the link is repaired, so the message must not promise a retry');
        $this->assertSame($cursor, $state->cursor, 'the cursor is kept for the repair (FR-021)');

        $item = $this->items()[0];
        $this->assertSame('needs_attention', $item['status']);
        $this->assertSame($code, $item['attention_reason']);
        $this->assertSame($message, $item['message']);

        $this->assertErrorColumnsFit($state);
        $this->assertLastBroadcastShows('needs_attention');
        $this->assertStoredDataKept($rows);
        $this->assertNothingLeaked($surfaces);
        $this->assertNoRetry();
    }

    #[Test]
    public function each_item_error_has_its_own_explanation(): void
    {
        // The catalogue is a fixed table keyed by code: two different errors give
        // two different plain sentences, and neither is the transient fallback.
        $this->failWithPlaidError('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED');
        $login = $this->state()->last_error_message;

        $this->state()->forceFill(['status' => 'active', 'attention_reason' => null])->save();
        $this->failWithPlaidError('ITEM_ERROR', 'NO_ACCOUNTS');
        $noAccounts = $this->state()->last_error_message;

        $this->assertIsString($login);
        $this->assertIsString($noAccounts);
        $this->assertNotSame($login, $noAccounts, 'each item error has its own explanation');
    }

    public static function disconnectingErrors(): array
    {
        return [
            'INVALID_ACCESS_TOKEN' => ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN'],
            'ITEM_NOT_FOUND'       => ['ITEM_ERROR', 'ITEM_NOT_FOUND'],
        ];
    }

    #[DataProvider('disconnectingErrors')]
    #[Test]
    public function an_invalid_token_or_missing_item_sets_disconnected(string $type, string $code): void
    {
        $rows = $this->snapshot();

        $surfaces = $this->failWithPlaidError($type, $code);

        $state = $this->state();
        $this->assertSame('disconnected', $state->status, "{$code} means the access token no longer works (R5)");
        $this->assertSame('disconnected', $this->items()[0]['status']);

        $this->assertErrorColumnsFit($state);
        $this->assertLastBroadcastShows('disconnected');
        $this->assertStoredDataKept($rows);
        $this->assertNothingLeaked($surfaces);
        $this->assertNoRetry();

        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(409);
    }

    public static function unavailableErrors(): array
    {
        return [
            'PRODUCTS_NOT_SUPPORTED' => ['ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'],
            'PRODUCT_NOT_ENABLED'    => ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED'],
        ];
    }

    #[DataProvider('unavailableErrors')]
    #[Test]
    public function an_institution_without_transactions_is_transactions_unavailable_and_cannot_be_repaired(string $type, string $code): void
    {
        $rows = $this->snapshot();

        $surfaces = $this->failWithPlaidError($type, $code);

        $state = $this->state();
        $this->assertSame('needs_attention', $state->status);
        $this->assertSame('transactions_unavailable', $state->attention_reason);
        $this->assertSame(self::TRANSACTIONS_UNAVAILABLE_MESSAGE, $state->last_error_message);

        $item = $this->items()[0];
        $this->assertSame('needs_attention', $item['status']);
        $this->assertSame('transactions_unavailable', $item['attention_reason']);
        $this->assertSame(self::TRANSACTIONS_UNAVAILABLE_MESSAGE, $item['message']);

        $this->assertErrorColumnsFit($state);
        $this->assertStoredDataKept($rows);
        $this->assertNothingLeaked($surfaces);
        $this->assertNoRetry();

        // Removal is the only way out: no repair token, no repaired.
        $plaid = $this->scriptPlaidRoutes();
        $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'repair'])
            ->assertStatus(409)
            ->assertJson(['error' => 'transactions_unavailable']);
        $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId])
            ->assertStatus(409)
            ->assertJson(['error' => 'transactions_unavailable']);
        $this->assertSame(0, $plaid->requestCount(), 'no link token is requested from Plaid');

        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair'])
            ->assertStatus(409);
        $this->assertSame('transactions_unavailable', $this->state()->attention_reason, 'repaired changes nothing');
        $this->assertSame(0, DB::table('jobs')->count(), 'and requests nothing');
    }

    #[Test]
    public function a_completed_history_with_no_transactions_is_reported_and_clears_once_one_arrives(): void
    {
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($other, $plaid, [], [PlaidResponses::account('acc-empty')], null, 'item-fixture-empty');

        $item = $this->actingAs($other, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        $this->assertSame($itemId, $item['id']);
        $this->assertSame('active', $item['status'], 'premise: the history is complete');
        $this->assertTrue($item['no_transactions_reported'], 'HISTORICAL_UPDATE_COMPLETE with zero transactions (R5)');

        $this->syncAgain($itemId, $plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-late', 'acc-empty')], nextCursor: 'cursor-empty-2'),
        ], [PlaidResponses::account('acc-empty')]);

        $item = $this->actingAs($other, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        $this->assertFalse($item['no_transactions_reported'], 'false once a transaction exists');

        // The first user's link has transactions: false from the start.
        $this->assertFalse($this->items()[0]['no_transactions_reported']);
    }
}
