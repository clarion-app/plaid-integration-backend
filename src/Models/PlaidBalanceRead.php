<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's real-time balance reading state for one account (spec 142).
 * Never bridged, never soft-deleted (see PlaidBankFetch).
 */
class PlaidBalanceRead extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_balance_reads';

    protected $fillable = [
        'plaid_account_id',
        'plaid_item_id',
        'user_id',
        'state',
        'attempt_id',
        'requested_at',
        'started_at',
        'ended_at',
        'outcome',
        'message',
        'last_error_code',
        'baseline_current',
        'baseline_available',
    ];

    protected $attributes = [
        'state' => 'idle',
    ];

    protected $casts = [
        'requested_at'       => 'datetime',
        'started_at'         => 'datetime',
        'ended_at'           => 'datetime',
        'baseline_current'   => PlainDecimalCast::class.':4',
        'baseline_available' => PlainDecimalCast::class.':4',
    ];

    protected function textBounds(): array
    {
        return ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64];
    }
}
