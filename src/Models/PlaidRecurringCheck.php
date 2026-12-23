<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's recurring-streams request state for one link (spec 143).
 * Never bridged. No soft deletes: a soft-deleted row would keep its unique
 * key and block every later claim, so rows are never deleted. Only
 * RecurringStatus::view() reads it for the API.
 */
class PlaidRecurringCheck extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_recurring_checks';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'state',
        'attempt_id',
        'requested_at',
        'received_at',
        'claimed_change_seq',
        'seen_change_seq',
        'outcome',
        'message',
        'last_error_code',
    ];

    protected $attributes = [
        'state'              => 'idle',
        'claimed_change_seq' => 0,
        'seen_change_seq'    => 0,
    ];

    protected $casts = [
        'requested_at'       => 'datetime',
        'received_at'        => 'datetime',
        'claimed_change_seq' => 'integer',
        'seen_change_seq'    => 'integer',
    ];

    protected function textBounds(): array
    {
        return ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64];
    }
}
