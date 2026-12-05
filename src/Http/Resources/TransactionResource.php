<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of GET /transactions (contracts/api.md §Transactions). The amount
 * keeps Plaid's sign as a decimal string; `direction` is derived from it
 * with bcmath (positive = money out, research R4), never a float.
 *
 * @mixin PlaidTransaction
 */
class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var PlaidTransaction $tx */
        $tx = $this->resource;
        $account = $tx->account;

        return [
            'id'                   => $tx->id,
            'account_id'           => $tx->plaid_account_id,
            'account_name'         => $account?->name,
            'date'                 => $tx->date,
            'authorized_date'      => $tx->authorized_date,
            'name'                 => $tx->name,
            'merchant_name'        => $tx->merchant_name,
            'amount'               => $tx->amount,
            'direction'            => bccomp((string) $tx->amount, '0', 4) > 0 ? 'out' : 'in',
            'currency_code'        => $tx->currency_code,
            'category_primary'     => $tx->category_primary,
            'category_detailed'    => $tx->category_detailed,
            'pending'              => (bool) $tx->pending,
            'account_disconnected' => (bool) $account?->item?->isDisconnected(),
            'payment_channel'      => $tx->payment_channel,
            'merchant_website'     => $tx->merchant_website,
            'merchant_entity_id'   => $tx->merchant_entity_id,
            'category_confidence'  => $tx->category_confidence,
            'transaction_datetime' => self::zulu($tx->getRawOriginal('transaction_datetime')),
            'authorized_datetime'  => self::zulu($tx->getRawOriginal('authorized_datetime')),
            'check_number'         => $tx->check_number,
            'account_owner'        => $tx->account_owner,
            'original_description' => $tx->original_description,
            'location'             => [
                'address'      => $tx->location_address,
                'city'         => $tx->location_city,
                'region'       => $tx->location_region,
                'postal_code'  => $tx->location_postal_code,
                'country'      => $tx->location_country,
                'store_number' => $tx->location_store_number,
                'lat'          => $tx->location_lat,
                'lon'          => $tx->location_lon,
            ],
            'payment_meta'         => [
                'reference_number'  => $tx->payment_reference_number,
                'ppd_id'            => $tx->payment_ppd_id,
                'payee'             => $tx->payment_payee,
                'payer'             => $tx->payment_payer,
                'by_order_of'       => $tx->payment_by_order_of,
                'payment_method'    => $tx->payment_method,
                'payment_processor' => $tx->payment_processor,
                'reason'            => $tx->payment_reason,
            ],
            'counterparties'       => $this->counterparties($tx),
            'logo_id'              => $tx->getAttribute('served_logo_id'),
        ];
    }

    /** The five served keys of each stored counterparty; the logo address is never served. */
    private function counterparties(PlaidTransaction $tx): array
    {
        $out = [];
        foreach ($tx->counterpartyList() as $item) {
            if (!is_array($item)) {
                continue;
            }
            $out[] = [
                'name'             => $item['name'] ?? null,
                'type'             => $item['type'] ?? null,
                'website'          => $item['website'] ?? null,
                'entity_id'        => $item['entity_id'] ?? null,
                'confidence_level' => $item['confidence_level'] ?? null,
            ];
        }

        return $out;
    }

    /** The stored UTC value as an ISO 8601 instant, read as UTC whatever the app time zone. */
    private static function zulu(mixed $raw): ?string
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d H:i:s', substr($raw, 0, 19), 'UTC');
        } catch (\Throwable) {
            return null;
        }

        return $parsed === false ? null : $parsed->toIso8601ZuluString();
    }
}
