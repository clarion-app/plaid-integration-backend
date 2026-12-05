<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A transaction (data-model.md). Bridged (FR-032). Its id is
 * DeterministicId::transaction(user_id, plaid_transaction_id) (research R3).
 *
 * `amount` keeps Plaid's sign (positive = money out, R4) and is read as an
 * exact decimal string. `date` and `authorized_date` are stored and read as
 * plain Y-m-d strings.
 */
class PlaidTransaction extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText;

    protected $table = 'plaid_transactions';

    protected $stream = 'plaid_transactions';

    protected $fillable = [
        'id',
        'user_id',
        'plaid_account_id',
        'plaid_transaction_id',
        'pending_transaction_id',
        'date',
        'authorized_date',
        'name',
        'merchant_name',
        'amount',
        'currency_code',
        'currency_is_official',
        'category_primary',
        'category_detailed',
        'pending',
    ];

    protected $casts = [
        'amount'               => PlainDecimalCast::class.':4',
        'currency_is_official' => 'boolean',
        'pending'              => 'boolean',
    ];

    protected function textBounds(): array
    {
        return [
            'plaid_transaction_id'   => 64,
            'pending_transaction_id' => 64,
            'name'                   => 512,
            'merchant_name'          => 255,
            'currency_code'          => 16,
            'category_primary'       => 128,
            'category_detailed'      => 128,
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PlaidAccount::class, 'plaid_account_id');
    }
}
