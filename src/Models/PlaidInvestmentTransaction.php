<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One Plaid investment transaction. Bridged. Its id is
 * DeterministicId::investmentTransaction(user_id, investment_transaction_id),
 * assigned by the writer. `date` is stored and read as a plain Y-m-d string.
 * No $with and no $appends.
 */
class PlaidInvestmentTransaction extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText, HasOrderedUuids, SoftDeletes;

    protected $table = 'plaid_investment_transactions';

    protected $stream = 'plaid_investment_transactions';

    protected $fillable = [
        'user_id',
        'plaid_item_id',
        'plaid_account_id',
        'plaid_investment_transaction_id',
        'security_id',
        'date',
        'type',
        'subtype',
        'name',
        'quantity',
        'price',
        'amount',
        'fees',
        'currency_code',
        'currency_is_official',
    ];

    protected $casts = [
        'quantity'             => PlainDecimalCast::class.':10',
        'price'                => PlainDecimalCast::class.':10',
        'amount'               => PlainDecimalCast::class.':6',
        'fees'                 => PlainDecimalCast::class.':6',
        'currency_is_official' => 'boolean',
    ];

    protected function textBounds(): array
    {
        return [
            'type'          => 16,
            'subtype'       => 48,
            'name'          => 255,
            'currency_code' => 16,
        ];
    }
}
