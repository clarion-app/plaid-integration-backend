<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidAccountChanged;
use ClarionApp\PlaidIntegration\Jobs\ReadRealtimeBalanceJob;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * Helpers for the real-time balance tests (spec 142 Phase 4). The link is made
 * the way an owner makes it (POST /items plus its queued first download, two
 * accounts: a checking account `acc-1` and a credit card `acc-2` with a limit);
 * a reading is asked for through POST /accounts/{id}/realtime-balance and the
 * queued ReadRealtimeBalanceJob is run by a real queue worker. Only Plaid's HTTP
 * answers are scripted, and billed calls are counted at that transport.
 *
 * For a Tests\TestCase that also uses FetchesFromBank (its `$user`, `$plaid`,
 * `$itemId`, `T0`, `itemJson()` and `callsTo()`) and LinksInstitutions.
 */
trait ReadsRealtimeBalance
{
    protected const BALANCE_PATH = '/accounts/balance/get';

    protected const IN_PROGRESS_BALANCE = 'A real-time balance reading is already in progress for this account.';
    protected const TOO_SOON_BALANCE = 'A real-time balance was read recently.';
    protected const OTHER_NODE_BALANCE = 'Real-time balance is available on the node where this link was made.';
    protected const NOT_READY_BALANCE = "This account's details are still downloading. Try again in a moment.";
    protected const UNAVAILABLE_ACCOUNT = 'This account is closed or no longer shared by the link.';
    protected const EXPIRED_BALANCE = 'The real-time balance did not complete. You can ask again.';
    protected const ACCOUNT_MISSING_BALANCE = 'This account is no longer shared by the link, so its balance could not be read.';

    /** @return list<array> the two accounts of the link as Plaid's /accounts/get lists them */
    protected function balanceAccounts(float $checkingCurrent = 110.0, float $checkingAvailable = 100.0, float $cardCurrent = 250.0, float $cardAvailable = 750.0): array
    {
        return [
            PlaidResponses::account('acc-1', current: $checkingCurrent, available: $checkingAvailable),
            PlaidResponses::account('acc-2', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card',
                current: $cardCurrent, available: $cardAvailable, limit: '1000.00'),
        ];
    }

    /** A link with its complete first download (two accounts), the clock frozen at T0 plus one minute. */
    protected function setUpBalanceLink(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1'),
        ], $this->balanceAccounts());
        $this->assertSame('active', $this->itemJson()['status'], 'premise: the link is active');
        $this->assertSame(0, $this->callsTo(self::BALANCE_PATH), 'premise: nothing billed yet');
        $this->travel(1)->minutes();
    }

    protected function accountId(string $plaidAccountId = 'acc-2', ?User $owner = null): string
    {
        return DeterministicId::account(($owner ?? $this->user)->id, $plaidAccountId);
    }

    protected function postBalance(string $plaidAccountId = 'acc-2', ?User $as = null): TestResponse
    {
        return $this->postBalanceTo($this->accountId($plaidAccountId, $as), $as);
    }

    protected function postBalanceTo(string $accountId, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user, 'api')->postJson($this->api('/accounts/'.$accountId.'/realtime-balance'));
    }

    /** Plaid's answer to one reading of one account. */
    protected function scriptReading(string $plaidAccountId, float|int|null $current, float|int|null $available, ?array $listed = null): void
    {
        $account = PlaidResponses::account($plaidAccountId, current: $current, available: $available);
        $this->plaid->route(self::BALANCE_PATH, PlaidResponses::balanceGet($listed ?? [$account]));
    }

    /** POST and expect 202 with the reading in progress. */
    protected function requestReading(string $plaidAccountId = 'acc-2', ?User $as = null): TestResponse
    {
        $response = $this->postBalance($plaidAccountId, $as);
        $response->assertStatus(202)->assertJsonPath('data.realtime_balance.state', 'in_progress');

        return $response;
    }

    /** Let a real worker take the queued reading job. */
    protected function runReadingJob(): void
    {
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    /** Ask for a reading, move the clock on, and let the worker run it. */
    protected function readBalance(string $plaidAccountId, float|int|null $current, float|int|null $available, int $afterSeconds = 5): TestResponse
    {
        $this->scriptReading($plaidAccountId, $current, $available);
        $response = $this->requestReading($plaidAccountId);
        $this->travel($afterSeconds)->seconds();
        $this->runReadingJob();

        return $response;
    }

    /** @return array the Account object as GET /items lists it */
    protected function accountJson(string $plaidAccountId = 'acc-2', ?User $as = null): array
    {
        $id = $this->accountId($plaidAccountId, $as);
        foreach ($this->itemJson($as)['accounts'] as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        $this->fail("account {$plaidAccountId} is not listed");
    }

    protected function sourceOf(string $plaidAccountId = 'acc-2', ?User $as = null): ?string
    {
        $account = $this->accountJson($plaidAccountId, $as);
        $this->assertArrayHasKey('balance_source', $account, 'the Account carries balance_source');

        return $account['balance_source'];
    }

    protected function readingRow(string $plaidAccountId = 'acc-2', ?User $as = null): ?object
    {
        return DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId($plaidAccountId, $as))->first();
    }

    protected function accountRow(string $plaidAccountId = 'acc-2', ?User $as = null): object
    {
        return DB::table('plaid_accounts')->where('id', $this->accountId($plaidAccountId, $as))->first();
    }

    protected function balanceCalls(): int
    {
        return $this->callsTo(self::BALANCE_PATH);
    }

    /** @return list<array> PlaidAccountChanged payloads recorded by recordBroadcasts() */
    protected function accountEvents(\Tests\Support\RecordingBroadcaster $recorder): array
    {
        return $recorder->payloadsFor(PlaidAccountChanged::class);
    }

    /** A queued reading job (the command) from the database queue, or null. */
    protected function queuedReading(): ?ReadRealtimeBalanceJob
    {
        foreach ($this->queuedCommands() as $command) {
            if ($command instanceof ReadRealtimeBalanceJob) {
                return $command;
            }
        }

        return null;
    }

    /** The Account projection plus item_id, sorted by key, as PlaidAccountChanged carries it. */
    protected function projection(array $account): array
    {
        $payload = $account + ['item_id' => $this->itemId];
        ksort($payload);

        return $payload;
    }

    protected function sorted(array $payload): array
    {
        ksort($payload);

        return $payload;
    }
}
