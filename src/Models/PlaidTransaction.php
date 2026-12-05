<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A transaction (data-model.md). Bridged (FR-032). Its id is
 * DeterministicId::transaction(user_id, plaid_transaction_id) (research R3).
 *
 * `amount` keeps Plaid's sign (positive = money out, R4) and is read as an
 * exact decimal string. `date` and `authorized_date` are stored and read as
 * plain Y-m-d strings.
 */
class PlaidTransaction extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText;

    protected $table = 'plaid_transactions';

    protected $stream = 'plaid_transactions';

    protected $fillable = [
        'id',
        'user_id',
        'plaid_account_id',
        'plaid_transaction_id',
        'pending_transaction_id',
        'date',
        'authorized_date',
        'name',
        'merchant_name',
        'amount',
        'currency_code',
        'currency_is_official',
        'category_primary',
        'category_detailed',
        'pending',
        'payment_channel',
        'merchant_website',
        'merchant_entity_id',
        'category_confidence',
        'transaction_datetime',
        'authorized_datetime',
        'check_number',
        'account_owner',
        'original_description',
        'logo_url',
        'category_icon_url',
        'location_address',
        'location_city',
        'location_region',
        'location_postal_code',
        'location_country',
        'location_store_number',
        'location_lat',
        'location_lon',
        'payment_reference_number',
        'payment_ppd_id',
        'payment_payee',
        'payment_payer',
        'payment_by_order_of',
        'payment_method',
        'payment_processor',
        'payment_reason',
        'counterparties',
    ];

    protected $casts = [
        'amount'               => PlainDecimalCast::class.':4',
        'currency_is_official' => 'boolean',
        'pending'              => 'boolean',
        'transaction_datetime' => 'immutable_datetime',
        'authorized_datetime'  => 'immutable_datetime',
        'location_lat'         => PlainDecimalCast::class.':6',
        'location_lon'         => PlainDecimalCast::class.':6',
    ];

    protected function textBounds(): array
    {
        return [
            'plaid_transaction_id'   => 64,
            'pending_transaction_id' => 64,
            'name'                   => 512,
            'merchant_name'          => 255,
            'currency_code'          => 16,
            'category_primary'       => 128,
            'category_detailed'      => 128,
            'payment_channel' => 16,
            'merchant_website' => 255,
            'merchant_entity_id' => 64,
            'category_confidence' => 16,
            'check_number' => 64,
            'account_owner' => 255,
            'original_description' => 512,
            'logo_url' => 512,
            'category_icon_url' => 512,
            'location_address' => 255,
            'location_city' => 128,
            'location_region' => 128,
            'location_postal_code' => 32,
            'location_country' => 32,
            'location_store_number' => 64,
            'payment_reference_number' => 128,
            'payment_ppd_id' => 128,
            'payment_payee' => 255,
            'payment_payer' => 255,
            'payment_by_order_of' => 255,
            'payment_method' => 64,
            'payment_processor' => 128,
            'payment_reason' => 255,
        ];
    }

    /**
     * The stored counterparties as a list. Total: null, invalid JSON, an
     * object or a scalar all give [] (the column is a JSON string, not cast).
     *
     * @return list<array>
     */
    public function counterpartyList(): array
    {
        $raw = $this->getAttribute('counterparties');
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PlaidAccount::class, 'plaid_account_id');
    }
}
