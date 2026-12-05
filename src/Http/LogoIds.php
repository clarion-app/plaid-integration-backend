<?php

namespace ClarionApp\PlaidIntegration\Http;

use Illuminate\Support\Facades\DB;

/**
 * The served logo id of each transaction on a page (contracts/api.md
 * §Changed `GET /transactions`): one query, `stored` rows only.
 */
class LogoIds
{
    /**
     * @param iterable<\ClarionApp\PlaidIntegration\Models\PlaidTransaction> $transactions
     * @return array<string, string> transaction id => served logo id
     */
    public function forTransactions(iterable $transactions): array
    {
        $urls = [];
        foreach ($transactions as $tx) {
            $url = $tx->logo_url;
            if (is_string($url) && $url !== '') {
                $urls[$url] = true;
            }
        }
        if ($urls === []) {
            return [];
        }

        $byUrl = DB::table('plaid_merchant_logos')
            ->whereIn('url', array_keys($urls))
            ->where('status', 'stored')
            ->whereNotNull('image_id')
            ->pluck('image_id', 'url');

        $out = [];
        foreach ($transactions as $tx) {
            $url = $tx->logo_url;
            if (is_string($url) && isset($byUrl[$url])) {
                $out[(string) $tx->id] = (string) $byUrl[$url];
            }
        }

        return $out;
    }
}
