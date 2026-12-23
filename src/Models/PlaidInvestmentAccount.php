<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The whole holdings set of one investment account. Bridged. Its id is
 * DeterministicId::investmentAccount(user_id, plaid account id), assigned by
 * the writer.
 *
 * `holdings` is a JSON string and is deliberately not cast: the bridge
 * publishes toArray(), and a peer binds each key as a column value. The
 * account's last-updated times live on its receipt row, so this row changes
 * only when the set changes. No $with and no $appends.
 */
class PlaidInvestmentAccount extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText, HasOrderedUuids, SoftDeletes;

    /** The most holdings kept for one account. */
    public const MAX_HOLDINGS = 2000;

    /** The most bytes the encoded holdings list may take. */
    public const MAX_HOLDINGS_BYTES = 524288;

    private const DECIMAL = '/^-?\d+(\.\d+)?\z/';

    protected $table = 'plaid_investment_accounts';

    protected $stream = 'plaid_investment_accounts';

    protected $fillable = [
        'user_id',
        'plaid_item_id',
        'plaid_account_id',
        'holdings',
        'holdings_count',
        'holdings_truncated',
    ];

    protected $casts = [
        'holdings_count'     => 'integer',
        'holdings_truncated' => 'boolean',
    ];

    protected function textBounds(): array
    {
        return [];
    }

    /**
     * The stored holdings. Total: null, invalid JSON, an object or a scalar
     * give [], an entry that is not an object is skipped, and every value is
     * re-validated as a decimal string, a date or null.
     *
     * @return list<array{security_id: ?string, quantity: ?string, price: ?string, price_as_of: ?string, value: ?string, cost_basis: ?string, currency_code: ?string, currency_is_official: bool}>
     */
    public function holdingList(): array
    {
        $raw = $this->getAttribute('holdings');
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }

        $list = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                continue;
            }

            $list[] = [
                'security_id'          => self::textOrNull($entry['security_id'] ?? null),
                'quantity'             => self::decimalOrNull($entry['quantity'] ?? null),
                'price'                => self::decimalOrNull($entry['price'] ?? null),
                'price_as_of'          => self::dateOrNull($entry['price_as_of'] ?? null),
                'value'                => self::decimalOrNull($entry['value'] ?? null),
                'cost_basis'           => self::decimalOrNull($entry['cost_basis'] ?? null),
                'currency_code'        => self::textOrNull($entry['currency_code'] ?? null),
                'currency_is_official' => ($entry['currency_is_official'] ?? false) === true,
            ];
        }

        return $list;
    }

    private static function textOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function decimalOrNull(mixed $value): ?string
    {
        return (is_string($value) && preg_match(self::DECIMAL, $value) === 1) ? $value : null;
    }

    private static function dateOrNull(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PlaidItem::class, 'plaid_item_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PlaidAccount::class, 'plaid_account_id');
    }
}
