<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;

/**
 * An item error (T070, research R5; spec 142 R8): needs_attention with the
 * code (or transactions_unavailable) as attention_reason, or disconnected when
 * the access token no longer works. Nothing is retried: next_retry_at is
 * cleared and the sweep skips both states until the user repairs or removes
 * the link. The cursor and stored rows are kept (FR-021, FR-023).
 * A disconnect also force-deletes the dead access token.
 *
 * Moved unchanged from SyncPlaidItemJob::recordItemError(). The caller holds
 * the row's lock and saves it.
 */
class LinkErrorRecorder
{
    public function apply(PlaidItemSyncState $locked, PlaidError $e, string $outcome): void
    {
        $state = $locked;
        $error = $e;

        $state->status = $outcome === ErrorCatalog::OUTCOME_DISCONNECT
            ? PlaidItemSyncState::STATUS_DISCONNECTED
            : PlaidItemSyncState::STATUS_NEEDS_ATTENTION;
        $state->attention_reason = ErrorCatalog::attentionReason($error);
        $state->last_error_code = $error->errorCode;
        $state->last_error_message = ErrorCatalog::message($error);
        $state->retry_count = 0;
        $state->next_retry_at = null;

        if ($outcome === ErrorCatalog::OUTCOME_DISCONNECT) {
            // Plaid reports the token dead: it is force-deleted here, inside
            // the locked state write (data-model.md PlaidItemSecret, FR-025).
            // disconnected_at stays null (it marks a removal by the user), and
            // the link stays removable; with no token left, its removal makes
            // no Plaid call.
            foreach (PlaidItemSecret::withTrashed()->where('plaid_item_id', $state->plaid_item_id)->get() as $secret) {
                $secret->forceDelete();
            }
        }
    }
}
