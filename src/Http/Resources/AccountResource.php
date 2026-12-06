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
            ->with(['item' => fn ($query) => $query->withTrashed(), 'item.syncState', 'item.actionMemos', 'balanceRead'])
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
