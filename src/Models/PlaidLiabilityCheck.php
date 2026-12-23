<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's liability-request state for one link. Never bridged. No soft
 * deletes: a soft-deleted row would keep its unique key and block every later
 * claim, so rows are never deleted. Only LiabilityStatus::view() reads it
 * for the API.
 */
class PlaidLiabilityCheck extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_liability_checks';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'state',
        'attempt_id',
        'requested_at',
        'recent_requests',
        'received_at',
        'outcome',
        'message',
        'last_error_code',
    ];

    protected $hidden = ['attempt_id', 'last_error_code'];

    protected $attributes = [
        'state'           => 'idle',
        'recent_requests' => '',
    ];

    protected $casts = [
        'requested_at' => 'datetime',
        'received_at'  => 'datetime',
    ];

    protected function textBounds(): array
    {
        return ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64];
    }
}
