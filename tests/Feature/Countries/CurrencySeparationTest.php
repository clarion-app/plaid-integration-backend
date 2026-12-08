<?php

namespace Tests\Feature\Countries;

use ClarionApp\Backend\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Money in different currencies is never added together, and a change of the
 * country setting changes nothing about how it is shown: every amount keeps
 * its own currency code and no field of any response sums across currencies.
 * Links are made through POST /items and the queued first download.
 */
class CurrencySeparationTest extends TestCase
{
    use LinksInstitutions;

    /** @return array<string, array{0: string, 1: ?string, 2: ?string, 3: float, 4: float, 5: string}> key, iso code, unofficial code, balance, amount, expected code */
    private static function wallets(): array
    {
        return [
            'usd' => ['usd', 'USD', null, 100.5, 11.25, 'USD'],
            'gbp' => ['gbp', 'GBP', null, 200.25, 22.5, 'GBP'],
            'eur' => ['eur', 'EUR', null, 300.75, 33.75, 'EUR'],
            'btc' => ['btc', null, 'BTC', 1.5, 0.5, 'BTC'],
        ];
    }

    /** @return array<string, array{0: string}> the setting the links are made under */
    public static function settingsAtLinkTime(): array
    {
        return ['made under US' => ['US'], 'made under US,GB,FR' => ['US,GB,FR']];
    }

    private function makeWallets(User $owner): void
    {
        $n = 0;
        foreach (self::wallets() as [$key, $iso, $unofficial, $balance, $amount]) {
            $n++;
            $plaid = $this->scriptPlaidRoutes();
            $accountId = 'acc-cur-'.$key;
            $mask = sprintf('%04d', 4000 + $n);
            $account = PlaidResponses::account(
                $accountId,
                name: 'Wallet '.$key,
                mask: $mask,
                current: $balance,
                available: $balance,
                isoCurrencyCode: $iso,
                unofficialCurrencyCode: $unofficial,
            );
            $this->postItem(
                $owner,
                $plaid,
                $this->linkRequestBody('ins_cur_'.$key, 'Bank '.$key, [['id' => $accountId, 'mask' => $mask, 'type' => 'depository', 'subtype' => 'checking']], 'public-sandbox-cur-'.$key),
                'item-cur-'.$key,
                self::SENTINEL_ACCESS_TOKEN.'-cur-'.$key,
            )->assertStatus(201);
            $this->runQueuedSync($plaid, [
                PlaidResponses::syncPage(
                    added: [PlaidResponses::transaction('tx-cur-'.$key, $accountId, amount: $amount, isoCurrencyCode: $iso, unofficialCurrencyCode: $unofficial)],
                    nextCursor: 'cursor-cur-'.$key,
                    updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
                ),
            ], [$account]);
        }
    }

    /** @return array{items: array, transactions: array} */
    private function read(User $owner): array
    {
        $items = $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk();
        $transactions = $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk();

        return ['items' => $items->json(), 'transactions' => $transactions->json()];
    }

    /** @return list<string> every key at any depth whose name says it adds things up */
    private function summingKeys(mixed $value, string $path = ''): array
    {
        $found = [];
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                $here = $path.'/'.$key;
                if (is_string($key) && preg_match('/total|sum|combined|aggregate|net_worth|grand/i', $key) === 1) {
                    $found[] = $here;
                }
                $found = array_merge($found, $this->summingKeys($inner, $here));
            }
        }

        return $found;
    }

    #[DataProvider('settingsAtLinkTime')]
    #[Test]
    public function every_amount_keeps_its_own_currency_and_none_is_summed_across_currencies(string $madeUnder): void
    {
        config(['plaid-integration.country_codes' => $madeUnder]);
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->makeWallets($owner);

        $reference = null;
        foreach (['US', 'US,GB,FR'] as $reading) {
            config(['plaid-integration.country_codes' => $reading]);
            $response = $this->read($owner);

            $rows = $response['items']['data'];
            $this->assertCount(4, $rows, 'every link is listed');
            $balances = [];
            foreach ($rows as $row) {
                $this->assertArrayHasKey('accounts', $row);
                $this->assertCount(1, $row['accounts']);
                $account = $row['accounts'][0];
                $this->assertArrayHasKey('currency_code', $account);
                $balances[$account['name']] = [$account['currency_code'], (float) $account['current_balance']];
            }
            $expected = [];
            foreach (self::wallets() as [$key, , , $balance, , $code]) {
                $expected['Wallet '.$key] = [$code, $balance];
            }
            $this->assertEquals($expected, $balances, "reading under {$reading}: each balance carries its own currency");

            $transactions = $response['transactions']['data'];
            $this->assertCount(4, $transactions, 'every transaction is listed');
            $amounts = [];
            foreach ($transactions as $transaction) {
                $this->assertArrayHasKey('currency_code', $transaction);
                $amounts[$transaction['account_name']] = [$transaction['currency_code'], (float) $transaction['amount']];
            }
            $expectedAmounts = [];
            foreach (self::wallets() as [$key, , , , $amount, $code]) {
                $expectedAmounts['Wallet '.$key] = [$code, $amount];
            }
            $this->assertEquals($expectedAmounts, $amounts, "reading under {$reading}: each amount carries its own currency");

            $this->assertSame([], $this->summingKeys($response['items']), 'no field of GET /items adds amounts up');
            $this->assertSame(['/meta/total'], $this->summingKeys($response['transactions']), 'the only total is the row count');
            $this->assertSame(4, $response['transactions']['meta']['total'], 'and it counts rows, not money');
            $this->assertSame(['page', 'per_page', 'total'], array_keys($response['transactions']['meta']));

            // The setting moves nothing in how money is shown.
            $shape = json_encode($response);
            if ($reference === null) {
                $reference = $shape;
            }
            $this->assertSame($reference, $shape, "the responses are the same under {$reading}");
        }
    }
}
