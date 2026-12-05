<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Helpers for the fetch-from-the-bank tests (spec 142). The link is made the
 * way an owner makes it (POST /items plus its first download); the fetch is
 * asked for through POST /items/{id}/bank-fetch; checks run only through
 * `plaid:sync-items` and a real queue worker. Only Plaid's HTTP answers are
 * scripted, and billed calls are counted at that transport.
 *
 * For a Tests\TestCase that also uses LinksInstitutions.
 */
trait FetchesFromBank
{
    protected const T0 = '2026-12-05 10:00:00';

    protected User $user;
    protected ScriptedPlaidTransport $plaid;
    protected string $itemId;
    protected Carbon $acceptedAt;

    /** A link with its complete first download (tx-1, tx-2 on acc-1), the clock frozen at T0. */
    protected function setUpFetchLink(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1'),
            PlaidResponses::transaction('tx-2', 'acc-1', amount: 7.5, name: 'Fixture Bakery'),
        ], [PlaidResponses::account('acc-1')]);
        $this->assertSame('active', $this->itemJson()['status'], 'premise: the link is active');
        $this->assertSame(0, $this->callsTo('/transactions/refresh'), 'premise: nothing billed yet');

        // The first download started at T0. A fetch is asked for a minute
        // later, so that download started before Plaid accepts it and never
        // counts as its result (research R4 rule 2, R6; I1): with the clock
        // frozen, asking at T0 itself would make that download start at the
        // very instant of acceptance, and "at or after acceptance" would hold.
        $this->travel(1)->minutes();
    }

    /** Every later download answers with a page that changes nothing, and /accounts/get answers. */
    protected function scriptQuietDownloads(array $firstPages = []): void
    {
        $this->plaid->route('/transactions/sync', ...$firstPages);
        $this->plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-quiet'));
        $this->plaid->routeAlways('/accounts/get', fn () => PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]));
    }

    protected function postFetch(?User $as = null, ?string $itemId = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user, 'api')
            ->postJson($this->api('/items/'.($itemId ?? $this->itemId).'/bank-fetch'));
    }

    /** Plaid accepts the request; the owner's POST answers 202 with the fetch in progress. */
    protected function acceptFetch(?User $as = null): TestResponse
    {
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
        $response = $this->postFetch($as);
        $response->assertStatus(202)->assertJsonPath('data.bank_fetch.state', 'in_progress');
        $this->acceptedAt = Carbon::now();

        return $response;
    }

    /** Move the clock to $minutes (may be fractional) after acceptance and run the every-minute sweep. */
    protected function sweepAt(float|int $minutes): int
    {
        $this->travelTo($this->acceptedAt->copy()->addSeconds((int) round($minutes * 60)));

        return $this->sweepNow();
    }

    protected function sweepNow(): int
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));

        return $this->queuedDownloads();
    }

    protected function queuedDownloads(): int
    {
        return DB::table('jobs')->get()->filter(
            fn ($row) => (json_decode((string) $row->payload, true)['displayName'] ?? null) === SyncPlaidItemJob::class
        )->count();
    }

    /** Let a real worker run every queued download. */
    protected function drainDownloads(): void
    {
        for ($i = 0; $i < 10 && DB::table('jobs')->count() > 0; $i++) {
            $this->workQueueOnce();
        }
        $this->assertNoFailedJobs();
    }

    /**
     * Run the sweep every minute from +1 to +$until, letting each queued
     * download finish, and return the minutes at which a download was queued.
     *
     * @return list<int>
     */
    protected function sweepMinutes(int $until = 20, int $from = 1): array
    {
        $queuedAt = [];
        for ($minute = $from; $minute <= $until; $minute++) {
            if ($this->sweepAt($minute) > 0) {
                $queuedAt[] = $minute;
                $this->drainDownloads();
            }
        }

        return $queuedAt;
    }

    protected function callsTo(string $path): int
    {
        return count(array_filter($this->plaid->paths(), fn (string $p) => $p === $path));
    }

    protected function fetchRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_bank_fetches')->where('plaid_item_id', $itemId ?? $this->itemId)->first();
    }

    /** @return array the owner's first listed Item */
    protected function itemJson(?User $as = null): array
    {
        return $this->actingAs($as ?? $this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
    }

    /** @return array the first listed Item's bank_fetch object */
    protected function bankFetchJson(?User $as = null): array
    {
        $item = $this->itemJson($as);
        $this->assertArrayHasKey('bank_fetch', $item, 'the Item carries bank_fetch');

        return $item['bank_fetch'];
    }

    protected function transactionNames(): array
    {
        $names = array_column($this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'), 'name');
        sort($names);

        return $names;
    }
}
