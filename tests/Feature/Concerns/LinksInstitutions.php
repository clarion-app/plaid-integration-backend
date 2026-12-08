<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Builds link state the way a user does (CLAUDE.md: journeys built from real
 * earlier state): POST /items through the real endpoint, then the queued
 * SyncPlaidItemJob run by a real queue worker. Only Plaid's HTTP responses
 * are scripted.
 *
 * For a Tests\TestCase.
 */
trait LinksInstitutions
{
    /** The body Link's onSuccess sends to POST /items (contracts/api.md). */
    protected function linkRequestBody(
        string $institutionId = 'ins_fixture_1',
        string $institutionName = 'First Platypus Bank',
        ?array $accounts = null,
        string $publicToken = 'public-sandbox-fixture-0001',
    ): array {
        return [
            'public_token' => $publicToken,
            'institution'  => ['id' => $institutionId, 'name' => $institutionName],
            'accounts'     => $accounts ?? [
                ['id' => 'acc-1', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking'],
            ],
        ];
    }

    /** POST /items as $user with Plaid's exchange scripted. */
    protected function postItem(
        User $user,
        ScriptedPlaidTransport $plaid,
        ?array $body = null,
        string $plaidItemId = 'item-fixture-0001',
        string $accessToken = self::SENTINEL_ACCESS_TOKEN,
    ): TestResponse {
        $plaid->route('/item/public_token/exchange', PlaidResponses::publicTokenExchange($accessToken, $plaidItemId));

        return $this->actingAs($user, 'api')->postJson($this->api('/items'), $body ?? $this->linkRequestBody());
    }

    /**
     * Script one sync run (its /transactions/sync pages and its /accounts/get
     * answer) and let a real worker run the queued job.
     *
     * @param list<array> $syncPages PlaidResponses::syncPage() results
     * @param list<array>|null $accounts PlaidResponses::account() results; null leaves /accounts/get unscripted
     */
    protected function runQueuedSync(ScriptedPlaidTransport $plaid, array $syncPages, ?array $accounts = null): void
    {
        $plaid->route('/transactions/sync', ...$syncPages);
        if ($accounts !== null) {
            $plaid->route('/accounts/get', PlaidResponses::accountsGet($accounts));
        }

        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    /**
     * Request a sync through the one production enqueue path
     * (SyncDispatcher::request) a minute later, so the earlier run's
     * sync_finished_at is strictly older than the new request.
     */
    protected function requestSync(string $itemId): void
    {
        $this->travel(1)->minutes();
        $this->assertSame(
            \ClarionApp\PlaidIntegration\Sync\SyncDispatcher::QUEUED,
            $this->app->make(\ClarionApp\PlaidIntegration\Sync\SyncDispatcher::class)->request($itemId),
            'premise: the dispatcher accepts the request'
        );
    }

    /**
     * A later download of an existing link: request it through the
     * dispatcher, then let a real worker run it with these pages.
     *
     * @param list<array> $syncPages
     * @param list<array>|null $accounts
     */
    protected function syncAgain(string $itemId, ScriptedPlaidTransport $plaid, array $syncPages, ?array $accounts = null): void
    {
        $this->requestSync($itemId);
        $this->runQueuedSync($plaid, $syncPages, $accounts);
    }

    /**
     * Keys, link and a complete first download (HISTORICAL_UPDATE_COMPLETE in
     * one page). Returns the new item's id.
     *
     * @param list<array> $transactions PlaidResponses::transaction() results
     * @param list<array> $accounts PlaidResponses::account() results
     */
    protected function linkAndSync(
        User $user,
        ScriptedPlaidTransport $plaid,
        array $transactions,
        array $accounts,
        ?array $body = null,
        string $plaidItemId = 'item-fixture-0001',
    ): string {
        $response = $this->postItem($user, $plaid, $body, $plaidItemId);
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(added: $transactions, nextCursor: 'cursor-'.$plaidItemId.'-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $accounts);

        return $itemId;
    }

    /**
     * Put one link's sync-state row in the state the transaction detail
     * migration leaves a link that already existed in: the migration adds
     * `plaid_item_sync_states.detail_backfill` with the column default
     * 'pending' and the started-at column as NULL, so every earlier row reads
     * pending (DetailBackfillMigrationTest asserts that default on the real
     * engine). The model default 'done' applies only to rows created after.
     */
    protected function markAsPredatingDetail(string $itemId): void
    {
        \Illuminate\Support\Facades\DB::table('plaid_item_sync_states')
            ->where('plaid_item_id', $itemId)
            ->update(['detail_backfill' => 'pending', 'detail_backfill_started_at' => null]);
    }

    /**
     * Put one link in the state it has when it predates connection health: the
     * migration adds the six health columns with `ADD COLUMN`, which gives every
     * existing row NULL in each (ConnectionHealthMigrationTest asserts that on
     * the real engine), and no poll row exists for it. With
     * $nullInstitutionId the link also lacks an institution id, as a link made
     * before Link reported one does.
     */
    protected function predateHealth(string $itemId, bool $nullInstitutionId = false): void
    {
        $columns = [
            'consent_expires_at'   => null,
            'bank_last_success_at' => null,
            'bank_last_failure_at' => null,
            'health_checked_at'    => null,
            'health_problem'       => null,
            'repaired_at'          => null,
        ];
        if ($nullInstitutionId) {
            $columns['institution_id'] = null;
        }

        \Illuminate\Support\Facades\DB::table('plaid_items')->where('id', $itemId)->update($columns);
        \Illuminate\Support\Facades\DB::table('plaid_item_health_polls')->where('plaid_item_id', $itemId)->delete();
    }

    /**
     * Put one link in the state it has when it predates the country setting:
     * the migration adds `plaid_items.country_codes` as NULL for every
     * existing row, and nothing is published for it (CountryMigrationTest
     * asserts that on the real engine). The write is a direct column update,
     * as a migration would leave it, so no bridge event fires.
     */
    protected function predateCountries(string $itemId, bool $allowEmpty = false): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('plaid_items', 'country_codes'), 'premise: the column exists');
        $changed = \Illuminate\Support\Facades\DB::table('plaid_items')->where('id', $itemId)->update(['country_codes' => null]);
        if (! $allowEmpty) {
            $this->assertSame(1, $changed, 'premise: the link row exists');
        }
    }

    /**
     * Put every link and transaction in the state they have before the logo
     * feature: no merchant logo row, no stored picture and no institution
     * logo row. The transactions' `logo_url` and the institutions are left as
     * specs 137, 139 and 140 made them.
     */
    protected function predateLogos(): void
    {
        foreach (['plaid_merchant_logos', 'plaid_logo_images', 'plaid_institution_logos'] as $table) {
            \Illuminate\Support\Facades\DB::table($table)->delete();
        }
    }

    /** Run `plaid:check-health` through Artisan and return its exit code. */
    protected function runHealthCheck(): int
    {
        return \Illuminate\Support\Facades\Artisan::call('plaid:check-health');
    }

    /**
     * Let logo work run for $minutes of simulated time: each step moves the
     * clock on by $stepMinutes, runs `plaid:tend-logos`, and, when it queued a
     * logo job, lets a real worker take the queue until it is empty (a few
     * jobs at most). Nothing is called directly: only the command and the queue.
     */
    protected function runLogoWork(int $minutes, int $stepMinutes = 1): void
    {
        for ($elapsed = 0; $elapsed < $minutes; $elapsed += $stepMinutes) {
            $this->travel($stepMinutes)->minutes();
            \Illuminate\Support\Facades\Artisan::call('plaid:tend-logos');

            for ($i = 0; $i < 5 && \Illuminate\Support\Facades\DB::table('jobs')->count() > 0; $i++) {
                $this->workQueueOnce();
            }
        }
    }

    /**
     * Put one link in the state it has when it predates the on-demand feature
     * (research R13/R14): the migration adds `plaid_accounts.balance_realtime_at`
     * and `plaid_item_sync_states.transactions_changed_at` as NULL for every
     * existing row, and the three new tables hold no row of the link.
     */
    protected function predateOnDemand(string $itemId): void
    {
        \Illuminate\Support\Facades\DB::table('plaid_accounts')
            ->where('plaid_item_id', $itemId)
            ->update(['balance_realtime_at' => null]);
        \Illuminate\Support\Facades\DB::table('plaid_item_sync_states')
            ->where('plaid_item_id', $itemId)
            ->update(['transactions_changed_at' => null]);

        \Illuminate\Support\Facades\DB::table('plaid_bank_fetches')->where('plaid_item_id', $itemId)->delete();
        \Illuminate\Support\Facades\DB::table('plaid_balance_reads')->where('plaid_item_id', $itemId)->delete();
        \Illuminate\Support\Facades\DB::table('plaid_action_memos')->where('plaid_item_id', $itemId)->delete();
    }

    /**
     * Put one link in the state it has when it predates recurring streams
     * (research R14): the migration adds `plaid_items.recurring_received_at`
     * and `plaid_item_sync_states.transactions_change_seq` as NULL and 0 for
     * every existing row, and no check row, stream row or recurring memo
     * exists for the link.
     */
    protected function predateRecurring(string $itemId): void
    {
        \Illuminate\Support\Facades\DB::table('plaid_items')
            ->where('id', $itemId)
            ->update(['recurring_received_at' => null]);
        \Illuminate\Support\Facades\DB::table('plaid_item_sync_states')
            ->where('plaid_item_id', $itemId)
            ->update(['transactions_change_seq' => 0]);

        \Illuminate\Support\Facades\DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->delete();
        \Illuminate\Support\Facades\DB::table('plaid_recurring_streams')->where('plaid_item_id', $itemId)->delete();
        \Illuminate\Support\Facades\DB::table('plaid_action_memos')
            ->where('plaid_item_id', $itemId)
            ->where('action', 'recurring_streams')
            ->delete();
    }

    /** Run `plaid:check-recurring` through Artisan, assert it exits 0 and return the exit code. */
    protected function runRecurringCheck(): int
    {
        $exit = \Illuminate\Support\Facades\Artisan::call('plaid:check-recurring');
        $this->assertSame(0, $exit, 'plaid:check-recurring exits 0, whatever Plaid answered');

        return $exit;
    }

    /**
     * Let the sweep run for $minutes of simulated time: each step moves the
     * clock on by $stepMinutes, runs `plaid:sync-items`, and lets a real
     * worker take the queue until it is empty. Nothing is called directly:
     * only the command and the queue.
     */
    protected function runSweep(int $minutes, int $stepMinutes = 1): void
    {
        for ($elapsed = 0; $elapsed < $minutes; $elapsed += $stepMinutes) {
            $this->travel($stepMinutes)->minutes();
            \Illuminate\Support\Facades\Artisan::call('plaid:sync-items');

            for ($i = 0; $i < 20 && \Illuminate\Support\Facades\DB::table('jobs')->count() > 0; $i++) {
                $this->workQueueOnce();
            }
        }
    }

    /**
     * Put one link in the state the liabilities migration leaves a link that
     * already existed in: `consented_products` reads 'transactions',
     * `consented_products_at` is null, the owner's institution row for the
     * link reads `supports_liabilities` null, and no liability, check,
     * consent-step, `liabilities` memo or product-refusal row exists for the
     * link or its owner.
     */
    protected function predateLiabilities(string $itemId): void
    {
        $item = \Illuminate\Support\Facades\DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($item, 'premise: the link exists');

        \Illuminate\Support\Facades\DB::table('plaid_items')
            ->where('id', $itemId)
            ->update(['consented_products' => 'transactions', 'consented_products_at' => null]);

        if ($item->institution_id !== null) {
            \Illuminate\Support\Facades\DB::table('plaid_institutions')
                ->where('user_id', $item->user_id)
                ->where('institution_id', $item->institution_id)
                ->update(['supports_liabilities' => null]);
        }

        foreach (['plaid_liabilities', 'plaid_liability_checks', 'plaid_consent_steps'] as $table) {
            \Illuminate\Support\Facades\DB::table($table)->where('plaid_item_id', $itemId)->delete();
        }
        \Illuminate\Support\Facades\DB::table('plaid_action_memos')
            ->where('plaid_item_id', $itemId)
            ->where('action', 'liabilities')
            ->delete();
        \Illuminate\Support\Facades\DB::table('plaid_product_refusals')->where('user_id', $item->user_id)->delete();
    }

    /** Run `plaid:check-liabilities` through Artisan, assert it exits 0 and return the exit code. */
    protected function runLiabilityCheck(): int
    {
        $exit = \Illuminate\Support\Facades\Artisan::call('plaid:check-liabilities');
        $this->assertSame(0, $exit, 'plaid:check-liabilities exits 0, whatever Plaid answered');

        return $exit;
    }

    /**
     * Put one link in the state the investments migration leaves a link that
     * already existed in: `consented_products` reads 'transactions', the
     * owner's institution row for the link reads `supports_investments` null,
     * and no investment-account, receipt, transaction, check, consent-step,
     * `investments` memo or `investments` product-refusal row exists for the
     * link or its owner, and the owner has no owner lock or security row.
     *
     * The helper asserts that it found state to remove (the link had some),
     * unless the caller passes `allowEmpty: true` for a link that has none.
     */
    protected function predateInvestments(string $itemId, bool $allowEmpty = false): void
    {
        $item = \Illuminate\Support\Facades\DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($item, "predateInvestments: link {$itemId} does not exist");

        \Illuminate\Support\Facades\DB::table('plaid_items')
            ->where('id', $itemId)
            ->update(['consented_products' => 'transactions', 'consented_products_at' => null]);

        if ($item->institution_id !== null) {
            \Illuminate\Support\Facades\DB::table('plaid_institutions')
                ->where('user_id', $item->user_id)
                ->where('institution_id', $item->institution_id)
                ->update(['supports_investments' => null]);
        }

        $removed = 0;
        foreach (['plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions', 'plaid_investment_checks', 'plaid_consent_steps'] as $table) {
            $query = \Illuminate\Support\Facades\DB::table($table)->where('plaid_item_id', $itemId);
            if ($table === 'plaid_consent_steps') {
                $query->where('product', 'investments');
            }
            $removed += $query->delete();
        }
        $removed += \Illuminate\Support\Facades\DB::table('plaid_action_memos')
            ->where('plaid_item_id', $itemId)
            ->where('action', 'investments')
            ->delete();
        $removed += \Illuminate\Support\Facades\DB::table('plaid_product_refusals')
            ->where('user_id', $item->user_id)
            ->whereIn('product', ['investments', 'investments:inferred'])
            ->delete();
        // The owner's lock and securities are removed too, but they belong to the owner, not to this link, so they do not count as state it had.
        \Illuminate\Support\Facades\DB::table('plaid_investment_owner_locks')->where('user_id', $item->user_id)->delete();
        \Illuminate\Support\Facades\DB::table('plaid_securities')->where('user_id', $item->user_id)->delete();

        if (!$allowEmpty) {
            $this->assertGreaterThan(0, $removed, "predateInvestments: link {$itemId} had no investment state to remove; pass allowEmpty: true for a link without any");
        }
    }

    /** Run `plaid:check-investments` through Artisan, assert it exits 0 and return the exit code. */
    protected function runInvestmentCheck(): int
    {
        $exit = \Illuminate\Support\Facades\Artisan::call('plaid:check-investments');
        $this->assertSame(0, $exit, 'plaid:check-investments exits 0, whatever Plaid answered');

        return $exit;
    }

    /**
     * Put one link in the state it has when it predates statements (R16): the
     * record without `statements`, `supports_statements` null on the link's
     * institution, no statement rows, check row, download rows, `statements`
     * memo, `statements` consent step or `statements` keys refusal for the
     * owner, and an empty store.
     *
     * The helper asserts that it found state to remove (the link had some),
     * unless the caller passes `allowEmpty: true` for a link that has none.
     */
    protected function predateStatements(string $itemId, bool $allowEmpty = false): void
    {
        $item = \Illuminate\Support\Facades\DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($item, "predateStatements: link {$itemId} does not exist");

        \Illuminate\Support\Facades\DB::table('plaid_items')
            ->where('id', $itemId)
            ->update(['consented_products' => 'transactions', 'consented_products_at' => null]);

        if ($item->institution_id !== null) {
            \Illuminate\Support\Facades\DB::table('plaid_institutions')
                ->where('user_id', $item->user_id)
                ->where('institution_id', $item->institution_id)
                ->update(['supports_statements' => null]);
        }

        $removed = 0;
        // Only this link's documents go: the store is shared by every link of the test.
        $fileNames = \Illuminate\Support\Facades\DB::table('plaid_statement_downloads')
            ->where('plaid_item_id', $itemId)
            ->whereNotNull('file_name')
            ->pluck('file_name')
            ->all();
        foreach (['plaid_statements', 'plaid_statement_downloads', 'plaid_statement_checks', 'plaid_consent_steps'] as $table) {
            $query = \Illuminate\Support\Facades\DB::table($table)->where('plaid_item_id', $itemId);
            if ($table === 'plaid_consent_steps') {
                $query->where('product', 'statements');
            }
            $removed += $query->delete();
        }
        $removed += \Illuminate\Support\Facades\DB::table('plaid_action_memos')
            ->where('plaid_item_id', $itemId)
            ->where('action', 'statements')
            ->delete();
        $removed += \Illuminate\Support\Facades\DB::table('plaid_product_refusals')
            ->where('user_id', $item->user_id)
            ->whereIn('product', ['statements', 'statements:inferred'])
            ->delete();

        $root = (string) config('plaid-integration.statements_path');
        if ($root !== '' && is_dir($root)) {
            foreach ($fileNames as $fileName) {
                $path = $root.'/'.basename((string) $fileName);
                if (is_file($path) && @unlink($path)) {
                    $removed++;
                }
            }
        }

        if (!$allowEmpty) {
            $this->assertGreaterThan(0, $removed, "predateStatements: link {$itemId} had no statements state to remove; pass allowEmpty: true for a link without any");
        }
    }

    /** Run `plaid:check-statements` through Artisan, assert it exits 0 and return the exit code. */
    protected function runStatementCheck(): int
    {
        $exit = \Illuminate\Support\Facades\Artisan::call('plaid:check-statements');
        $this->assertSame(0, $exit, 'plaid:check-statements exits 0, whatever Plaid answered');

        return $exit;
    }

    /**
     * Run the command, then a real worker per queued DownloadStatementJob,
     * again and again until none is queued or $max jobs have run. Returns the
     * number of jobs run.
     */
    protected function runStatementDownloads(int $max = 50): int
    {
        $ran = 0;
        while ($ran < $max) {
            $this->runStatementCheck();

            $queued = \Illuminate\Support\Facades\DB::table('jobs')
                ->where('payload', 'like', '%DownloadStatementJob%')
                ->count();
            if ($queued === 0) {
                break;
            }

            for ($i = 0; $i < $queued && $ran < $max; $i++) {
                $this->workQueueOnce();
                $ran++;
            }
        }

        return $ran;
    }

    /**
     * The consent step as the owner does it: start it (POST /link-token) and,
     * after Link, finish it (POST /items/{id}/repaired), both on the HTTP
     * kernel. Returns the second response. Plaid's answers come from the
     * caller's script.
     */
    protected function completeConsent(User $user, string $itemId, string $product = 'liabilities'): TestResponse
    {
        $this->actingAs($user, 'api')
            ->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product]);

        return $this->actingAs($user, 'api')
            ->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'consent', 'product' => $product]);
    }
}
