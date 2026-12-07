<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Statements\StatementAnswer;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use ClarionApp\PlaidIntegration\Sync\ConsentedProducts;
use ClarionApp\PlaidIntegration\Sync\StatementAccounts;
use ClarionApp\PlaidIntegration\Sync\StatementCheckClaim;
use ClarionApp\PlaidIntegration\Sync\StatementCheckClaims;
use ClarionApp\PlaidIntegration\Sync\StatementCheckWriter;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Three steps. First it deletes the store's orphaned files. Then it asks
 * Plaid which statements each eligible link has, a few links at a time. Last
 * it asks the dispatcher to queue the download of one waiting document, for
 * the first link that has one due.
 *
 * A candidate is claimed first, in a short transaction that also moves its
 * interval gate and its daily window forward, then Plaid is called OUTSIDE
 * any transaction, then the answer is recorded in short transactions of its
 * own. Two overlapping runs therefore never call twice for one link, and a
 * failing link is retried at the normal cadence, never in a storm. This
 * command is the only caller of PlaidClient::listStatements(). Downloads,
 * Refresh, bank fetches, the screens, the consent step and the assistant
 * never cause a statements request. Downloads are queued only through
 * SyncDispatcher::requestStatementDownload().
 *
 * A run stops at statements_calls_per_run calls or after
 * statements_run_seconds. Every failure is logged with the link id and an
 * error code or exception class only. Always returns SUCCESS.
 */
class CheckStatementsCommand extends Command
{
    protected $signature = 'plaid:check-statements';

    protected $description = 'Ask Plaid which statements each link has';

    /** @var array<string, ?PlaidCredential> */
    private array $credentials = [];

    private int $calls = 0;

    private Carbon $deadline;

    public function handle(PlaidClientFactory $factory, StatementCheckClaims $claims, StatementCheckWriter $writer, StatementStore $store, SyncDispatcher $dispatcher): int
    {
        $this->credentials = [];
        $this->calls = 0;
        $cap = max(1, (int) config('plaid-integration.statements_calls_per_run', 20));
        $this->deadline = Carbon::now()->addSeconds((int) config('plaid-integration.statements_run_seconds', 45));

        // Step 1: files no download row names.
        try {
            $store->sweepOrphans(Carbon::now());
        } catch (Throwable $e) {
            Log::warning('plaid-integration: statements orphan sweep failed: '.get_class($e));
        }

        // Step 2: the lists.
        try {
            $ids = $this->candidates(Carbon::now());
        } catch (Throwable $e) {
            Log::warning('plaid-integration: statements check run stopped: '.get_class($e));
            $this->requestDownload($dispatcher);

            return self::SUCCESS;
        }

        foreach ($ids as $id) {
            if ($this->calls >= $cap || Carbon::now()->gte($this->deadline)) {
                break;
            }

            try {
                $claim = $claims->claim($id, Carbon::now(), fn (string $userId) => $this->credential($userId));
                if ($claim === null) {
                    continue;
                }
                $created = $this->requestAndRecord($factory, $claims, $writer, $id, $claim);
                // A list that reported a new waiting statement asks for its download at once.
                if ($created) {
                    $this->askForDownload($dispatcher, $id);
                }
            } catch (Throwable $e) {
                Log::warning('plaid-integration: statements check of item '.$id.' failed: '.get_class($e));
            }
        }

        // Step 3: one download, when none is queued or running on the node.
        $this->requestDownload($dispatcher);

        return self::SUCCESS;
    }

    /** Ask for the download of the first link that has a document due. */
    private function requestDownload(SyncDispatcher $dispatcher): void
    {
        try {
            foreach ($this->downloadCandidates(Carbon::now()) as $id) {
                $answer = $this->askForDownload($dispatcher, $id);
                if ($answer === SyncDispatcher::QUEUED || $answer === SyncDispatcher::ALREADY_QUEUED) {
                    return;
                }
            }
        } catch (Throwable $e) {
            Log::warning('plaid-integration: statement download request failed: '.get_class($e));
        }
    }

    private function askForDownload(SyncDispatcher $dispatcher, string $itemId): ?string
    {
        try {
            return $dispatcher->requestStatementDownload($itemId);
        } catch (Throwable $e) {
            Log::warning('plaid-integration: statement download of item '.$itemId.' not requested: '.get_class($e));

            return null;
        }
    }

    /**
     * The links with a waiting document that is due, the part of the claim's
     * rules SQL can express: the link that downloaded least recently first, so
     * several links share the one download slot. The claim re-checks everything.
     *
     * @return list<string>
     */
    private function downloadCandidates(Carbon $now): array
    {
        $at = $now->copy()->startOfSecond();

        return DB::table('plaid_items as i')
            ->join('plaid_item_sync_states as s', 's.plaid_item_id', '=', 'i.id')
            ->leftJoin('plaid_consent_steps as g', fn ($join) => $join
                ->on('g.plaid_item_id', '=', 'i.id')
                ->where('g.product', '=', 'statements')
                ->where('g.outcome', '=', 'granted'))
            ->leftJoin('plaid_action_memos as m', fn ($join) => $join
                ->on('m.plaid_item_id', '=', 'i.id')
                ->where('m.action', '=', 'statements'))
            ->whereNull('i.deleted_at')
            ->whereNull('i.disconnected_at')
            ->whereIn('s.status', [
                PlaidItemSyncState::STATUS_SYNCING_HISTORY,
                PlaidItemSyncState::STATUS_ACTIVE,
                PlaidItemSyncState::STATUS_FAILED,
            ])
            ->where('s.update_status', ItemResource::HISTORY_COMPLETE)
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('plaid_item_secrets as k')
                ->whereColumn('k.plaid_item_id', 'i.id')
                ->whereNull('k.deleted_at'))
            ->whereRaw(ConsentedProducts::containsSql('i.consented_products', 'statements'))
            ->where(fn ($q) => $q->whereNull('m.id')
                ->orWhereNull('m.retry_at')
                ->orWhere('m.retry_at', '<=', $at)
                ->orWhere(fn ($b) => $b->whereNotNull('g.confirmed_at')
                    ->whereColumn('m.answered_at', '<', 'g.confirmed_at')))
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('plaid_statements as t')
                ->leftJoin('plaid_statement_downloads as d', 'd.statement_id', '=', 't.id')
                ->whereColumn('t.plaid_item_id', 'i.id')
                ->whereNull('t.deleted_at')
                ->where('t.document_state', 'waiting')
                ->where(fn ($w) => $w->whereNull('d.statement_id')
                    ->orWhereNull('d.outcome')
                    ->orWhere('d.next_attempt_at', '<=', $at)))
            ->orderByRaw('(SELECT MAX(l.last_attempt_at) FROM plaid_statement_downloads l WHERE l.plaid_item_id = i.id) IS NOT NULL')
            ->orderByRaw('(SELECT MAX(l.last_attempt_at) FROM plaid_statement_downloads l WHERE l.plaid_item_id = i.id)')
            ->orderBy('i.created_at')
            ->orderBy('i.id')
            ->limit(20)
            ->pluck('i.id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * The one statement that finds the links worth a claim: the part of the
     * due rule SQL can express, with the same comparisons as the claim. The
     * claim re-checks everything under its locks (and the daily window, which
     * lives in a list), so this only limits work.
     *
     * @return list<string> link ids, never-asked first, then oldest request, oldest link
     */
    private function candidates(Carbon $now): array
    {
        $at = $now->copy()->startOfSecond();
        $gate = $at->copy()->subSeconds(StatementCheckClaims::intervalSeconds());
        $daily = $at->copy()->subSeconds(StatementCheckClaims::dailySeconds());
        $dead = $at->copy()->subSeconds(StatementCheckClaims::inProgressBound());
        $retry = StatementCheckClaims::RETRY_OUTCOMES;

        return DB::table('plaid_items as i')
            ->join('plaid_item_sync_states as s', 's.plaid_item_id', '=', 'i.id')
            ->leftJoin('plaid_statement_checks as c', 'c.plaid_item_id', '=', 'i.id')
            ->leftJoin('plaid_consent_steps as g', fn ($join) => $join
                ->on('g.plaid_item_id', '=', 'i.id')
                ->where('g.product', '=', 'statements')
                ->where('g.outcome', '=', 'granted'))
            ->leftJoin('plaid_action_memos as m', fn ($join) => $join
                ->on('m.plaid_item_id', '=', 'i.id')
                ->where('m.action', '=', 'statements'))
            ->whereNull('i.deleted_at')
            ->whereNull('i.disconnected_at')
            ->whereIn('s.status', [
                PlaidItemSyncState::STATUS_SYNCING_HISTORY,
                PlaidItemSyncState::STATUS_ACTIVE,
                PlaidItemSyncState::STATUS_FAILED,
            ])
            ->where('s.update_status', ItemResource::HISTORY_COMPLETE)
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('plaid_item_secrets as k')
                ->whereColumn('k.plaid_item_id', 'i.id')
                ->whereNull('k.deleted_at'))
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('plaid_accounts as a')
                ->whereColumn('a.plaid_item_id', 'i.id')
                ->where('a.type', StatementAccounts::TYPE))
            ->whereRaw(ConsentedProducts::containsSql('i.consented_products', 'statements'))
            // No live "not available" memo, unless a consent was granted after it was written.
            ->where(fn ($q) => $q->whereNull('m.id')
                ->orWhereNull('m.retry_at')
                ->orWhere('m.retry_at', '<=', $at)
                ->orWhere(fn ($b) => $b->whereNotNull('g.confirmed_at')
                    ->whereColumn('m.answered_at', '<', 'g.confirmed_at')))
            // Not busy: no check in progress, or one that has not moved within its
            // bound, measured from its last progress as the claim does.
            ->where(fn ($q) => $q->whereNull('c.id')
                ->orWhere('c.state', '<>', 'requesting')
                ->orWhere(fn ($b) => $b->whereNull('c.progress_at')->whereNull('c.requested_at'))
                ->orWhereRaw('COALESCE(c.progress_at, c.requested_at) <= ?', [$dead]))
            // The interval gate: never requested, or more than the interval ago.
            ->where(fn ($q) => $q->whereNull('c.requested_at')->orWhere('c.requested_at', '<', $gate))
            // Owed: never completed (a), a consent confirmed since the last request (b), a check that
            // failed or was not ready (c), or the routine check after the daily period (d).
            ->where(fn ($q) => $q->whereNull('c.completed_at')
                ->orWhere('c.completed_at', '<=', $daily)
                ->orWhere(fn ($b) => $b->whereNotNull('g.confirmed_at')
                    ->where(fn ($r) => $r->whereNull('c.requested_at')->orWhereColumn('g.confirmed_at', '>', 'c.requested_at')))
                ->orWhereIn('c.outcome', $retry))
            ->orderByRaw('CASE WHEN c.requested_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('c.requested_at')
            ->orderBy('i.created_at')
            ->orderBy('i.id')
            ->pluck('i.id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /** The list call, counted and outside any transaction, then its record. */
    private function requestAndRecord(PlaidClientFactory $factory, StatementCheckClaims $claims, StatementCheckWriter $writer, string $itemId, StatementCheckClaim $claim): bool
    {
        // The budget ended between the claim and the call: release the claim.
        if (Carbon::now()->gte($this->deadline)) {
            $writer->stop($itemId, $claim->attemptId, Carbon::now());

            return false;
        }

        $answer = null;
        $error = null;

        $this->calls++;
        try {
            $answer = $factory->forStatements($claim->credential)->listStatements($claim->accessToken());
        } catch (PlaidError $e) {
            $error = $e;
            Log::warning('plaid-integration: statements check of item '.$itemId.' failed: '.$e->errorCode);
        } catch (Throwable $e) {
            $error = new PlaidError(errorCode: PlaidError::CODE_UNKNOWN);
            Log::warning('plaid-integration: statements check of item '.$itemId.' failed: '.get_class($e));
        }

        $created = $writer->recordList($itemId, $claim->attemptId, $answer, $error, Carbon::now());

        // The refresh follows a list that succeeded with a valid answer, never a failed or malformed one.
        if ($error === null && $answer !== null && StatementAnswer::parse($answer) !== null && $claim->refreshAllowed) {
            $this->refresh($factory, $claims, $writer, $itemId, $claim);
        }

        return $created;
    }

    /** The refresh call, counted and outside any transaction, then its record. */
    private function refresh(PlaidClientFactory $factory, StatementCheckClaims $claims, StatementCheckWriter $writer, string $itemId, StatementCheckClaim $claim): void
    {
        $cap = max(1, (int) config('plaid-integration.statements_calls_per_run', 20));
        if ($this->calls >= $cap || Carbon::now()->gte($this->deadline)) {
            return;
        }

        $range = $claims->refreshDue($itemId, Carbon::now());
        if ($range === null) {
            return;
        }

        $answer = null;
        $error = null;

        $this->calls++;
        try {
            $answer = $factory->forStatementRefresh($claim->credential)
                ->refreshStatements($claim->accessToken(), $range['start'], $range['end']);
        } catch (PlaidError $e) {
            $error = $e;
            Log::warning('plaid-integration: statements refresh of item '.$itemId.' failed: '.$e->errorCode);
        } catch (Throwable $e) {
            $error = new PlaidError(errorCode: PlaidError::CODE_UNKNOWN);
            Log::warning('plaid-integration: statements refresh of item '.$itemId.' failed: '.get_class($e));
        }

        $writer->recordRefresh($itemId, $claim->attemptId, $answer, $error, Carbon::now());
    }

    private function credential(string $userId): ?PlaidCredential
    {
        if (!array_key_exists($userId, $this->credentials)) {
            $this->credentials[$userId] = PlaidCredential::where('user_id', $userId)->first();
        }

        return $this->credentials[$userId];
    }
}
