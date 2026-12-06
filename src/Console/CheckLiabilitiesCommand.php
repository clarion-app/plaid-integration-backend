<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\ConsentedProducts;
use ClarionApp\PlaidIntegration\Sync\LiabilityCheckClaims;
use ClarionApp\PlaidIntegration\Sync\LiabilityClaim;
use ClarionApp\PlaidIntegration\Sync\LiabilityWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks Plaid for each eligible link's liability detail, a few at a time.
 *
 * A candidate is claimed first, in a short transaction that also moves its
 * interval gate and its daily window forward, then Plaid is called OUTSIDE
 * any transaction, then the answer is recorded in a second one. Two
 * overlapping runs therefore never call twice for one link, and a failing
 * link is retried at the normal cadence, never in a storm. This command is
 * the only caller of PlaidClient::getLiabilities(). It queues nothing and
 * never calls SyncDispatcher: downloads, Refresh and the screens never cause
 * a liability request.
 *
 * A run stops at liabilities_calls_per_run calls or after
 * liabilities_run_seconds. Always returns SUCCESS.
 */
class CheckLiabilitiesCommand extends Command
{
    protected $signature = 'plaid:check-liabilities';

    protected $description = 'Ask Plaid for the liability detail of each link';

    /** @var array<string, ?PlaidCredential> */
    private array $credentials = [];

    private int $calls = 0;

    private Carbon $deadline;

    public function handle(PlaidClientFactory $factory, LiabilityCheckClaims $claims, LiabilityWriter $writer): int
    {
        $this->credentials = [];
        $this->calls = 0;
        $cap = max(1, (int) config('plaid-integration.liabilities_calls_per_run', 10));
        $this->deadline = Carbon::now()->addSeconds((int) config('plaid-integration.liabilities_run_seconds', 45));

        try {
            $ids = $this->candidates(Carbon::now());
        } catch (Throwable $e) {
            Log::warning('plaid-integration: liability check run stopped: '.get_class($e));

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
                Log::warning('plaid-integration: liability check of item '.$id.' failed: '.get_class($e));
            }
        }

        return self::SUCCESS;
    }

    /**
     * The one statement that finds the links worth a claim: the part of the
     * due rule SQL can express. The claim re-checks everything under its
     * locks, so this only limits work.
     *
     * @return list<string> link ids, never-asked first, then oldest request, oldest link
     */
    private function candidates(Carbon $now): array
    {
        $gate = $now->copy()->startOfSecond()->subSeconds(LiabilityCheckClaims::intervalSeconds());
        $daily = $now->copy()->startOfSecond()->subSeconds(LiabilityCheckClaims::dailySeconds());

        return DB::table('plaid_items as i')
            ->join('plaid_item_sync_states as s', 's.plaid_item_id', '=', 'i.id')
            ->leftJoin('plaid_liability_checks as c', 'c.plaid_item_id', '=', 'i.id')
            ->leftJoin('plaid_consent_steps as g', fn ($join) => $join
                ->on('g.plaid_item_id', '=', 'i.id')
                ->where('g.product', '=', 'liabilities')
                ->where('g.outcome', '=', 'granted'))
            ->leftJoin('plaid_action_memos as m', fn ($join) => $join
                ->on('m.plaid_item_id', '=', 'i.id')
                ->where('m.action', '=', 'liabilities'))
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
            ->whereRaw(ConsentedProducts::containsSql('i.consented_products', 'liabilities'))
            // No live "not available" memo, unless a consent was granted after it was written.
            ->where(fn ($q) => $q->whereNull('m.id')
                ->orWhereNull('m.retry_at')
                ->orWhere('m.retry_at', '<=', $now->copy()->startOfSecond())
                ->orWhere(fn ($b) => $b->whereNotNull('g.confirmed_at')
                    ->whereColumn('m.answered_at', '<', 'g.confirmed_at')))
            // The interval gate: never requested, or more than the interval ago.
            ->where(fn ($q) => $q->whereNull('c.requested_at')->orWhere('c.requested_at', '<', $gate))
            // Owed: never received, the last request failed, a consent confirmed since the last request, or the routine check after a day.
            ->where(fn ($q) => $q->whereNull('c.received_at')
                ->orWhere('c.outcome', 'failed')
                ->orWhere('c.received_at', '<=', $daily)
                ->orWhere(fn ($b) => $b->whereNotNull('g.confirmed_at')
                    ->where(fn ($r) => $r->whereNull('c.requested_at')->orWhereColumn('g.confirmed_at', '>', 'c.requested_at'))))
            ->orderByRaw('CASE WHEN c.requested_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('c.requested_at')
            ->orderBy('i.created_at')
            ->orderBy('i.id')
            ->pluck('i.id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /** The Plaid call, outside any transaction, then the record. */
    private function requestAndRecord(PlaidClientFactory $factory, LiabilityWriter $writer, string $itemId, LiabilityClaim $claim): void
    {
        $answer = null;
        $error = null;

        try {
            $answer = $factory->forLiabilities($claim->credential)->getLiabilities($claim->accessToken());
        } catch (PlaidError $e) {
            $error = $e;
            Log::warning('plaid-integration: liability check of item '.$itemId.' failed: '.$e->errorCode);
        } catch (Throwable $e) {
            $error = new PlaidError(errorCode: PlaidError::CODE_UNKNOWN);
            Log::warning('plaid-integration: liability check of item '.$itemId.' failed: '.get_class($e));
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
