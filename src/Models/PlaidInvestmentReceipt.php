<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * When an investment account's holdings and transactions were last received.
 * Bridged, on a row of its own so that stamping the times never republishes
 * the holdings set. Its id is DeterministicId::investmentReceipt(user_id,
 * plaid account id), assigned by the writer. No $with and no $appends.
 */
class PlaidInvestmentReceipt extends Model
{
    use EloquentMultiChainBridge, HasOrderedUuids, SoftDeletes;

    protected $table = 'plaid_investment_receipts';

    protected $stream = 'plaid_investment_receipts';

    protected $fillable = [
        'user_id',
        'plaid_item_id',
        'plaid_account_id',
        'holdings_received_at',
        'transactions_received_at',
    ];

    protected $casts = [
        'holdings_received_at'     => 'datetime',
        'transactions_received_at' => 'datetime',
    ];
}
