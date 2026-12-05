<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Jobs\FetchMerchantLogoJob;
use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use ClarionApp\PlaidIntegration\Logos\LogoStore;
use ClarionApp\PlaidIntegration\Logos\MerchantLogoClaims;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Discovers merchant logo addresses, closes given-up rows, tidies and queues
 * at most one fetch job (contracts/logo-pipeline.md §plaid:tend-logos). It
 * makes no network call, never touches a download, and always returns SUCCESS.
 * Each step is isolated and logs the class name only.
 */
class TendPlaidLogosCommand extends Command
{
    protected $signature = 'plaid:tend-logos';

    protected $description = 'Discover, fetch and tidy merchant logos (queues at most one fetch job)';

    public function handle(MerchantLogoClaims $claims, LogoStore $store): int
    {
        $steps = [
            'closeGivenUp' => fn () => $this->closeGivenUp(),
            'cleanUp'      => fn () => $this->cleanUp(),
            'discover'     => fn () => $this->discover(),
            'dispatchNext' => fn () => $this->dispatchNext($claims, $store),
        ];

        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (Throwable $e) {
                Log::warning("plaid-integration: logo tend step {$name} failed: ".get_class($e));
            }
        }

        return self::SUCCESS;
    }

    /** Rows at the attempt cap whose last attempt never reported back (research R7 §4). */
    private function closeGivenUp(): void
    {
        DB::table('plaid_merchant_logos')
            ->whereIn('status', ['pending', 'retrying'])
            ->where('attempts', '>=', (int) config('plaid-integration.logo_max_attempts', 5))
            ->where('next_attempt_at', '<=', Carbon::now()->toDateTimeString())
            ->update([
                'status'     => 'unavailable',
                'failure'    => LogoFailure::GAVE_UP,
                'updated_at' => Carbon::now()->toDateTimeString(),
            ]);
    }

    /**
     * Research R7 steps 1 to 3, each part isolated so one failure leaves the
     * others to run. Each deletion is its own short transaction that locks the
     * row and checks again.
     */
    private function cleanUp(): void
    {
        foreach (['cleanMerchantRows', 'cleanImages', 'cleanInstitutionLogos'] as $part) {
            try {
                $this->{$part}();
            } catch (Throwable $e) {
                Log::warning("plaid-integration: logo cleanup {$part} failed: ".get_class($e));
            }
        }
    }

    /** An address no live transaction uses any more. */
    private function addressUnreferenced(string $column): \Closure
    {
        return fn ($q) => $q->whereNotExists(fn ($r) => $r->select(DB::raw(1))
            ->from('plaid_transactions as t')
            ->whereColumn('t.logo_url', $column)
            ->whereNull('t.deleted_at'));
    }

    /**
     * Unreferenced rows that are `stored` or never attempted go at once;
     * tombstones (attempts > 0, not stored) go once last_attempt_at is older
     * than logo_tombstone_days (R7 step 1).
     */
    private function cleanMerchantRows(): void
    {
        $cutoff = Carbon::now()->subDays(max(1, (int) config('plaid-integration.logo_tombstone_days', 90)))->toDateTimeString();

        $due = function ($row) use ($cutoff): bool {
            if ($row->status === 'stored' || ((int) $row->attempts === 0 && $row->status === 'pending')) {
                return true;
            }

            return (int) $row->attempts > 0 && $row->last_attempt_at !== null && $row->last_attempt_at < $cutoff;
        };

        $after = '';
        while (true) {
            $ids = DB::table('plaid_merchant_logos as m')
                ->where('m.id', '>', $after)
                ->where($this->addressUnreferenced('m.url'))
                ->orderBy('m.id')
                ->limit(200)
                ->pluck('m.id');
            if ($ids->isEmpty()) {
                return;
            }

            foreach ($ids as $id) {
                $after = (string) $id;
                DB::transaction(function () use ($id, $due) {
                    $row = DB::table('plaid_merchant_logos')->where('id', $id)->lockForUpdate()->first();
                    if ($row === null || !$due($row)) {
                        return;
                    }
                    $stillUsed = DB::table('plaid_transactions')
                        ->where('logo_url', $row->url)->whereNull('deleted_at')->lockForUpdate()->exists();
                    if (!$stillUsed) {
                        DB::table('plaid_merchant_logos')->where('id', $id)->delete();
                    }
                });
            }
        }
    }

    /** Pictures no merchant row uses; each locked, then checked again (R7 step 2). */
    private function cleanImages(): void
    {
        $after = '';
        while (true) {
            $ids = DB::table('plaid_logo_images as i')
                ->where('i.id', '>', $after)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('plaid_merchant_logos as m')->whereColumn('m.image_id', 'i.id'))
                ->orderBy('i.id')
                ->limit(200)
                ->pluck('i.id');
            if ($ids->isEmpty()) {
                return;
            }

            foreach ($ids as $id) {
                $after = (string) $id;
                DB::transaction(function () use ($id) {
                    if (DB::table('plaid_logo_images')->where('id', $id)->lockForUpdate()->first(['id']) === null) {
                        return;
                    }
                    $used = DB::table('plaid_merchant_logos')->where('image_id', $id)->lockForUpdate()->exists();
                    if (!$used) {
                        DB::table('plaid_logo_images')->where('id', $id)->delete();
                    }
                });
            }
        }
    }

    /**
     * Institution logos no non-deleted link uses are emptied, then
     * soft-deleted through the model, two bridged publishes without the
     * picture (R7 step 3). Only the writing node acts: one holding an
     * unbridged secret of one of the owner's links, or the owner's keys. A
     * peer leaves the row to the writer's bridged blocks.
     */
    private function cleanInstitutionLogos(): void
    {
        $ids = PlaidInstitutionLogo::query()
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('plaid_items as p')
                ->whereColumn('p.user_id', 'plaid_institution_logos.user_id')
                ->whereColumn('p.institution_id', 'plaid_institution_logos.institution_id')
                ->whereNull('p.deleted_at'))
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $this->cleanInstitutionLogo((string) $id);
            } catch (Throwable $e) {
                Log::warning('plaid-integration: institution logo cleanup failed: '.get_class($e));
            }
        }
    }

    private function cleanInstitutionLogo(string $id): void
    {
        DB::transaction(function () use ($id) {
            $logo = PlaidInstitutionLogo::query()->whereKey($id)->lockForUpdate()->first();
            if ($logo === null) {
                return;
            }
            $linked = DB::table('plaid_items')
                ->where('user_id', $logo->user_id)->where('institution_id', $logo->institution_id)
                ->whereNull('deleted_at')->lockForUpdate()->exists();
            if ($linked || !$this->isWritingNode((string) $logo->user_id)) {
                return;
            }

            if ($logo->data !== '' || (int) $logo->byte_size !== 0) {
                $logo->data = '';
                $logo->byte_size = 0;
                $logo->save();
            }
            $logo->delete();
        });
    }

    /** This node holds the owner's unbridged secret for a link, or the owner's keys. */
    private function isWritingNode(string $userId): bool
    {
        return PlaidItemSecret::where('user_id', $userId)->exists()
            || PlaidCredential::where('user_id', $userId)->exists();
    }

    /** One `pending` row per new address of a live transaction (research R1). */
    private function discover(): void
    {
        $batch = max(1, (int) config('plaid-integration.logo_discovery_batch', 500));
        $found = 0;
        $after = '';

        while ($found < $batch) {
            $urls = DB::table('plaid_transactions as t')
                ->whereNotNull('t.logo_url')
                ->whereNull('t.deleted_at')
                ->where('t.logo_url', '>', $after)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('plaid_merchant_logos as m')
                    ->whereColumn('m.url', 't.logo_url'))
                ->distinct()
                ->orderBy('t.logo_url')
                ->limit($batch)
                ->pluck('t.logo_url');

            if ($urls->isEmpty()) {
                return;
            }

            $now = Carbon::now()->toDateTimeString();
            $rows = [];
            foreach ($urls as $url) {
                $after = (string) $url;
                if (mb_strlen($url) > 512 || !mb_check_encoding($url, 'UTF-8')) {
                    continue;
                }
                $rows[] = [
                    'id'         => (string) Str::uuid(),
                    'url'        => $url,
                    'status'     => 'pending',
                    'attempts'   => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                DB::table('plaid_merchant_logos')->insertOrIgnore(array_slice($rows, 0, $batch - $found));
                $found += count($rows);
            }
            if ($urls->count() < $batch) {
                return;
            }
        }
    }

    /** Queue one fetch job when a candidate is due, the node is online and the budget allows. */
    private function dispatchNext(MerchantLogoClaims $claims, LogoStore $store): void
    {
        if ($claims->offline()) {
            return;
        }
        if ($claims->nextCandidate() === null) {
            return;
        }
        if (!$store->merchantRoomFor((int) config('plaid-integration.logo_max_bytes', 262144))) {
            return;
        }

        FetchMerchantLogoJob::dispatch();
    }
}
