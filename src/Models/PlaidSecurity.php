<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What one owner's Plaid security is: its name, ticker, type and currency.
 * Bridged. One row per owner and Plaid security id, never shared between
 * owners. Its id is DeterministicId::security(user_id, plaid security id),
 * assigned by the writer. No licensed identifier is ever stored.
 *
 * No $with and no $appends, so a relation never rides along into the
 * published array.
 */
class PlaidSecurity extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText, HasOrderedUuids, SoftDeletes;

    protected $table = 'plaid_securities';

    protected $stream = 'plaid_securities';

    protected $fillable = [
        'user_id',
        'plaid_security_id',
        'name',
        'ticker_symbol',
        'type',
        'currency_code',
        'currency_is_official',
        'described_at',
    ];

    protected $casts = [
        'currency_is_official' => 'boolean',
        'described_at'         => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'name'          => 255,
            'ticker_symbol' => 32,
            'type'          => 32,
            'currency_code' => 16,
        ];
    }
}
