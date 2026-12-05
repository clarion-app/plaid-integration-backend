<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An institution link (data-model.md). Bridged (FR-032): it holds the link's
 * descriptive record only. The access token is in PlaidItemSecret and the
 * live state in PlaidItemSyncState, neither of which is bridged.
 */
class PlaidItem extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText;

    protected $table = 'plaid_items';

    protected $stream = 'plaid_items';

    protected $fillable = [
        'user_id',
        'plaid_item_id',
        'institution_id',
        'institution_name',
        'key_fingerprint',
        'disconnected_at',
    ];

    protected $casts = [
        'disconnected_at' => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'plaid_item_id'    => 64,
            'institution_id'   => 64,
            'institution_name' => 255,
        ];
    }

    public function secret(): HasOne
    {
        return $this->hasOne(PlaidItemSecret::class, 'plaid_item_id');
    }

    public function syncState(): HasOne
    {
        return $this->hasOne(PlaidItemSyncState::class, 'plaid_item_id');
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(PlaidAccount::class, 'plaid_item_id');
    }

    public function transactions(): HasManyThrough
    {
        return $this->hasManyThrough(
            PlaidTransaction::class,
            PlaidAccount::class,
            'plaid_item_id',     // plaid_accounts.plaid_item_id → plaid_items.id
            'plaid_account_id',  // plaid_transactions.plaid_account_id → plaid_accounts.id
        );
    }
}
