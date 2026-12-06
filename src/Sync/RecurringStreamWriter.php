<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Brings stored streams in line with Plaid's answer (spec 143 research R5,
 * contracts/recurring-checks.md §Record), in one transaction: sync state,
 * then the check row, then the streams, then the link. The Plaid call is
 * already over; nothing here makes an HTTP call.
 *
 * Streams are saved only from instances that never load a relation (the
 * bridge publishes toArray()); the link is saved from a fresh locked
 * instance for the same reason. Unchanged streams are not saved, so an
 * unchanged answer publishes nothing.
 *
 * The memo is written last (R8 exception): only the classification of
 * Plaid's answer says whether to remember or forget it.
 */
final class RecurringStreamWriter
{
    private const DECIMALS = ['average_amount', 'last_amount'];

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
            RecurringBroadcast::send($userId, $itemId);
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
        $check = PlaidRecurringCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        if ($check === null || $check->attempt_id !== $attemptId || $check->state !== 'requesting') {
            return null;
        }

        // 2. The link is going or gone: nothing else is written.
        $item = PlaidItem::withTrashed()->find($itemId);
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null) {
            $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

            return (string) $check->user_id;
        }

        if ($error !== null) {
            $this->failure($item, $state, $check, $error, $now);

            return (string) $item->user_id;
        }

        $streams = $answer === null ? null : RecurringAnswer::parse($answer, (string) $item->user_id);
        if ($streams === null) {
            $this->fail($check, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_RECURRING_STREAMS], PlaidError::CODE_SERVER);

            return (string) $item->user_id;
        }

        // 3. Success.
        $this->apply($item, $streams, $now);

        $fresh = PlaidItem::query()->whereKey($itemId)->lockForUpdate()->first();
        if ($fresh !== null) {
            $fresh->recurring_received_at = $now;
            $fresh->save();
        }

        $check->forceFill([
            'state'           => 'idle',
            'outcome'         => 'ok',
            'message'         => null,
            'last_error_code' => null,
            'received_at'     => $now,
            'seen_change_seq' => (int) $check->claimed_change_seq,
        ])->save();
        ActionMemos::forget($itemId, OnDemandCatalog::ACTION_RECURRING_STREAMS);

        return (string) $item->user_id;
    }

    /** R5 step 4. Stored streams are never touched; the memo is written last. */
    private function failure(PlaidItem $item, PlaidItemSyncState $state, PlaidRecurringCheck $check, PlaidError $error, Carbon $now): void
    {
        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_RECURRING_STREAMS);
        $code = $error->errorCode;

        switch ($class['kind']) {
            case OnDemandCatalog::KIND_NOT_READY:
                $check->forceFill([
                    'state'           => 'idle',
                    'outcome'         => 'not_ready',
                    'message'         => $class['message'],
                    'last_error_code' => $code,
                    'seen_change_seq' => (int) $check->claimed_change_seq,
                ])->save();
                break;
            case OnDemandCatalog::KIND_UNAVAILABLE:
                $check->forceFill([
                    'state'           => 'idle',
                    'outcome'         => 'unavailable',
                    'message'         => $class['message'],
                    'last_error_code' => $code,
                ])->save();
                $claimedAt = $check->requested_at ?? $now;
                ActionMemos::remember(
                    $item,
                    (string) $item->user_id,
                    OnDemandCatalog::ACTION_RECURRING_STREAMS,
                    $class,
                    $code,
                    $now,
                    $claimedAt->copy()->startOfSecond()
                        ->addHours((int) config('plaid-integration.recurring_unavailable_hours', 24))
                        ->addSecond(),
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

    private function fail(PlaidRecurringCheck $check, string $message, string $code): void
    {
        $check->forceFill([
            'state'           => 'idle',
            'outcome'         => 'failed',
            'message'         => $message,
            'last_error_code' => $code,
        ])->save();
    }

    /** @param array<string, array<string, mixed>> $streams keyed by Plaid stream id */
    private function apply(PlaidItem $item, array $streams, Carbon $now): void
    {
        $userId = (string) $item->user_id;
        $ids = [];
        foreach ($streams as $plaidId => $value) {
            $ids[$plaidId] = DeterministicId::recurringStream($userId, (string) $plaidId);
        }

        // No locking read: the sync-state lock held here already serialises
        // every writer of this link's streams. A FOR UPDATE on ids that do not
        // exist yet would take gap locks, and two links inserting their new
        // streams into one gap would then deadlock (spec 143 reconciliation).
        $existing = $ids === [] ? collect() : PlaidRecurringStream::withTrashed()
            ->where('user_id', $userId)
            ->whereIn('id', array_values($ids))
            ->get()
            ->keyBy('id');

        foreach ($streams as $plaidId => $value) {
            $id = $ids[$plaidId];
            $stream = $existing->get($id);
            if ($stream === null) {
                $stream = new PlaidRecurringStream();
                $stream->id = $id;
            }

            ChangeWriter::assign($stream, $value + [
                'user_id'       => $userId,
                'plaid_item_id' => (string) $item->id,
            ], self::DECIMALS);

            if ($value['plaid_is_active'] === false || $value['plaid_status'] === 'TOMBSTONED') {
                if ($stream->ended_at === null) {
                    $stream->ended_at = $now;
                }
                $stream->end_reason = 'inactive';
            } else {
                $stream->ended_at = null;
                $stream->end_reason = null;
            }

            if ($stream->trashed()) {
                $stream->deleted_at = null;
            }

            ChangeWriter::saveIfChanged($stream);
        }

        // Vanished: a live stream of this link the answer no longer carries.
        // Queried by link id; values and membership are kept. No locking
        // read: the sync-state lock held here already serialises every writer
        // of this link's streams, and a range lock on the link index deadlocks
        // two links' records (and MariaDB refuses a locking read of a row this
        // transaction just changed, error 1020).
        $vanished = PlaidRecurringStream::query()
            ->where('plaid_item_id', (string) $item->id)
            ->whereNotIn('id', array_values($ids))
            ->whereNull('ended_at')
            ->get();
        foreach ($vanished as $stream) {
            $stream->ended_at = $now;
            $stream->end_reason = 'vanished';
            ChangeWriter::saveIfChanged($stream);
        }
    }
}
