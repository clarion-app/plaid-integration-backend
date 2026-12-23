<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's record that the owner's Plaid account (these keys) lacks a
 * product, learned from /link/token/create. Never bridged, never
 * soft-deleted (see PlaidLiabilityCheck).
 */
class PlaidProductRefusal extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_product_refusals';

    protected $fillable = [
        'user_id',
        'key_fingerprint',
        'product',
        'retry_at',
        'last_error_code',
    ];

    protected $hidden = ['last_error_code'];

    protected $casts = [
        'retry_at' => 'datetime',
    ];

    protected function textBounds(): array
    {
        return ['key_fingerprint' => 64, 'product' => 32, 'last_error_code' => 64];
    }
}
