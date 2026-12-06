<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Sync\BalanceReadState;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Account resource (contracts/api.md §GET /items). Money is a decimal
 * string, never a JSON number.
 *
 * @mixin PlaidAccount
 */
class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var PlaidAccount $account */
        $account = $this->resource;

        $limit = self::creditLimit($account);

        return [
            'id'                 => $account->id,
            'name'               => $account->name,
            'official_name'      => $account->official_name,
            'mask'               => $account->mask,
            'type'               => $account->type,
            'subtype'            => $account->subtype,
            'currency_code'      => $account->currency_code,
            'current_balance'    => $account->current_balance,
            'available_balance'  => $account->available_balance,
            'balance_updated_at' => ItemResource::iso($account->balance_updated_at),
            'balance_source'     => $account->balance_realtime_at !== null ? 'realtime' : 'cached',
            'balance_realtime_at' => ItemResource::iso($account->balance_realtime_at),
            'closed'             => $account->closed_at !== null,
            'disconnected'       => (bool) $account->item?->isDisconnected(),
            'credit_limit'       => $limit,
            'credit_utilization' => self::utilization($limit, $account->current_balance),
            'realtime_balance'   => $this->realtimeBalance($account),
            'liability'          => $this->liability($account),
        ];
    }

    /**
     * The account as it is now, with what an Account shows (the link, its
     * state and memos, the reading row), loaded for reading only: this
     * instance must never be saved, because the bridge publishes the saved
     * model's toArray() with every loaded relation.
     */
    public static function fresh(PlaidAccount $account): PlaidAccount
    {
        // The link is loaded even when a finished removal soft-deleted it, so
        // a reading that ends after the removal is still shown (stopped).
        return PlaidAccount::withTrashed()
            ->with(['item' => fn ($query) => $query->withTrashed(), 'item.syncState', 'item.actionMemos', 'balanceRead', 'liability'])
            ->find($account->id) ?? $account;
    }

    /** @return array<string, mixed> */
    private function realtimeBalance(PlaidAccount $account): array
    {
        $item = $account->item ?? PlaidItem::withTrashed()->findOrFail($account->plaid_item_id);
        $reading = $account->relationLoaded('balanceRead') ? $account->balanceRead : $account->balanceRead()->first();
        $memos = $item->relationLoaded('actionMemos') ? $item->actionMemos : $item->actionMemos()->get();

        return BalanceReadState::view(
            $reading,
            $item->relationLoaded('syncState') ? $item->syncState : $item->syncState()->first(),
            $item,
            $account,
            $memos->firstWhere('action', BalanceReadState::ACTION),
            ItemResource::hasSecret($item),
            ItemResource::keysChanged($item),
            Carbon::now(),
        );
    }

    /**
     * The stored liability detail, only for a card or a student or mortgage
     * loan; every key is always present and null means "not known". Amounts
     * are in the account's own currency and are never added together.
     *
     * @return array<string, mixed>|null
     */
    private function liability(PlaidAccount $account): ?array
    {
        $isLiability = $account->type === 'credit'
            || ($account->type === 'loan' && in_array($account->subtype, ['student', 'mortgage'], true));
        if (!$isLiability) {
            return null;
        }

        $row = $account->relationLoaded('liability') ? $account->liability : $account->liability()->first();
        if ($row === null) {
            return null;
        }

        $date = fn (string $key) => is_string($row->{$key}) ? substr($row->{$key}, 0, 10) : null;

        return [
            'kind'                         => $row->kind,
            'received_at'                  => ItemResource::iso($row->received_at),
            'is_overdue'                   => $row->is_overdue,
            'last_payment_amount'          => $row->last_payment_amount,
            'last_payment_date'            => $date('last_payment_date'),
            'last_statement_balance'       => $row->last_statement_balance,
            'last_statement_issue_date'    => $date('last_statement_issue_date'),
            'minimum_payment_amount'       => $row->minimum_payment_amount,
            'next_payment_due_date'        => $date('next_payment_due_date'),
            'aprs'                         => $row->aprList(),
            'interest_rate_percentage'     => $row->interest_rate_percentage,
            'interest_rate_type'           => $row->interest_rate_type,
            'origination_principal_amount' => $row->origination_principal_amount,
            'origination_date'             => $date('origination_date'),
            'outstanding_interest_amount'  => $row->outstanding_interest_amount,
            'expected_payoff_date'         => $date('expected_payoff_date'),
            'loan_name'                    => $row->loan_name,
            'loan_status_type'             => $row->loan_status_type,
            'loan_status_end_date'         => $date('loan_status_end_date'),
            'repayment_plan_type'          => $row->repayment_plan_type,
            'repayment_plan_description'   => $row->repayment_plan_description,
            'maturity_date'                => $date('maturity_date'),
            'next_monthly_payment'         => $row->next_monthly_payment,
            'past_due_amount'              => $row->past_due_amount,
            'current_late_fee'             => $row->current_late_fee,
            'escrow_balance'               => $row->escrow_balance,
            'loan_type_description'        => $row->loan_type_description,
            'loan_term'                    => $row->loan_term,
        ];
    }

    /** The stored limit, only for a credit account and only when above zero. */
    private static function creditLimit(PlaidAccount $account): ?string
    {
        $isCredit = $account->type === 'credit'
            || ($account->type === 'loan' && $account->subtype === 'line of credit');
        $limit = $account->credit_limit;
        if (!$isCredit || $limit === null || bccomp((string) $limit, '0', 4) <= 0) {
            return null;
        }

        return (string) $limit;
    }

    /** Integer percent, half up, not capped; a negative balance counts as 0. */
    private static function utilization(?string $limit, mixed $balance): ?int
    {
        if ($limit === null || $balance === null) {
            return null;
        }
        $used = bccomp((string) $balance, '0', 4) < 0 ? '0' : (string) $balance;
        $percent = bcdiv(bcmul($used, '100', 8), $limit, 8);

        return (int) bcadd($percent, '0.5', 0);
    }
}
