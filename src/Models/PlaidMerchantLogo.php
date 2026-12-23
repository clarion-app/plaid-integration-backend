<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's fetch state for one merchant logo address. Per-node
 * bookkeeping: never bridged, never soft-deleted (data-model §1, FR-018).
 */
class PlaidMerchantLogo extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_merchant_logos';

    protected $fillable = [
        'id',
        'url',
        'status',
        'attempts',
        'next_attempt_at',
        'claim_token',
        'last_attempt_at',
        'failure',
        'http_status',
        'image_id',
        'stored_at',
    ];

    protected $casts = [
        'attempts'        => 'integer',
        'http_status'     => 'integer',
        'next_attempt_at' => 'datetime',
        'last_attempt_at' => 'datetime',
        'stored_at'       => 'datetime',
    ];

    /** The address is never cut: a cut address is a different address. */
    protected function textBounds(): array
    {
        return [
            'failure'     => 32,
            'status'      => 16,
            'claim_token' => 36,
        ];
    }
}
