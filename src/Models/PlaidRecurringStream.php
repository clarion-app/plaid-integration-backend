<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One recurring-payment stream of a link (spec 143 data-model.md). Bridged.
 * Its id is DeterministicId::recurringStream(user_id, plaid_stream_id),
 * assigned by the writer (never mass-assigned).
 *
 * Dates are stored and read as plain Y-m-d strings. `transaction_ids` is a
 * JSON string and is deliberately not cast: the bridge publishes toArray(),
 * and a peer binds each key as a column value. No $with and no $appends, so a
 * relation never rides along into the published array.
 */
class PlaidRecurringStream extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText, HasOrderedUuids, SoftDeletes;

    /** The most transaction ids kept per stream (the newest). */
    public const MAX_TRANSACTION_IDS = 500;

    protected $table = 'plaid_recurring_streams';

    protected $stream = 'plaid_recurring_streams';

    protected $fillable = [
        'user_id',
        'plaid_item_id',
        'plaid_account_id',
        'plaid_stream_id',
        'direction',
        'description',
        'merchant_name',
        'frequency',
        'category_primary',
        'category_detailed',
        'average_amount',
        'average_currency_code',
        'average_currency_is_official',
        'last_amount',
        'last_currency_code',
        'last_currency_is_official',
        'first_date',
        'last_date',
        'predicted_next_date',
        'plaid_is_active',
        'plaid_status',
        'ended_at',
        'end_reason',
        'transaction_ids',
    ];

    protected $casts = [
        'average_amount'               => PlainDecimalCast::class.':4',
        'last_amount'                  => PlainDecimalCast::class.':4',
        'average_currency_is_official' => 'boolean',
        'last_currency_is_official'    => 'boolean',
        'plaid_is_active'              => 'boolean',
        'ended_at'                     => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'plaid_stream_id'       => 64,
            'direction'             => 8,
            'description'           => 512,
            'merchant_name'         => 255,
            'frequency'             => 16,
            'category_primary'      => 128,
            'category_detailed'     => 128,
            'average_currency_code' => 16,
            'last_currency_code'    => 16,
            'plaid_status'          => 24,
            'end_reason'            => 16,
        ];
    }

    /**
     * The stored member transaction ids. Total: null, invalid JSON, an object
     * or a scalar give [], and non-string entries are dropped.
     *
     * @return list<string>
     */
    public function memberIds(): array
    {
        $raw = $this->getAttribute('transaction_ids');
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, 'is_string'));
    }

    public function isEnded(): bool
    {
        return $this->getAttribute('ended_at') !== null;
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
