<?php

namespace ClarionApp\PlaidIntegration\Sync;

/**
 * The products Plaid reports for a link, as one sorted comma list.
 *
 * The union of whichever of item.consented_products, item.products and
 * item.billed_products are lists. available_products means "not yet
 * accessed" and is never read.
 */
final class ConsentedProducts
{
    private const LISTS = ['consented_products', 'products', 'billed_products'];
    private const TOKEN = '/\A[a-z_]{1,32}\z/';
    private const MAX_LENGTH = 255;

    /** The stored list for an /item/get body, or null when it holds no usable list. */
    public static function parse(array $itemGetBody): ?string
    {
        $item = $itemGetBody['item'] ?? null;
        if (!is_array($item)) {
            return null;
        }

        $tokens = [];
        foreach (self::LISTS as $key) {
            $list = $item[$key] ?? null;
            if (!is_array($list) || !array_is_list($list)) {
                continue;
            }
            foreach ($list as $token) {
                if (is_string($token) && preg_match(self::TOKEN, $token) === 1) {
                    $tokens[$token] = true;
                }
            }
        }

        $tokens = array_keys($tokens);
        sort($tokens, SORT_STRING);

        $joined = '';
        foreach ($tokens as $token) {
            $next = $joined === '' ? $token : $joined . ',' . $token;
            if (strlen($next) > self::MAX_LENGTH) {
                break;
            }
            $joined = $next;
        }

        return $joined === '' ? null : $joined;
    }

    /** Whether the stored list holds the whole token. */
    public static function contains(string $list, string $product): bool
    {
        return in_array($product, explode(',', $list), true);
    }

    /** A where-clause fragment: the column holds the whole token, on either driver. */
    public static function containsSql(string $column, string $product): string
    {
        $driver = \Illuminate\Support\Facades\DB::connection()->getDriverName();
        $quoted = \Illuminate\Support\Facades\DB::connection()->getPdo()->quote('%,' . $product . ',%');
        $wrapped = $driver === 'sqlite' ? "(',' || {$column} || ',')" : "CONCAT(',', {$column}, ',')";

        return "{$wrapped} LIKE {$quoted}";
    }
}
