<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidLiability;
use ClarionApp\PlaidIntegration\Models\PlaidLiabilityCheck;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Brings stored liability detail in line with Plaid's answer, in one
 * transaction: sync state, then the check row, then the liability rows. The
 * Plaid call is already over; nothing here makes an HTTP call.
 *
 * Rows are saved only from instances that never load a relation (the bridge
 * publishes toArray()). Liability rows are read with plain reads: the
 * sync-state lock held here already serialises every writer of this link's
 * rows, and a locking read of ids that do not exist yet would take gap locks
 * that deadlock two links inserting into the same gap.
 */
final class LiabilityWriter
{
    private const DECIMALS = [
        'last_payment_amount'          => 4,
        'last_statement_balance'       => 4,
        'minimum_payment_amount'       => 4,
        'origination_principal_amount' => 4,
        'outstanding_interest_amount'  => 4,
        'next_monthly_payment'         => 4,
        'past_due_amount'              => 4,
        'current_late_fee'             => 4,
        'escrow_balance'               => 4,
        'interest_rate_percentage'     => 6,
    ];

    private bool $linkErrored = false;

    /**
     * @param array|null $answer Plaid's decoded body; null with no error counts as a malformed answer
     */
    public function record(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): void
    {
        $now = $now->copy()->startOfSecond();

        $this->linkErrored = false;
        $userId = DB::transaction(fn () => $this->write($itemId, $attemptId, $answer, $error, $now));

        // After the commit; a stale record returned null and announces nothing.
        if ($userId !== null) {
            LiabilityBroadcast::send($userId, $itemId);
            if ($this->linkErrored) {
                $fresh = PlaidItem::find($itemId);
                if ($fresh !== null) {
                    ItemStatusBroadcast::send($fresh);
                }
            }
        }
    }

    /** @return ?string the owner's id when something was recorded, null for a stale record */
    private function write(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): ?string
    {
        // 1. Sync state, then the check row; a stale attempt writes nothing.
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $check = PlaidLiabilityCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        if ($check === null || $check->attempt_id !== $attemptId || $check->state !== 'requesting') {
            return null;
        }

        // 2. The link is going or gone: nothing else is written.
        $item = PlaidItem::withTrashed()->find($itemId);
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null) {
            $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

            return $item !== null ? (string) $item->user_id : null;
        }

        if ($error !== null) {
            $this->failure($item, $state, $check, $error, $now);

            return (string) $item->user_id;
        }

        $parsed = $answer === null ? null : LiabilityAnswer::parse($answer, (string) $item->user_id);
        if ($parsed === null) {
            $this->fail($check, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_LIABILITIES], PlaidError::CODE_SERVER);

            return (string) $item->user_id;
        }

        // 3. Success.
        $this->apply($item, $parsed, $now);

        $check->forceFill([
            'state'           => 'idle',
            'outcome'         => 'ok',
            'message'         => null,
            'last_error_code' => null,
            'received_at'     => $now,
        ])->save();
        ActionMemos::forget($itemId, OnDemandCatalog::ACTION_LIABILITIES);

        return (string) $item->user_id;
    }

    /** R5 step 4. Stored liabilities are never touched; the memo is written last. */
    private function failure(PlaidItem $item, PlaidItemSyncState $state, PlaidLiabilityCheck $check, PlaidError $error, Carbon $now): void
    {
        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_LIABILITIES);
        $code = $error->errorCode;

        switch ($class['kind']) {
            case OnDemandCatalog::KIND_NO_ACCOUNTS:
                // Nothing to report is an answer: as a success with no rows.
                $check->forceFill([
                    'state'           => 'idle',
                    'outcome'         => 'no_accounts',
                    'message'         => null,
                    'last_error_code' => null,
                    'received_at'     => $now,
                ])->save();
                ActionMemos::forget((string) $item->id, OnDemandCatalog::ACTION_LIABILITIES);
                break;
            case OnDemandCatalog::KIND_UNAVAILABLE:
                $check->forceFill([
                    'state'           => 'idle',
                    'outcome'         => 'unavailable',
                    'message'         => $class['message'],
                    'last_error_code' => $code,
                ])->save();
                $claimedAt = $check->requested_at ?? $now;
                $hours = OnDemandCatalog::liabilityMemoHours((string) $class['reason']);
                ActionMemos::remember(
                    $item,
                    (string) $item->user_id,
                    OnDemandCatalog::ACTION_LIABILITIES,
                    $class,
                    $code,
                    $now,
                    $claimedAt->copy()->startOfSecond()->addHours($hours)->addSecond(),
                );
                break;
            case OnDemandCatalog::KIND_LINK:
                app(LinkErrorRecorder::class)->apply($state, $error, $class['outcome']);
                $state->save();
                $check->forceFill([
                    'state'           => 'idle',
                    'outcome'         => 'link_error',
                    'message'         => $class['message'],
                    'last_error_code' => $code,
                ])->save();
                $this->linkErrored = true;
                break;
            default: // keys, temporary
                $this->fail($check, $class['message'], $code);
        }
    }

    private function fail(PlaidLiabilityCheck $check, string $message, string $code): void
    {
        $check->forceFill([
            'state'           => 'idle',
            'outcome'         => 'failed',
            'message'         => $message,
            'last_error_code' => $code,
        ])->save();
    }

    /** @param array<string, array<string, mixed>> $parsed value arrays keyed by the account's id */
    private function apply(PlaidItem $item, array $parsed, Carbon $now): void
    {
        $userId = (string) $item->user_id;

        // The link's own accounts, by id: an entry for an account Clarion does
        // not hold is skipped, and no account row is ever created here.
        $accounts = PlaidAccount::where('plaid_item_id', (string) $item->id)
            ->whereIn('id', array_keys($parsed))
            ->get()
            ->keyBy('id');

        $ids = [];
        foreach ($parsed as $accountId => $value) {
            $account = $accounts->get($accountId);
            if ($account !== null) {
                $ids[$accountId] = DeterministicId::liability($userId, (string) $account->plaid_account_id);
            }
        }

        $existing = $ids === [] ? collect() : PlaidLiability::withTrashed()
            ->where('user_id', $userId)
            ->whereIn('id', array_values($ids))
            ->get()
            ->keyBy('id');

        foreach ($ids as $accountId => $id) {
            $row = $existing->get($id);
            if ($row === null) {
                $row = new PlaidLiability();
                $row->id = $id;
            }

            ChangeWriter::assign($row, $parsed[$accountId] + [
                'user_id'          => $userId,
                'plaid_item_id'    => (string) $item->id,
                'plaid_account_id' => $accountId,
                'received_at'      => $now,
            ], self::DECIMALS);

            if ($row->trashed()) {
                $row->deleted_at = null;
            }

            ChangeWriter::saveIfChanged($row);
        }
    }
}
