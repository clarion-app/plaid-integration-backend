<?php

namespace Tests\Feature\Concerns;

use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\OnDemandCases;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\RecordingMultiChain;

/**
 * Helpers for the failure-path tests of the two on-demand actions (spec 142
 * Phase 5). Every Plaid error is produced by the package's real Guzzle client
 * talking to the local Plaid stand-in (tests/Support/bin/plaid-stand-in.php):
 * the stand-in answers in request order, so a test scripts the one answer the
 * billed call will meet. Billed calls are counted at the stand-in, and at the
 * scripted transport once the test has bound that back for the later calls.
 *
 * For a Tests\TestCase that also uses FetchesFromBank, LinksInstitutions and
 * ReadsRealtimeBalance. Both actions run against ONE link made with
 * setUpBalanceLink(): `acc-1` (checking) and `acc-2` (credit card).
 *
 * The two actions are called 'fetch' (POST /items/{id}/bank-fetch) and
 * 'reading' (POST /accounts/{id}/realtime-balance of `acc-2`, then the queued
 * job run by a real worker).
 */
trait FailsOnDemand
{
    protected const BILLED_PATHS = ['/transactions/refresh', '/accounts/balance/get'];

    /** Text that must appear nowhere the owner, a peer, a log or the bridge could read it. */
    protected const FORBIDDEN_TEXT = [
        self::SENTINEL_SECRET,
        self::SENTINEL_ACCESS_TOKEN,
        self::SENTINEL_CLIENT_ID,
        'Plaid stand-in rejected',
        'The login details of this item have changed',
        '<html',
        'Bad Gateway',
        '<h1>',
    ];

    protected ?PlaidStandInServer $server = null;
    protected ?RecordingBroadcaster $recorder = null;
    protected ?RecordingMultiChain $bridge = null;

    /** @var list<string> */
    protected array $logged = [];

    /** The instant the owner's POST was made (the claim's requested_at, clock frozen). */
    protected Carbon $postedAt;

    /** The instant the failure was recorded (the POST for a fetch, the job for a reading). */
    protected Carbon $answeredAt;

    /** @return array<string, array> every case of R8's "Proven through the real client" (see OnDemandCases) */
    public static function caseTable(): array
    {
        return OnDemandCases::table();
    }

    /**
     * What an action shows for a case: the stored outcome and the exact sentence
     * (null for a link error: the link's own sentence, compared with a download's).
     *
     * @return array{outcome: string, message: ?string}
     */
    protected function expectedFor(string $action, array $case): array
    {
        return OnDemandCases::expected($action, $case);
    }

    /** @return array<string, array{0: string, 1: string}> action and case name, for every case that applies to the action */
    public static function everyCase(): array
    {
        $out = [];
        foreach (['fetch', 'reading'] as $action) {
            foreach (array_keys(self::caseTable()) as $name) {
                $out["{$action}: {$name}"] = [$action, $name];
            }
        }

        return $out;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function casesOfKinds(array $kinds): array
    {
        return array_filter(self::everyCase(), function (array $args) use ($kinds) {
            $kind = self::caseTable()[$args[1]]['kind'];
            if ($kind === 'account_missing' && $args[0] === 'fetch') {
                $kind = 'temporary';
            }

            return in_array($kind, $kinds, true);
        });
    }

    public static function unavailableCases(): array
    {
        return self::casesOfKinds(['unavailable']);
    }

    /** Answers that put nothing on the link and keep no memo (keys, every temporary answer, a missing account). */
    public static function failedCases(): array
    {
        return self::casesOfKinds(['keys', 'temporary', 'account_missing']);
    }

    public static function notLinkCases(): array
    {
        return self::casesOfKinds(['unavailable', 'keys', 'temporary', 'account_missing']);
    }

    public static function linkCases(): array
    {
        return self::casesOfKinds(['link']);
    }

    public static function keysCases(): array
    {
        return self::casesOfKinds(['keys']);
    }

    // ---------------------------------------------------------------- setup

    /**
     * The link of setUpBalanceLink() with every later download answering quietly
     * (both accounts, no transaction change), so a Refresh or a sweep's download
     * succeeds without touching what the test compares.
     */
    protected function setUpFailureLink(): void
    {
        $this->setUpBalanceLink();
        $this->scriptQuiet();
    }

    protected function scriptQuiet(): void
    {
        $this->plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-quiet'));
        $this->plaid->routeAlways('/accounts/get', fn () => PlaidResponses::accountsGet($this->balanceAccounts()));
    }

    /** Observers for what could leak: broadcasts, the bridge and every log line. */
    protected function observeEverything(): void
    {
        $this->recorder = $this->recordBroadcasts();
        $this->bridge = $this->enableRecordingBridge();
        $this->logged = [];
        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
    }

    /** Bind the stand-in answering as the case says (a refused port when the case has no behaviour). */
    protected function bindFailure(array $case): void
    {
        if ($case['behaviour'] === null) {
            PlaidStandInServer::bindRefused($this->app);
            $this->server = null;

            return;
        }
        $this->server = $this->startPlaidStandIn();
        $this->server->script($case['behaviour']);
        $this->server->bind($this->app, (float) ($case['timeout'] ?? 1.0));
    }

    /** Give the later calls back to the scripted transport (billed calls are then counted there). */
    protected function backToScripted(): void
    {
        $this->plaid->bind($this->app);
    }

    // --------------------------------------------------------------- acting

    /**
     * Do the action once, against whatever is bound. A fetch answers in the
     * request (200 with the outcome); a reading answers 202 and ends in the
     * queued job, run here by a real worker five seconds later.
     *
     * @return array the action's own object: Item.bank_fetch or Account.realtime_balance, as GET /items lists it
     */
    protected function act(string $action): array
    {
        if ($action === 'fetch') {
            $response = $this->postFetch();
            $this->postedAt = Carbon::now();
            $this->answeredAt = Carbon::now();
            $response->assertStatus(200)->assertJsonPath('data.bank_fetch.state', 'ended');
            $this->assertSame($response->json('data.bank_fetch'), $this->bankFetchJson(), 'the 200 body carries the same bank_fetch as GET /items');

            return $this->bankFetchJson();
        }

        $this->postBalance('acc-2')->assertStatus(202);
        $this->postedAt = Carbon::now();
        $this->travel(5)->seconds();
        $this->runReadingJob();
        $this->answeredAt = Carbon::now();

        return $this->accountJson('acc-2')['realtime_balance'];
    }

    /** Ask again with Plaid scripted to accept (the call must reach the scripted transport). */
    protected function actAccepted(string $action): void
    {
        if ($action === 'fetch') {
            $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
            $this->postFetch()->assertStatus(202)->assertJsonPath('data.bank_fetch.state', 'in_progress');
            $this->postedAt = Carbon::now();

            return;
        }
        $this->readBalance('acc-2', 400.5, 599.5);
        $this->postedAt = Carbon::now()->subSeconds(5);
    }

    /** The refusal the POST answers right now, as {status, json}; asserts nothing about it. */
    protected function ask(string $action, string $plaidAccountId = 'acc-2'): \Illuminate\Testing\TestResponse
    {
        return $action === 'fetch' ? $this->postFetch() : $this->postBalance($plaidAccountId);
    }

    protected function ownRow(string $action): ?object
    {
        return $action === 'fetch' ? $this->fetchRow() : $this->readingRow('acc-2');
    }

    protected function memoRow(string $action): ?object
    {
        return DB::table('plaid_action_memos')
            ->where('plaid_item_id', $this->itemId)
            ->where('action', $action === 'fetch' ? 'bank_fetch' : 'realtime_balance')
            ->first();
    }

    protected function memoCount(): int
    {
        return DB::table('plaid_action_memos')->count();
    }

    // ------------------------------------------------------------- counting

    /** Billed requests (refresh and real-time balance) the stand-in has received. */
    protected function billedAtStandIn(): int
    {
        if ($this->server === null) {
            return 0;
        }

        return count(array_filter($this->server->requests(), fn (array $r) => in_array($r['path'], self::BILLED_PATHS, true)));
    }

    /** Billed requests the scripted transport has received. */
    protected function billedAtTransport(): int
    {
        return $this->callsTo('/transactions/refresh') + $this->callsTo('/accounts/balance/get');
    }

    // ------------------------------------------------------------ snapshots

    /** Every row of the link as stored (sync state, secret, link), for byte-identical comparisons. */
    protected function linkSnapshot(?string $itemId = null): array
    {
        $itemId ??= $this->itemId;
        $row = fn (string $table, string $key) => ($r = DB::table($table)->where($key, $itemId)->first()) === null ? null : (array) $r;

        return [
            'sync_state' => $row('plaid_item_sync_states', 'plaid_item_id'),
            'secret'     => $row('plaid_item_secrets', 'plaid_item_id'),
            'item'       => $row('plaid_items', 'id'),
        ];
    }

    /** Every account and transaction row: balances and transactions must survive a failure unchanged. */
    protected function dataSnapshot(): array
    {
        return [
            'accounts'     => DB::table('plaid_accounts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'transactions' => DB::table('plaid_transactions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    protected function secretCount(?string $itemId = null): int
    {
        return PlaidItemSecret::withTrashed()->where('plaid_item_id', $itemId ?? $this->itemId)->count();
    }

    // ---------------------------------------------------------------- leaks

    /**
     * Every surface a secret or a piece of Plaid's own text could reach, as
     * (surface name => text).
     *
     * @param list<string> $responses bodies of the responses the test saw
     * @return array<string, string>
     */
    protected function surfaces(array $responses = []): array
    {
        $surfaces = [];
        foreach (['plaid_credentials', 'plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions',
            'plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos', 'jobs', 'failed_jobs', 'cache'] as $table) {
            $surfaces["table {$table}"] = (string) json_encode(DB::table($table)->get());
        }
        $surfaces['GET /items'] = (string) $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->getContent();
        $surfaces['GET /items/{id}'] = (string) $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk()->getContent();
        foreach ($responses as $i => $body) {
            $surfaces["response {$i}"] = $body;
        }
        if ($this->recorder !== null) {
            $surfaces['broadcasts'] = (string) json_encode($this->recorder->broadcasts);
        }
        if ($this->bridge !== null) {
            $surfaces['bridge'] = $this->bridge->allPayloadText();
        }
        $surfaces['log'] = implode("\n", $this->logged);

        return $surfaces;
    }

    protected function assertNothingForbidden(array $surfaces): void
    {
        foreach ($surfaces as $where => $text) {
            foreach (self::FORBIDDEN_TEXT as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$where} carries: {$needle}");
            }
        }
    }

    /** The stand-in's own answer carried the text the test checks for (the echoing error_message or the HTML body). */
    protected function assertStandInAnswerCarriedTheText(array $case): void
    {
        if ($this->server === null || ($case['behaviour']['mode'] ?? '') === 'sleep_past_timeout') {
            return;
        }
        $answer = (string) $this->server->lastResponseBody();
        $this->assertStringContainsString(self::SENTINEL_SECRET, $answer, 'premise: Plaid\'s own answer carried the secret the test looks for');
    }

    /** Every stored text column of the on-demand rows within its bound (data-model.md). */
    protected function assertColumnsWithinBounds(): void
    {
        $bounds = [
            'plaid_bank_fetches' => ['outcome' => 24, 'message' => 255, 'last_error_code' => 64, 'state' => 16],
            'plaid_balance_reads' => ['outcome' => 24, 'message' => 255, 'last_error_code' => 64, 'state' => 16],
            'plaid_action_memos' => ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64],
            'plaid_item_sync_states' => ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255],
        ];
        foreach ($bounds as $table => $columns) {
            foreach (DB::table($table)->get() as $row) {
                foreach ($columns as $column => $max) {
                    $value = $row->{$column} ?? null;
                    if ($value !== null) {
                        $this->assertLessThanOrEqual($max, mb_strlen((string) $value), "{$table}.{$column} fits its column ({$max})");
                    }
                }
            }
        }
    }
}
