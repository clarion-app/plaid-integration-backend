<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Jobs\FetchMerchantLogoJob;
use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use ClarionApp\PlaidIntegration\Logos\LogoStore;
use ClarionApp\PlaidIntegration\Logos\MerchantLogoClaims;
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

    /** Merchant, image and institution cleanup arrives with spec 141 Phase 4. */
    private function cleanUp(): void
    {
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
