<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's progress of the consent step for one link and product. Never
 * bridged, never soft-deleted (see PlaidLiabilityCheck).
 */
class PlaidConsentStep extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_consent_steps';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'product',
        'state',
        'started_at',
        'confirm_attempt_id',
        'confirm_claimed_at',
        'confirm_attempts',
        'confirmed_at',
        'outcome',
        'last_error_code',
    ];

    protected $hidden = ['confirm_attempt_id', 'last_error_code'];

    protected $attributes = [
        'state'            => 'idle',
        'confirm_attempts' => 0,
    ];

    protected $casts = [
        'started_at'         => 'datetime',
        'confirm_claimed_at' => 'datetime',
        'confirmed_at'       => 'datetime',
        'confirm_attempts'   => 'integer',
    ];

    protected function textBounds(): array
    {
        return ['state' => 16, 'product' => 32, 'outcome' => 24, 'last_error_code' => 64];
    }
}
