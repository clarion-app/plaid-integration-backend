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
 * Not built yet (later phases): vanished marks, the memo and the not-ready,
 * unavailable and link branches of a failure, the broadcast.
 */
final class RecurringStreamWriter
{
    private const DECIMALS = ['average_amount', 'last_amount'];

    /**
     * @param array|null $answer Plaid's decoded body; null with no error counts as a malformed answer
     */
    public function record(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): void
    {
        $now = $now->copy()->startOfSecond();

        DB::transaction(fn () => $this->write($itemId, $attemptId, $answer, $error, $now));
    }

    private function write(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): void
    {
        // 1. Sync state, then the check row; a stale attempt writes nothing.
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $check = PlaidRecurringCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        if ($check === null || $check->attempt_id !== $attemptId || $check->state !== 'requesting') {
            return;
        }

        // 2. The link is going or gone: nothing else is written.
        $item = PlaidItem::withTrashed()->find($itemId);
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null) {
            $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

            return;
        }

        if ($error !== null) {
            $this->fail($check, OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_RECURRING_STREAMS)['message'], $error->errorCode);

            return;
        }

        $streams = $answer === null ? null : RecurringAnswer::parse($answer, (string) $item->user_id);
        if ($streams === null) {
            $this->fail($check, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_RECURRING_STREAMS], PlaidError::CODE_SERVER);

            return;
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
        if ($streams === []) {
            return;
        }

        $userId = (string) $item->user_id;
        $ids = [];
        foreach ($streams as $plaidId => $value) {
            $ids[$plaidId] = DeterministicId::recurringStream($userId, (string) $plaidId);
        }

        $existing = PlaidRecurringStream::withTrashed()
            ->where('user_id', $userId)
            ->whereIn('id', array_values($ids))
            ->lockForUpdate()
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
    }
}
