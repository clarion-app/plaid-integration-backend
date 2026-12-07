<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Plaid\HealthCheckCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidCountries;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\HealthWriter;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\PollableLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks Plaid how each link and institution is doing, a few at a time.
 *
 * Every candidate is claimed first, in a short transaction that also moves
 * its next check forward, and only then called, so two overlapping runs never
 * call twice and a failing link is retried at the normal cadence, never in a
 * storm. The command queues nothing and never touches a download: the
 * sweep and SyncDispatcher stay the only way a download starts. It is the
 * only writer of the poll rows' outcome columns.
 *
 * One call of every run is kept for institution checks, so many due links
 * cannot starve them. A run stops at health_calls_per_run calls or after
 * health_run_seconds. Always returns SUCCESS.
 */
class CheckPlaidHealthCommand extends Command
{
    protected $signature = 'plaid:check-health';

    protected $description = 'Check each link and institution with Plaid for connection health';

    /** @var array<string, ?PlaidCredential> */
    private array $credentials = [];

    private int $calls = 0;

    private Carbon $deadline;

    private int $callCap;

    public function handle(PlaidClientFactory $factory, HealthWriter $writer): int
    {
        $this->calls = 0;
        $this->credentials = [];
        $this->callCap = max(1, (int) config('plaid-integration.health_calls_per_run', 10));
        $this->deadline = Carbon::now()->addSeconds((int) config('plaid-integration.health_run_seconds', 45));

        try {
            $this->recheckItems($factory, $writer);
            $this->checkItems($factory, $writer);
            $this->checkInstitutions($factory, $writer);
        } catch (Throwable $e) {
            Log::warning('plaid-integration: health check run stopped: '.get_class($e));
        }

        return self::SUCCESS;
    }

    private function canCall(int $limit): bool
    {
        return $this->calls < $limit && Carbon::now()->lt($this->deadline);
    }

    /**
     * The post-repair rechecks: poll rows whose repair left a due recheck and
     * whose last recheck is over 24 h ago, oldest first. They run before the
     * scheduled checks and share their cap.
     */
    private function recheckItems(PlaidClientFactory $factory, HealthWriter $writer): void
    {
        $limit = $this->callCap - 1;
        $now = Carbon::now();

        $ids = PollableLinks::query()
            ->join('plaid_item_health_polls as hp', 'hp.plaid_item_id', '=', 'plaid_items.id')
            ->whereNotNull('hp.recheck_due_at')
            ->where('hp.recheck_due_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('hp.last_recheck_at')->orWhere('hp.last_recheck_at', '<=', $now->copy()->subDay()))
            ->orderBy('hp.recheck_due_at')
            ->orderBy('plaid_items.id')
            ->pluck('plaid_items.id');

        foreach ($ids as $id) {
            if (!$this->canCall($limit)) {
                return;
            }

            try {
                $this->checkItem((string) $id, $factory, $writer, true);
            } catch (Throwable $e) {
                Log::warning('plaid-integration: health recheck of item '.$id.' failed: '.get_class($e));
            }
        }
    }

    private function checkItems(PlaidClientFactory $factory, HealthWriter $writer): void
    {
        $limit = $this->callCap - 1; // the last call of a run is for institutions
        $now = Carbon::now();

        $ids = PollableLinks::query()
            ->leftJoin('plaid_item_health_polls as hp', 'hp.plaid_item_id', '=', 'plaid_items.id')
            ->where(fn ($q) => $q->whereNull('hp.id')->orWhereNull('hp.next_check_at')->orWhere('hp.next_check_at', '<=', $now))
            ->orderByRaw('CASE WHEN hp.next_check_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('hp.next_check_at')
            ->orderBy('plaid_items.created_at')
            ->orderBy('plaid_items.id')
            ->pluck('plaid_items.id');

        foreach ($ids as $id) {
            if (!$this->canCall($limit)) {
                return;
            }

            try {
                $this->checkItem((string) $id, $factory, $writer);
            } catch (Throwable $e) {
                Log::warning('plaid-integration: health check of item '.$id.' failed: '.get_class($e));
            }
        }
    }

    private function checkItem(string $id, PlaidClientFactory $factory, HealthWriter $writer, bool $recheck = false): void
    {
        $item = PlaidItem::query()->with(['syncState', 'secret'])->find($id);
        if ($item === null || !$this->pollable($item)) {
            return;
        }

        $askedAt = $this->claimItem($item, $recheck);
        if ($askedAt === null) {
            return;
        }
        $this->calls++;

        $credential = $this->credential((string) $item->user_id);

        try {
            $response = $factory->forHealthChecks($credential)->getItem((string) $item->secret->access_token);
            $writer->item($item, $response, $askedAt);
            PlaidItemHealthPoll::where('plaid_item_id', $item->id)->update(['consecutive_failures' => 0, 'last_error_code' => null]);
        } catch (PlaidError $e) {
            if (!HealthCheckCatalog::isKeyRejection($e)) {
                $writer->itemFailed($item, $e, $askedAt);
            }
            $this->recordFailure(PlaidItemHealthPoll::where('plaid_item_id', $item->id), $e);
            Log::warning('plaid-integration: health check of item '.$item->id.' failed: '.$e->errorCode);
        }
    }

    /**
     * Claim in a short transaction; null when the link is no longer due or
     * pollable, otherwise the claim time, which is when Plaid is asked. A
     * recheck is due by recheck_due_at (and the 24 h rule), a scheduled check
     * by next_check_at.
     *
     * A claim in the same second as the link's last repair keeps the repair's
     * recheck: stored times are whole seconds, so that answer cannot be shown
     * to follow the repair and does not end awaiting_check on its own.
     */
    private function claimItem(PlaidItem $item, bool $recheck = false): ?Carbon
    {
        return DB::transaction(function () use ($item, $recheck) {
            $now = Carbon::now();
            PlaidItemHealthPoll::insertOrIgnore([[
                'id'            => (string) Str::uuid(),
                'plaid_item_id' => $item->id,
                'user_id'       => $item->user_id,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]]);

            $poll = PlaidItemHealthPoll::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            if ($poll === null) {
                return null;
            }

            $due = $recheck
                ? $poll->recheck_due_at !== null
                    && $poll->recheck_due_at->lte($now)
                    && ($poll->last_recheck_at === null || $poll->last_recheck_at->lte($now->copy()->subDay()))
                : $poll->next_check_at === null || $poll->next_check_at->lte($now);
            if (!$due) {
                return null;
            }

            $fresh = PlaidItem::query()->with(['syncState', 'secret'])->find($item->id);
            if ($fresh === null || !$this->pollable($fresh)) {
                return null;
            }

            $repairThisSecond = $fresh->repaired_at !== null
                && $fresh->repaired_at->greaterThanOrEqualTo($now->copy()->startOfSecond());

            $poll->forceFill([
                'last_attempt_at' => $now,
                'next_check_at'   => $now->copy()->addHours((int) config('plaid-integration.health_check_hours', 12)),
            ] + ($repairThisSecond ? [] : ['recheck_due_at' => null])
              + ($recheck ? ['last_recheck_at' => $now] : []))->save();

            return $now;
        });
    }

    private function checkInstitutions(PlaidClientFactory $factory, HealthWriter $writer): void
    {
        $now = Carbon::now();

        $items = PollableLinks::query()
            ->leftJoin('plaid_institution_polls as ip', fn ($join) => $join
                ->on('ip.user_id', '=', 'plaid_items.user_id')
                ->on('ip.institution_id', '=', 'plaid_items.institution_id'))
            ->whereNotNull('plaid_items.institution_id')
            ->where(fn ($q) => $q->whereNull('ip.id')->orWhereNull('ip.next_check_at')->orWhere('ip.next_check_at', '<=', $now))
            ->orderByRaw('CASE WHEN ip.next_check_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('ip.next_check_at')
            ->orderBy('plaid_items.created_at')
            ->orderBy('plaid_items.id')
            ->select('plaid_items.id', 'plaid_items.user_id', 'plaid_items.institution_id')
            ->get();

        $seen = [];
        foreach ($items as $row) {
            $pair = $row->user_id.'|'.$row->institution_id;
            if (isset($seen[$pair])) {
                continue;
            }
            if (!$this->canCall($this->callCap)) {
                return;
            }

            try {
                if ($this->checkInstitution((string) $row->id, (string) $row->user_id, (string) $row->institution_id, $factory, $writer)) {
                    $seen[$pair] = true;
                }
            } catch (Throwable $e) {
                Log::warning('plaid-integration: health check of institution '.$row->institution_id.' failed: '.get_class($e));
            }
        }
    }

    /** True when the pair was handled (called or found not pollable and so settled for this run). */
    private function checkInstitution(string $representativeId, string $userId, string $institutionId, PlaidClientFactory $factory, HealthWriter $writer): bool
    {
        $item = PlaidItem::query()->with(['syncState', 'secret'])->find($representativeId);
        if ($item === null || !$this->pollable($item)) {
            return false;
        }

        if (!$this->claimInstitution($item, $userId, $institutionId)) {
            return true;
        }
        $this->calls++;

        $credential = $this->credential($userId);
        $poll = fn () => PlaidInstitutionPoll::where('user_id', $userId)->where('institution_id', $institutionId);

        try {
            $response = $factory->forHealthChecks($credential)->getInstitutionById($institutionId, PlaidCountries::forInstitution($userId, $institutionId));
            $writer->institution($userId, $institutionId, $response);
            $poll()->update(['consecutive_failures' => 0, 'last_error_code' => null]);
        } catch (PlaidError $e) {
            $this->recordFailure($poll(), $e);
            Log::warning('plaid-integration: health check of institution '.$institutionId.' failed: '.$e->errorCode);
        }

        return true;
    }

    private function claimInstitution(PlaidItem $item, string $userId, string $institutionId): bool
    {
        return DB::transaction(function () use ($item, $userId, $institutionId) {
            $now = Carbon::now();
            PlaidInstitutionPoll::insertOrIgnore([[
                'id'             => (string) Str::uuid(),
                'user_id'        => $userId,
                'institution_id' => $institutionId,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]]);

            $poll = PlaidInstitutionPoll::where('user_id', $userId)->where('institution_id', $institutionId)->lockForUpdate()->first();
            if ($poll === null || ($poll->next_check_at !== null && $poll->next_check_at->gt($now))) {
                return false;
            }

            $fresh = PlaidItem::query()->with(['syncState', 'secret'])->find($item->id);
            if ($fresh === null || !$this->pollable($fresh)) {
                return false;
            }

            $poll->forceFill([
                'last_attempt_at' => $now,
                'next_check_at'   => $now->copy()->addHours((int) config('plaid-integration.institution_check_hours', 24)),
            ])->save();

            return true;
        });
    }

    /** The error code (bounded by PlaidError) and one more failure, capped at 255. */
    private function recordFailure($pollQuery, PlaidError $e): void
    {
        $poll = $pollQuery->first();
        if ($poll === null) {
            return;
        }

        $poll->forceFill([
            'last_error_code'      => $e->errorCode,
            'consecutive_failures' => min(255, (int) $poll->consecutive_failures + 1),
        ])->save();
    }

    private function pollable(PlaidItem $item): bool
    {
        return PollableLinks::isPollable($item, LinkAvailability::fingerprintOf($this->credentialOrNull((string) $item->user_id)));
    }

    private function credentialOrNull(string $userId): ?PlaidCredential
    {
        if (!array_key_exists($userId, $this->credentials)) {
            $this->credentials[$userId] = PlaidCredential::where('user_id', $userId)->first();
        }

        return $this->credentials[$userId];
    }

    private function credential(string $userId): PlaidCredential
    {
        return $this->credentialOrNull($userId);
    }
}
