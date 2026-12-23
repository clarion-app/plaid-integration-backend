<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The liability detail of one card or loan account (data-model.md). Bridged.
 * Its id is DeterministicId::liability(user_id, plaid account id), assigned
 * by the writer (never mass-assigned).
 *
 * Dates are stored and read as plain Y-m-d strings. `aprs` is a JSON string
 * and is deliberately not cast: the bridge publishes toArray(), and a peer
 * binds each key as a column value. No $with and no $appends, so a relation
 * never rides along into the published array.
 */
class PlaidLiability extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText, HasOrderedUuids, SoftDeletes;

    /** The most APR entries kept for one card. */
    public const MAX_APRS = 16;

    protected $table = 'plaid_liabilities';

    protected $stream = 'plaid_liabilities';

    protected $fillable = [
        'user_id',
        'plaid_item_id',
        'plaid_account_id',
        'kind',
        'aprs',
        'is_overdue',
        'last_payment_amount',
        'last_payment_date',
        'last_statement_balance',
        'last_statement_issue_date',
        'minimum_payment_amount',
        'next_payment_due_date',
        'interest_rate_percentage',
        'interest_rate_type',
        'origination_principal_amount',
        'origination_date',
        'outstanding_interest_amount',
        'expected_payoff_date',
        'loan_name',
        'loan_status_type',
        'loan_status_end_date',
        'repayment_plan_type',
        'repayment_plan_description',
        'maturity_date',
        'next_monthly_payment',
        'past_due_amount',
        'current_late_fee',
        'escrow_balance',
        'loan_type_description',
        'loan_term',
        'received_at',
    ];

    protected $casts = [
        'last_payment_amount'          => PlainDecimalCast::class.':4',
        'last_statement_balance'       => PlainDecimalCast::class.':4',
        'minimum_payment_amount'       => PlainDecimalCast::class.':4',
        'origination_principal_amount' => PlainDecimalCast::class.':4',
        'outstanding_interest_amount'  => PlainDecimalCast::class.':4',
        'next_monthly_payment'         => PlainDecimalCast::class.':4',
        'past_due_amount'              => PlainDecimalCast::class.':4',
        'current_late_fee'             => PlainDecimalCast::class.':4',
        'escrow_balance'               => PlainDecimalCast::class.':4',
        'interest_rate_percentage'     => PlainDecimalCast::class.':6',
        'is_overdue'                   => 'boolean',
        'received_at'                  => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'kind'                       => 16,
            'interest_rate_type'         => 16,
            'loan_name'                  => 255,
            'loan_status_type'           => 32,
            'repayment_plan_type'        => 48,
            'repayment_plan_description' => 255,
            'loan_type_description'      => 255,
            'loan_term'                  => 64,
        ];
    }

    /**
     * The stored APR entries. Total: null, invalid JSON, an object or a
     * scalar give [], and an entry that is not an object is skipped.
     *
     * @return list<array{type: string, percentage: ?string, balance_subject_to_apr: ?string, interest_charge_amount: ?string}>
     */
    public function aprList(): array
    {
        $raw = $this->getAttribute('aprs');
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }

        $list = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                continue;
            }

            $list[] = [
                'type'                   => is_string($entry['type'] ?? null) ? $entry['type'] : '',
                'percentage'             => self::textOrNull($entry['percentage'] ?? null),
                'balance_subject_to_apr' => self::textOrNull($entry['balance_subject_to_apr'] ?? null),
                'interest_charge_amount' => self::textOrNull($entry['interest_charge_amount'] ?? null),
            ];
        }

        return $list;
    }

    private static function textOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PlaidItem::class, 'plaid_item_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PlaidAccount::class, 'plaid_account_id');
    }
}
