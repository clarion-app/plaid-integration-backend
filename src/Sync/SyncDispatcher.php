<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Jobs\DownloadStatementJob;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Statements\StatementStoreLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ONLY way SyncPlaidItemJob is queued (research R2, R5; plan D2, D11):
 * the exchange, the every-minute sweep (readiness polls, retries, interval
 * runs) and, later, refresh and repair all come through request().
 *
 * Under lockForUpdate on the link's sync-state row it refuses a link that is
 * needs_attention, removing or disconnected (`not_syncable`), reports
 * `already_syncing` (the stamps show a sync queued or running, SyncStamps) or
 * stamps sync_requested_at and queues the job after commit. The job never
 * dispatches itself.
 */
class SyncDispatcher
{
    public const QUEUED = 'queued';
    public const ALREADY_SYNCING = 'already_syncing';
    public const MISSING = 'missing';
    public const NOT_SYNCABLE = 'not_syncable';
    public const NOT_PENDING = 'not_pending';
    public const ALREADY_DOWNLOADING = 'already_downloading';
    public const ALREADY_QUEUED = 'already_queued';

    /** How long a queued statement download job counts as pending, in seconds. */
    public const STATEMENT_QUEUED_PENDING_SECONDS = 180;

    /** Stored states no download may be requested in (data-model.md state machine). */
    public const UNSYNCABLE_STATUSES = [
        PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
        PlaidItemSyncState::STATUS_REMOVING,
        PlaidItemSyncState::STATUS_DISCONNECTED,
    ];

    public function request(string $itemId): string
    {
        return DB::transaction(function () use ($itemId) {
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return self::MISSING;
            }
            if (in_array($state->status, self::UNSYNCABLE_STATUSES, true)) {
                return self::NOT_SYNCABLE;
            }

            $now = Carbon::now();
            if (SyncStamps::isSyncing($state, $now)) {
                return self::ALREADY_SYNCING;
            }

            $state->sync_requested_at = $now;
            $state->save();

            SyncPlaidItemJob::dispatch($itemId)->afterCommit();

            return self::QUEUED;
        });
    }

    /**
     * Start the one-time detail re-download of an earlier link: the only code
     * that resets a cursor. Clearing readiness_deadline lets a NOT_READY
     * answer open a fresh readiness window instead of failing the link on its
     * long-past link-time deadline.
     */
    public function requestDetailBackfill(string $itemId): string
    {
        return DB::transaction(function () use ($itemId) {
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return self::MISSING;
            }
            if (in_array($state->status, self::UNSYNCABLE_STATUSES, true)) {
                return self::NOT_SYNCABLE;
            }

            $now = Carbon::now();
            if (SyncStamps::isSyncing($state, $now)) {
                return self::ALREADY_SYNCING;
            }
            if ($state->detail_backfill !== 'pending') {
                return self::NOT_PENDING;
            }

            $state->cursor = null;
            $state->readiness_deadline = null;
            $state->detail_backfill = 'running';
            $state->detail_backfill_started_at = $now;
            $state->sync_requested_at = $now;
            $state->save();

            SyncPlaidItemJob::dispatch($itemId)->afterCommit();

            return self::QUEUED;
        });
    }

    /**
     * Queue the download of one statement document of a link: the only code
     * that queues DownloadStatementJob, and at most one such job is queued or
     * running on the node. Under the link's sync-state lock and its check row
     * it refuses a link that cannot download (`not_syncable`) or whose
     * download is running (`already_downloading`); then, under the queue lock
     * and before its node-wide plain read, it refuses (`already_queued`) while
     * any link of the node has a job queued within 180 seconds or a download
     * running. Otherwise it marks this link queued and queues the job after
     * commit. The job never queues itself.
     */
    public function requestStatementDownload(string $itemId): string
    {
        return DB::transaction(function () use ($itemId) {
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return self::MISSING;
            }
            if (in_array($state->status, self::UNSYNCABLE_STATUSES, true)) {
                return self::NOT_SYNCABLE;
            }

            $now = Carbon::now()->startOfSecond();

            // Insert first, then lock.
            PlaidStatementCheck::insertOrIgnore([[
                'id'            => (string) Str::uuid(),
                'plaid_item_id' => $itemId,
                'state'         => 'idle',
                'created_at'    => $now,
                'updated_at'    => $now,
            ]]);
            $check = PlaidStatementCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($check === null) {
                return self::MISSING;
            }

            if ($check->download_attempt_id !== null && StatementDownloadClaims::inProgress($check->download_started_at, $now)) {
                return self::ALREADY_DOWNLOADING;
            }

            // One upsert takes the queue lock before the first plain read of the node.
            app(StatementStoreLock::class)->acquireQueue($now);

            // A link the download claim would refuse for the rules the candidate query cannot
            // express (the bank permission has run out, the keys changed, the product was
            // withdrawn) never takes the node's one download slot, or it would hold the slot
            // from every link behind it. Read after the queue lock, which comes before any plain read.
            if ($this->statementsRefused($itemId, $state, $now)) {
                return self::NOT_SYNCABLE;
            }

            $pending = $now->copy()->subSeconds(self::STATEMENT_QUEUED_PENDING_SECONDS);
            $running = $now->copy()->subSeconds(StatementDownloadClaims::inProgressBound());
            $busy = DB::table('plaid_statement_checks')
                ->where(fn ($q) => $q
                    ->where('download_queued_at', '>=', $pending)
                    ->orWhere(fn ($b) => $b->whereNotNull('download_attempt_id')->where('download_started_at', '>', $running)))
                ->exists();
            if ($busy) {
                return self::ALREADY_QUEUED;
            }

            $check->forceFill(['download_queued_at' => $now])->save();

            DownloadStatementJob::dispatch($itemId)->afterCommit();

            return self::QUEUED;
        });
    }

    /** The claim's own eligibility rules, from plain reads under the link's sync-state lock. */
    private function statementsRefused(string $itemId, PlaidItemSyncState $state, Carbon $now): bool
    {
        $item = PlaidItem::find($itemId);
        if ($item === null) {
            return true;
        }
        $credential = PlaidCredential::where('user_id', (string) $item->user_id)->first();
        $keysChanged = LinkAvailability::keysChangedAgainst($item, LinkAvailability::fingerprintOf($credential));
        $accounts = PlaidAccount::where('plaid_item_id', $itemId)->get();

        return $credential === null
            || StatementEligibility::refusal($item, $state, $keysChanged, true, StatementAccounts::hasAny($accounts), $now) !== null;
    }
}
