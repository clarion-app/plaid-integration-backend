<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's health-check bookkeeping for one link. Never bridged. No soft
 * deletes: a soft-deleted row would keep its unique key and block every later
 * claim, so rows are never deleted.
 */
class PlaidItemHealthPoll extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_item_health_polls';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'next_check_at',
        'last_attempt_at',
        'recheck_due_at',
        'last_recheck_at',
        'last_error_code',
        'consecutive_failures',
    ];

    protected $casts = [
        'next_check_at'        => 'datetime',
        'last_attempt_at'      => 'datetime',
        'recheck_due_at'       => 'datetime',
        'last_recheck_at'      => 'datetime',
        'consecutive_failures' => 'integer',
    ];

    protected function textBounds(): array
    {
        return ['last_error_code' => 64];
    }
}
