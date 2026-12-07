<?php

namespace ClarionApp\PlaidIntegration\Jobs;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentReceipt;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentTransaction;
use ClarionApp\PlaidIntegration\Models\PlaidLiability;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\InvestmentOwnerLock;
use ClarionApp\PlaidIntegration\Sync\ItemStatusBroadcast;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use ClarionApp\PlaidIntegration\Sync\SecurityCleanup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Revokes a link at Plaid and finishes its removal (data-model.md §Removal
 * semantics, research R5; FR-024 to FR-026).
 *
 * - Queued by DELETE /items/{id} and, for a pending revoke, by the
 *   every-minute sweep once next_retry_at is due. Its only payload is the
 *   item id. It never dispatches itself.
 * - ShouldBeUnique by item id (uniqueFor = lock_seconds, so a killed worker
 *   cannot block later retries forever); $tries = 1.
 * - It does NOT take the download's `plaid-sync` cache lock: a running
 *   download must not delay the removal. The sync-state row lock is what
 *   orders the two (R5).
 *
 * Revoke:
 * - no access token left (already revoked, or Plaid reported it dead): no
 *   Plaid call, finish, revoke_unconfirmed unchanged;
 * - no keys or mismatched keys (LinkAvailability): no Plaid call, finish
 *   with revoke_unconfirmed = true;
 * - /item/remove ok, INVALID_ACCESS_TOKEN or ITEM_NOT_FOUND: revoked, finish;
 * - any other failure: stay `removing`, keep the token, write next_retry_at
 *   from retry_ladder_minutes (repeating the schedule) for the sweep; once
 *   revoke_give_up_hours have passed since removal_requested_at, finish with
 *   revoke_unconfirmed = true.
 *
 * Finish (one transaction, under lockForUpdate on the sync-state row): the
 * secret is force-deleted, disconnected_at is set (bridged), and the stored
 * status becomes `disconnected`. With keep_data = false the link, its
 * accounts, its transactions and its recurring streams and liabilities are then soft-deleted through the models, so
 * the bridge publishes each delete.
 */
class RemovePlaidItemJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $uniqueFor;

    public function __construct(public readonly string $itemId)
    {
        $this->uniqueFor = (int) config('plaid-integration.lock_seconds');
        $this->onQueue((string) config('plaid-integration.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return $this->itemId;
    }

    public function handle(PlaidClientFactory $factory): void
    {
        $item = PlaidItem::find($this->itemId);
        if ($item === null) {
            return;
        }

        $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->first();
        if ($state === null || $state->status !== PlaidItemSyncState::STATUS_REMOVING) {
            return;
        }

        $secret = PlaidItemSecret::where('plaid_item_id', $item->id)->first();
        $accessToken = $secret?->access_token;
        if (!is_string($accessToken) || $accessToken === '') {
            // Nothing left to revoke: an earlier removal revoked it, or Plaid
            // already reported the token invalid (which counts as revoked).
            $this->finish($item, null);

            return;
        }

        $credential = PlaidCredential::where('user_id', (string) $item->user_id)->first();
        if ($credential === null || LinkAvailability::keysChanged($item, $credential)) {
            // /item/remove needs the keys that made the link (R5, finding H2).
            $this->finish($item, true);

            return;
        }

        try {
            $factory->forCredential($credential)->removeItem($accessToken);
        } catch (PlaidError $e) {
            if (ErrorCatalog::outcome($e) === ErrorCatalog::OUTCOME_DISCONNECT) {
                $this->finish($item, false); // the token no longer works: revoked

                return;
            }
            $this->recordTransientFailure($item, $e->errorCode);

            return;
        } catch (Throwable $e) {
            // Not a Plaid answer. The removal must still end (FR-025), so it
            // is retried like a transient failure. Only the class is logged:
            // a message could carry request details.
            Log::warning('plaid-integration: revoke failed unexpectedly', [
                'item_id'   => $item->id,
                'exception' => get_class($e),
            ]);
            $this->recordTransientFailure($item, 'unknown');

            return;
        }

        $this->finish($item, false);
    }

    /**
     * A revoke that did not get through: retry later, or give up once
     * revoke_give_up_hours have passed since the removal was requested.
     */
    private function recordTransientFailure(PlaidItem $item, string $errorCode): void
    {
        $giveUp = DB::transaction(function () use ($item, $errorCode) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            if ($state === null || $state->status !== PlaidItemSyncState::STATUS_REMOVING) {
                return false;
            }

            $now = Carbon::now();
            $requestedAt = $state->removal_requested_at ?? $now;
            $giveUpAt = $requestedAt->copy()->addHours((int) config('plaid-integration.revoke_give_up_hours', 24));
            if (!$now->lessThan($giveUpAt)) {
                return true;
            }

            $failures = min(255, (int) $state->retry_count + 1);
            $state->retry_count = $failures;
            $state->last_error_code = $errorCode;
            $state->next_retry_at = $now->copy()->addMinutes(self::retryDelayMinutes($failures));
            $state->save();

            return false;
        });

        if ($giveUp) {
            $this->finish($item, true);
        }
    }

    /** The retry schedule, repeated: a revoke keeps being retried until it is given up. */
    private static function retryDelayMinutes(int $failures): int
    {
        $ladder = array_values(array_map('intval', (array) config('plaid-integration.retry_ladder_minutes', [1])));
        if ($ladder === []) {
            $ladder = [1];
        }

        return max(1, $ladder[($failures - 1) % count($ladder)]);
    }

    /**
     * Finish the removal per the stored keep_data choice.
     *
     * @param bool|null $unconfirmed true when the token is dropped without
     *                               Plaid confirming the revoke, false when
     *                               Plaid confirmed it, null to leave the
     *                               stored flag as it is (nothing to revoke)
     */
    private function finish(PlaidItem $item, ?bool $unconfirmed): void
    {
        $fileNames = [];
        $finished = DB::transaction(function () use ($item, $unconfirmed, &$fileNames) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            if ($state === null || $state->status !== PlaidItemSyncState::STATUS_REMOVING) {
                return false;
            }

            // The link downloads no more: its queued mark and any claim go (the check
            // row is locked after the sync state, as every writer does).
            DB::table('plaid_statement_checks')->where('plaid_item_id', $item->id)->update([
                'download_attempt_id'   => null,
                'download_statement_id' => null,
                'download_started_at'   => null,
                'download_queued_at'    => null,
            ]);

            if ($state->removal_keep_data === false) {
                // Serialises this removal with every investment check of the
                // owner; taken before the first plain read of the transaction.
                (new InvestmentOwnerLock())->acquire((string) $item->user_id, Carbon::now());
            }

            foreach (PlaidItemSecret::withTrashed()->where('plaid_item_id', $item->id)->get() as $secret) {
                $secret->forceDelete();
            }

            $item = PlaidItem::whereKey($item->id)->first();
            if ($item === null) {
                return false;
            }
            if ($item->disconnected_at === null) {
                $item->disconnected_at = Carbon::now();
                $item->save();
            }

            if ($state->removal_keep_data === false) {
                $accountIds = PlaidAccount::withTrashed()->where('plaid_item_id', $item->id)->pluck('id')->all();
                foreach (PlaidTransaction::whereIn('plaid_account_id', $accountIds)->get() as $transaction) {
                    $transaction->delete();
                }
                foreach (PlaidAccount::where('plaid_item_id', $item->id)->get() as $account) {
                    $account->delete();
                }
                foreach (PlaidRecurringStream::where('plaid_item_id', $item->id)->get() as $stream) {
                    $stream->delete();
                }
                foreach (PlaidLiability::where('plaid_item_id', $item->id)->get() as $liability) {
                    $liability->delete();
                }
                foreach (PlaidInvestmentTransaction::where('plaid_item_id', $item->id)->get() as $row) {
                    $row->delete();
                }
                foreach (PlaidInvestmentAccount::where('plaid_item_id', $item->id)->get() as $row) {
                    $row->delete();
                }
                foreach (PlaidInvestmentReceipt::where('plaid_item_id', $item->id)->get() as $row) {
                    $row->delete();
                }
                foreach (PlaidStatement::where('plaid_item_id', $item->id)->get() as $row) {
                    $row->delete();
                }
                $fileNames = DB::table('plaid_statement_downloads')
                    ->where('plaid_item_id', $item->id)
                    ->whereNotNull('file_name')
                    ->pluck('file_name')
                    ->all();
                DB::table('plaid_statement_downloads')->where('plaid_item_id', $item->id)->delete();
                (new SecurityCleanup())->forOwner((string) $item->user_id);
                $item->delete();
            }

            $state->status = PlaidItemSyncState::STATUS_DISCONNECTED;
            if ($unconfirmed !== null) {
                $state->revoke_unconfirmed = $unconfirmed;
            }
            $state->retry_count = 0;
            $state->next_retry_at = null;
            $state->last_error_code = null;
            $state->last_error_message = null;
            $state->save();

            return true;
        });

        if ($finished && $fileNames !== []) {
            // After the commit: a rolled-back removal must lose no file.
            try {
                app(StatementStore::class)->delete($fileNames);
            } catch (Throwable $e) {
                Log::warning('Statement files of a removed link could not all be deleted.');
            }
        }

        if ($finished) {
            $fresh = PlaidItem::withTrashed()->whereKey($item->id)->with(['syncState', 'accounts'])->first();
            if ($fresh !== null) {
                ItemStatusBroadcast::send($fresh);
            }
        }
    }
}
