<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Shared steps for the one-time detail re-download tests. Everything starts
 * from links made the way a user makes them (POST /items, then the queued
 * download on a real worker, with fixtures that carry no detail) and is then
 * put in the state a link has when it existed before the detail was kept:
 * the backfill marker pending and the new columns empty.
 *
 * Each link $key owns its account `acc-$key` and these stored transactions:
 *   tx-$key-old   never returned again by Plaid (older than its history window)
 *   tx-$key-1     returned again, must gain its detail
 *   tx-$key-2     returned again, must gain its detail
 *   tx-$key-gone  removed explicitly in the re-download
 *
 * For a Tests\TestCase.
 */
trait DetailBackfillJourney
{
    use LinksInstitutions;

    protected const T0 = '2026-12-04 10:00:00';

    private const DETAIL_COLUMNS = [
        'payment_channel', 'merchant_website', 'merchant_entity_id', 'category_confidence',
        'transaction_datetime', 'authorized_datetime', 'check_number', 'account_owner',
        'original_description', 'logo_url', 'category_icon_url',
        'location_address', 'location_city', 'location_region', 'location_postal_code',
        'location_country', 'location_store_number', 'location_lat', 'location_lon',
        'payment_reference_number', 'payment_ppd_id', 'payment_payee', 'payment_payer',
        'payment_by_order_of', 'payment_method', 'payment_processor', 'payment_reason',
        'counterparties',
    ];

    protected User $user;
    protected ScriptedPlaidTransport $plaid;

    protected function beginJourney(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** A link as it was before the detail was kept: real first download, then marked and emptied. */
    protected function linkPreFeature(string $key = 'a'): string
    {
        $itemId = $this->linkAndSync(
            $this->user,
            $this->plaid,
            [
                PlaidResponses::transaction("tx-{$key}-old", "acc-{$key}", amount: 5.0, date: '2024-12-20', name: "Old {$key}"),
                PlaidResponses::transaction("tx-{$key}-1", "acc-{$key}", amount: 12.5, date: '2026-11-20', name: "First {$key}"),
                PlaidResponses::transaction("tx-{$key}-2", "acc-{$key}", amount: 7.25, date: '2026-11-25', name: "Second {$key}"),
                PlaidResponses::transaction("tx-{$key}-gone", "acc-{$key}", amount: 3.0, date: '2026-11-26', name: "Gone {$key}"),
            ],
            [PlaidResponses::account("acc-{$key}")],
            $this->linkRequestBody(
                institutionId: "ins_{$key}",
                institutionName: "Fixture Bank {$key}",
                accounts: [['id' => "acc-{$key}", 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']],
                publicToken: "public-sandbox-fixture-{$key}",
            ),
            "item-{$key}",
        );

        $this->predateDetail($itemId);

        return $itemId;
    }

    /** The marker as the migration leaves it, and no detail on any stored row. */
    protected function predateDetail(string $itemId): void
    {
        $this->markAsPredatingDetail($itemId);
        DB::table('plaid_transactions')->update(array_fill_keys(self::DETAIL_COLUMNS, null));
    }

    protected function sweep(): void
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
    }

    protected function state(string $itemId): PlaidItemSyncState
    {
        return PlaidItemSyncState::withTrashed()->where('plaid_item_id', $itemId)->sole();
    }

    protected function marker(string $itemId): string
    {
        return (string) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('detail_backfill');
    }

    /** @return int how many download jobs are waiting on the queue */
    protected function queuedSyncJobs(): int
    {
        return count(array_filter($this->queuedCommands(), fn (object $c) => $c instanceof SyncPlaidItemJob));
    }

    /** @return list<string> item ids of the waiting download jobs */
    protected function queuedSyncItemIds(): array
    {
        $ids = array_values(array_map(
            fn (object $c) => $c->itemId,
            array_filter($this->queuedCommands(), fn (object $c) => $c instanceof SyncPlaidItemJob)
        ));
        sort($ids);

        return $ids;
    }

    /** @return int /transactions/sync requests that carried no cursor */
    protected function nullCursorRequests(): int
    {
        return count(array_filter($this->plaid->bodiesFor('/transactions/sync'), fn (array $b) => !array_key_exists('cursor', $b)));
    }

    /**
     * The two pages a full re-download of link $key returns: both returned
     * transactions with every detail field, one genuinely new transaction,
     * and the explicit removal. tx-$key-old is not returned.
     *
     * @return list<array>
     */
    protected function fullPages(string $key, string $cursor = 'full'): array
    {
        $detail = PlaidResponses::fullDetail();

        return [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction("tx-{$key}-1", "acc-{$key}", amount: 12.5, date: '2026-11-20', name: "First {$key}", detail: $detail)],
                hasMore: true,
                nextCursor: "{$cursor}-{$key}-p1",
            ),
            PlaidResponses::syncPage(
                added: [
                    PlaidResponses::transaction("tx-{$key}-2", "acc-{$key}", amount: 7.25, date: '2026-11-25', name: "Second {$key}", detail: $detail),
                    PlaidResponses::transaction("tx-{$key}-new", "acc-{$key}", amount: 1.5, date: '2026-12-03', name: "New {$key}", detail: $detail),
                ],
                removed: ["tx-{$key}-gone"],
                nextCursor: "{$cursor}-{$key}-p2",
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ];
    }

    /** Let a real worker run the queued download of link $key against $pages. */
    protected function workDownload(string $key, ?array $pages = null): void
    {
        $this->runQueuedSync($this->plaid, $pages ?? $this->fullPages($key), [PlaidResponses::account("acc-{$key}")]);
    }

    /** @return array<string, array{date: string, created_at: string, has_detail: bool}> live rows by Plaid id */
    protected function storedRows(): array
    {
        $rows = [];
        foreach (PlaidTransaction::orderBy('plaid_transaction_id')->get() as $tx) {
            $rows[$tx->plaid_transaction_id] = [
                'date'       => (string) $tx->date,
                'created_at' => (string) $tx->created_at,
                'has_detail' => $tx->payment_channel !== null || $tx->original_description !== null,
            ];
        }

        return $rows;
    }

    /** @return array<string, int> live transactions per account Plaid id */
    protected function countPerAccount(): array
    {
        $counts = [];
        foreach (PlaidTransaction::all() as $tx) {
            $counts[$tx->plaid_account_id] = ($counts[$tx->plaid_account_id] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    /** @return list<string> the ids in the order GET /transactions lists them (first page) */
    protected function listedIds(): array
    {
        return array_column(
            $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'),
            'id'
        );
    }

    /** Move on far enough that the spacing window has passed, still inside the hourly download interval. */
    protected function pastSpacing(int $minutes = 11): void
    {
        $this->travel($minutes)->minutes();
    }
}
