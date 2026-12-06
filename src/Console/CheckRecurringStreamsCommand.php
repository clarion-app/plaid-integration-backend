<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\RecurringCheckClaims;
use ClarionApp\PlaidIntegration\Sync\RecurringStreamWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks Plaid for each eligible link's recurring streams (spec 143 research
 * R2, R4), a few at a time.
 *
 * A candidate is claimed first, in a short transaction that also moves its
 * interval gate forward, then Plaid is called OUTSIDE any transaction, then
 * the answer is recorded in a second one. Two overlapping runs therefore
 * never call twice for one link, and a failing link is retried at the normal
 * cadence, never in a storm. This command is the only caller of
 * PlaidClient::getRecurringStreams(). It queues nothing and never calls
 * SyncDispatcher: the sweep stays the only way a download starts.
 *
 * A run stops at recurring_calls_per_run calls or after recurring_run_seconds.
 * Always returns SUCCESS.
 */
class CheckRecurringStreamsCommand extends Command
{
    protected $signature = 'plaid:check-recurring';

    protected $description = 'Ask Plaid for the recurring payments of each link';

    /** @var array<string, ?PlaidCredential> */
    private array $credentials = [];

    private int $calls = 0;

    private Carbon $deadline;

    public function handle(PlaidClientFactory $factory, RecurringCheckClaims $claims, RecurringStreamWriter $writer): int
    {
        $this->credentials = [];
        $this->calls = 0;
        $cap = max(1, (int) config('plaid-integration.recurring_calls_per_run', 10));
        $this->deadline = Carbon::now()->addSeconds((int) config('plaid-integration.recurring_run_seconds', 45));

        try {
            $ids = $this->candidates(Carbon::now());
        } catch (Throwable $e) {
            Log::warning('plaid-integration: recurring check run stopped: '.get_class($e));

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
                $this->calls++;
                $this->requestAndRecord($factory, $writer, $id, $claim);
            } catch (Throwable $e) {
                Log::warning('plaid-integration: recurring check of item '.$id.' failed: '.get_class($e));
            }
        }

        return self::SUCCESS;
    }

    /**
     * The one statement that finds the links worth a claim: the part of the
     * due rule SQL can express (R4). The claim re-checks everything under
     * its locks, so this only limits work.
     *
     * @return list<string> link ids, never-asked first, then oldest request, oldest link
     */
    private function candidates(Carbon $now): array
    {
        $gate = $now->copy()->startOfSecond()->subSeconds(RecurringCheckClaims::intervalSeconds());

        $daily = $now->copy()->startOfSecond()->subSeconds(RecurringCheckClaims::dailySeconds());

        return DB::table('plaid_items as i')
            ->join('plaid_item_sync_states as s', 's.plaid_item_id', '=', 'i.id')
            ->leftJoin('plaid_recurring_checks as c', 'c.plaid_item_id', '=', 'i.id')
            ->leftJoin('plaid_action_memos as m', fn ($j) => $j->on('m.plaid_item_id', '=', 'i.id')
                ->where('m.action', '=', OnDemandCatalog::ACTION_RECURRING_STREAMS))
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
            // No live "not available" memo.
            ->where(fn ($q) => $q->whereNull('m.retry_at')->orWhere('m.retry_at', '<=', $now->copy()->startOfSecond()))
            // The interval gate: never requested, or more than the interval ago.
            ->where(fn ($q) => $q->whereNull('c.requested_at')->orWhere('c.requested_at', '<', $gate))
            // Owed: a never received (not waiting on a later download), b
            // changed since, d daily.
            ->where(fn ($q) => $q
                ->where(fn ($a) => $a->whereNull('c.received_at')
                    ->where(fn ($o) => $o->whereNull('c.outcome')->orWhere('c.outcome', '!=', 'not_ready')))
                ->orWhereColumn('s.transactions_change_seq', '>', DB::raw('COALESCE(c.seen_change_seq, 0)'))
                ->orWhere(fn ($n) => $n->where('c.outcome', 'not_ready')->whereColumn('s.last_success_at', '>', 'c.requested_at'))
                ->orWhereNull('c.requested_at')
                ->orWhere('c.requested_at', '<=', $daily))
            ->orderByRaw('CASE WHEN c.requested_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('c.requested_at')
            ->orderBy('i.created_at')
            ->orderBy('i.id')
            ->pluck('i.id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /** The Plaid call, outside any transaction, then the record. */
    private function requestAndRecord(PlaidClientFactory $factory, RecurringStreamWriter $writer, string $itemId, \ClarionApp\PlaidIntegration\Sync\RecurringClaim $claim): void
    {
        $answer = null;
        $error = null;

        try {
            $answer = $factory->forRecurringStreams($claim->credential)->getRecurringStreams($claim->accessToken());
        } catch (PlaidError $e) {
            $error = $e;
            Log::warning('plaid-integration: recurring check of item '.$itemId.' failed: '.$e->errorCode);
        } catch (Throwable $e) {
            $error = new PlaidError(errorCode: PlaidError::CODE_UNKNOWN);
            Log::warning('plaid-integration: recurring check of item '.$itemId.' failed: '.get_class($e));
        }

        $writer->record($itemId, $claim->attemptId, $answer, $error, Carbon::now());
    }

    private function credential(string $userId): ?PlaidCredential
    {
        if (!array_key_exists($userId, $this->credentials)) {
            $this->credentials[$userId] = PlaidCredential::where('user_id', $userId)->first();
        }

        return $this->credentials[$userId];
    }
}
