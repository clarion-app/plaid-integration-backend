<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The five ways a user asks for a link token (new link, repair, accounts,
 * and consent for two products), each prepared the way the user gets there:
 * a link made through POST /items and the queued download, and for a repair a
 * download the bank refused. Every request goes to the stand-in.
 *
 * For a Tests\TestCase. It brings DrivesCountryTokens along.
 */
trait AsksInEveryMode
{
    use DrivesCountryTokens;

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function modes(): array
    {
        return [
            'new link'            => ['new', null],
            'repair'              => ['repair', null],
            'accounts'            => ['accounts', null],
            'consent liabilities' => ['consent', 'liabilities'],
            'consent statements'  => ['consent', 'statements'],
        ];
    }

    /**
     * The user and the body of the request for $mode. The stand-in is bound
     * and has no answers scripted for the token path yet.
     *
     * @return array{0: User, 1: array<string, string>, 2: ?string} user, request body, link id
     */
    protected function askerFor(string $mode, ?string $product, string|array|null $setting = 'US'): array
    {
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));
        $owner = $this->ownerWithKeys();
        if ($mode === 'new') {
            config(['plaid-integration.country_codes' => $setting]);

            return [$owner, [], null];
        }

        $itemId = $this->linkUnder($owner, 'ask', $setting);
        if ($mode === 'repair') {
            $this->breakTheLogin($itemId);

            return [$owner, ['item_id' => $itemId], $itemId];
        }
        if ($mode === 'accounts') {
            return [$owner, ['item_id' => $itemId, 'mode' => 'accounts'], $itemId];
        }

        return [$owner, ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product], $itemId];
    }

    /** What Plaid would say about a language it no longer lists, echoing the request with its secrets. */
    protected function languageRefusal(string $type = 'INVALID_REQUEST', string $code = 'INVALID_FIELD'): array
    {
        return $this->refusal($type, $code) + [
            'error_message' => 'language must be one of the supported values; request made with secret '.self::SENTINEL_SECRET.' and access_token '.self::SENTINEL_ACCESS_TOKEN,
        ];
    }

    /** The same, for the countries. */
    protected function countryRefusal(): array
    {
        return $this->refusal('INVALID_REQUEST', 'INVALID_FIELD') + [
            'error_message' => 'country_codes contains a value that is not supported; secret '.self::SENTINEL_SECRET,
        ];
    }

    /** @return string the tables that could hold what a request carried, as text */
    protected function writtenRows(): string
    {
        $dump = [];
        foreach (['plaid_items', 'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos'] as $table) {
            $dump[$table] = DB::table($table)->get()->all();
        }

        return json_encode($dump);
    }
}
