<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An account a link shares (data-model.md). Bridged (FR-032). Its id is
 * DeterministicId::account(user_id, plaid_account_id) (research R3).
 */
class PlaidAccount extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText;

    protected $table = 'plaid_accounts';

    protected $stream = 'plaid_accounts';

    protected $fillable = [
        'id',
        'user_id',
        'plaid_item_id',
        'plaid_account_id',
        'name',
        'official_name',
        'mask',
        'type',
        'subtype',
        'currency_code',
        'currency_is_official',
        'current_balance',
        'available_balance',
        'credit_limit',
        'balance_updated_at',
        'balance_realtime_at',
        'closed_at',
    ];

    protected $casts = [
        'currency_is_official' => 'boolean',
        'current_balance'      => PlainDecimalCast::class.':4',
        'available_balance'    => PlainDecimalCast::class.':4',
        'credit_limit'         => PlainDecimalCast::class.':4',
        'balance_updated_at'   => 'datetime',
        'balance_realtime_at'  => 'datetime',
        'closed_at'            => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'plaid_account_id' => 64,
            'name'             => 255,
            'official_name'    => 255,
            'mask'             => 16,
            'type'             => 32,
            'subtype'          => 48,
            'currency_code'    => 16,
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PlaidItem::class, 'plaid_item_id');
    }

    public function balanceRead(): HasOne
    {
        return $this->hasOne(PlaidBalanceRead::class, 'plaid_account_id');
    }

    /** Read path only (the writer never loads it on an instance it saves). */
    public function liability(): HasOne
    {
        return $this->hasOne(PlaidLiability::class, 'plaid_account_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PlaidTransaction::class, 'plaid_account_id');
    }
}
