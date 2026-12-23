<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's fetch-from-the-bank state for one link (spec 142). Never
 * bridged. No soft deletes: a soft-deleted row would keep its unique key and
 * block every later claim, so rows are never deleted.
 */
class PlaidBankFetch extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_bank_fetches';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'state',
        'attempt_id',
        'requested_at',
        'accepted_at',
        'checks_used',
        'next_check_at',
        'check_requested_at',
        'ended_at',
        'outcome',
        'message',
        'last_error_code',
    ];

    protected $attributes = [
        'state'       => 'idle',
        'checks_used' => 0,
    ];

    protected $casts = [
        'checks_used'        => 'integer',
        'requested_at'       => 'datetime',
        'accepted_at'        => 'datetime',
        'next_check_at'      => 'datetime',
        'check_requested_at' => 'datetime',
        'ended_at'           => 'datetime',
    ];

    protected function textBounds(): array
    {
        return ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64];
    }
}
