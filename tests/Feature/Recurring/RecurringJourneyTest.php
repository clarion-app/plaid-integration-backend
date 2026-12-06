<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The first streams of a link, from a link made the way a user makes it
 * (POST /items and its queued first download), asked for by the real
 * `plaid:check-recurring` and read through the real endpoints (spec 143 G1,
 * G19, SC-001, FR-001/002/004/005/009, US1 scenarios 1, 2, 5 and 6, QS §3).
 * Plaid is scripted at the HTTP transport; nothing under test is replaced.
 */
class RecurringJourneyTest extends TestCase
{
    use ChecksRecurring;

    private const T0 = '2026-12-05 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** The transactions the link holds: the streams below name them by Plaid id. */
    private function heldTransactions(): array
    {
        return [
            PlaidResponses::transaction('txn-pay-1', 'acc-1', amount: -2500.5, date: '2026-09-01', name: 'ACME PAYROLL', merchantName: 'Acme Payroll'),
            PlaidResponses::transaction('txn-pay-2', 'acc-1', amount: -2500.5, date: '2026-10-01', name: 'ACME PAYROLL', merchantName: 'Acme Payroll'),
            PlaidResponses::transaction('txn-pay-3', 'acc-1', amount: -2500.5, date: '2026-11-01', name: 'ACME PAYROLL', merchantName: 'Acme Payroll'),
            PlaidResponses::transaction('txn-rent-1', 'acc-1', amount: 1200, date: '2026-10-03', name: 'BIG LANDLORD', merchantName: 'Big Landlord'),
            PlaidResponses::transaction('txn-rent-2', 'acc-1', amount: 1200, date: '2026-11-03', name: 'BIG LANDLORD', merchantName: 'Big Landlord'),
            PlaidResponses::transaction('txn-coffee-a-1', 'acc-1', amount: 4.5, date: '2026-11-09', name: 'FIXTURE COFFEE CARD'),
            PlaidResponses::transaction('txn-coffee-a-2', 'acc-1', amount: 4.5, date: '2026-11-10', name: 'FIXTURE COFFEE CARD'),
            PlaidResponses::transaction('txn-coffee-a-3', 'acc-1', amount: 4.5, date: '2026-11-10', name: 'FIXTURE COFFEE CARD'),
            PlaidResponses::transaction('txn-coffee-b-1', 'acc-2', amount: 3.25, date: '2026-11-10', name: 'FIXTURE COFFEE SAVINGS'),
            PlaidResponses::transaction('txn-coffee-b-2', 'acc-2', amount: 3.25, date: '2026-11-09', name: 'FIXTURE COFFEE SAVINGS'),
            PlaidResponses::transaction('txn-eur-1', 'acc-2', amount: 9.99, date: '2026-10-20', name: 'EURO STREAMING', isoCurrencyCode: 'EUR'),
        ];
    }

    /** @return array{0: list<array>, 1: list<array>} inflow and outflow streams as Plaid answers on the first request */
    private function firstAnswer(): array
    {
        $inflow = [
            PlaidResponses::stream([
                'stream_id'       => 'PLAID-STREAM-SALARY',
                'transaction_ids' => ['txn-pay-1', 'txn-pay-2', 'txn-pay-3', 'txn-not-held-yet'],
            ]),
            // Reported inactive: stored ended, however recent its last date.
            PlaidResponses::stream([
                'stream_id'           => 'PLAID-STREAM-REFUND',
                'description'         => 'ZED REFUND',
                'merchant_name'       => 'Zed',
                'is_active'           => false,
                'last_date'           => '2026-10-15',
                'predicted_next_date' => '2026-11-15',
                'average_amount'      => ['amount' => -40],
                'last_amount'         => ['amount' => -40],
                'transaction_ids'     => [],
            ]),
            // Reported active but TOMBSTONED: also ended.
            PlaidResponses::stream([
                'stream_id'           => 'PLAID-STREAM-TOMB',
                'description'         => 'OLD GIG',
                'merchant_name'       => null,
                'is_active'           => true,
                'status'              => 'TOMBSTONED',
                'last_date'           => '2026-11-20',
                'predicted_next_date' => '2026-12-20',
                'transaction_ids'     => [],
            ]),
        ];

        $outflow = [
            PlaidResponses::stream([
                'stream_id'                 => 'PLAID-STREAM-RENT',
                'description'               => 'BIG LANDLORD',
                'merchant_name'             => 'Big Landlord',
                'personal_finance_category' => ['primary' => 'RENT_AND_UTILITIES', 'detailed' => 'RENT_AND_UTILITIES_RENT'],
                'average_amount'            => ['amount' => 1200],
                'last_amount'               => ['amount' => 1200],
                'first_date'                => '2026-10-03',
                'last_date'                 => '2026-11-03',
                'predicted_next_date'       => '2026-12-03',
                'transaction_ids'           => ['txn-rent-1', 'txn-rent-2'],
            ]),
            // The same merchant on two accounts of the link: two streams.
            PlaidResponses::stream([
                'stream_id'       => 'PLAID-STREAM-COFFEE-A',
                'account_id'      => 'acc-1',
                'description'     => 'FIXTURE COFFEE CARD',
                'merchant_name'   => 'Fixture Coffee',
                'frequency'       => 'WEEKLY',
                'average_amount'  => ['amount' => 4.5],
                'last_amount'     => ['amount' => 4.5],
                'last_date'       => '2026-11-10',
                'transaction_ids' => ['txn-coffee-a-1', 'txn-coffee-a-2', 'txn-coffee-a-3'],
            ]),
            PlaidResponses::stream([
                'stream_id'       => 'PLAID-STREAM-COFFEE-B',
                'account_id'      => 'acc-2',
                'description'     => 'FIXTURE COFFEE SAVINGS',
                'merchant_name'   => 'Fixture Coffee',
                'frequency'       => 'BIWEEKLY',
                'average_amount'  => ['amount' => 3.25],
                'last_amount'     => ['amount' => 3.25],
                'last_date'       => '2026-11-10',
                'transaction_ids' => ['txn-coffee-b-1', 'txn-coffee-b-2'],
            ]),
            // A second currency: shown as its own, never combined.
            PlaidResponses::stream([
                'stream_id'       => 'PLAID-STREAM-EUR',
                'account_id'      => 'acc-2',
                'description'     => 'EURO STREAMING',
                'merchant_name'   => 'Euro Streaming',
                'frequency'       => 'SEMI_MONTHLY',
                'average_amount'  => ['amount' => 9.99, 'iso_currency_code' => 'EUR'],
                'last_amount'     => ['amount' => 10.49, 'iso_currency_code' => 'EUR'],
                'last_date'       => '2026-10-20',
                'transaction_ids' => ['txn-eur-1'],
            ]),
            // No last date: sorts last among the active outflows.
            PlaidResponses::stream([
                'stream_id'       => 'PLAID-STREAM-NODATE',
                'description'     => 'MYSTERY BILL',
                'merchant_name'   => null,
                'frequency'       => 'ANNUALLY',
                'status'          => 'EARLY_DETECTION',
                'last_date'       => PlaidResponses::OMIT,
                'transaction_ids' => [],
            ]),
        ];

        return [$inflow, $outflow];
    }

    /** Link with history complete, streams scripted, the command run once. */
    private function linkAndAskOnce(): string
    {
        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->heldTransactions());
        [$inflow, $outflow] = $this->firstAnswer();
        $this->answerStreams($this->plaid, $inflow, $outflow);
        $this->runRecurringCheck();

        return $itemId;
    }

    /** @param array<string, mixed> $expected */
    private function assertStream(array $expected, array $actual, string $label): void
    {
        $this->assertEqualsCanonicalizing(self::STREAM_KEYS, array_keys($actual), "{$label}: exactly the keys of API's RecurringStream");
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $actual[$key], "{$label}: {$key}");
        }
    }

    /** @return array<string, array> the rows of GET /transactions keyed by row id */
    private function transactionRows(): array
    {
        $rows = [];
        $data = $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions?per_page=100'))->assertOk()->json('data');
        foreach ($data as $row) {
            $rows[$row['id']] = $row;
        }

        return $rows;
    }

    #[Test]
    public function before_history_completes_nothing_is_asked_and_the_link_says_the_streams_are_not_available_yet(): void
    {
        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->heldTransactions(), historyComplete: false);
        [$inflow, $outflow] = $this->firstAnswer();
        $this->answerStreams($this->plaid, $inflow, $outflow);

        $this->runRecurringCheck();
        $this->travel(2)->hours();
        $this->runRecurringCheck();

        $this->assertSame([], $this->streamRequests($this->plaid), 'no request while the first history is still downloading');
        $body = $this->recurringList($this->owner)->assertOk()->json();
        $this->assertSame([], $body['data']);
        $this->assertCount(1, $body['links']);
        $this->assertSame([
            'item_id'          => $itemId,
            'institution_name' => 'First Platypus Bank',
            'state'            => 'waiting',
            'reason'           => null,
            'message'          => self::NOT_YET_SENTENCE,
            'received_at'      => null,
            'next_check_at'    => null,
        ], $body['links'][0]);

        // History completes: the very next run asks, and only then.
        $this->downloadAgain($itemId, $this->plaid);
        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($this->plaid), 'asked once the history is complete');
    }

    #[Test]
    public function the_first_streams_after_history_are_asked_once_and_listed_inflows_first_with_every_value(): void
    {
        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->heldTransactions());
        [$inflow, $outflow] = $this->firstAnswer();
        $this->answerStreams($this->plaid, $inflow, $outflow);

        $this->runRecurringCheck();

        $requests = $this->streamRequests($this->plaid);
        $this->assertCount(1, $requests, 'one request for the link');
        $this->assertEquals([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
        ], $requests[0], 'exactly the keys, the secret and the access token, nothing else');
        $this->plaid->assertNoSecretInRequestsExcept([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
        $this->assertSame([], $this->plaid->unscriptedCalls());

        $body = $this->recurringList($this->owner)->assertOk()->json();
        $this->assertSame(['data', 'links'], array_keys($body));
        $rows = $body['data'];
        $this->assertSame(8, count($rows), 'three inflows and five outflows');
        $uid = (string) $this->owner->id;

        $salary = $rows[0];
        $this->assertStream([
            'id'                           => $this->streamUuid($uid, 'PLAID-STREAM-SALARY'),
            'item_id'                      => $itemId,
            'account_id'                   => DeterministicId::account($uid, 'acc-1'),
            'account_name'                 => 'Fixture Checking',
            'account_mask'                 => '1111',
            'institution_name'             => 'First Platypus Bank',
            'direction'                    => 'in',
            'description'                  => 'ACME PAYROLL',
            'merchant_name'                => 'Acme Payroll',
            'frequency'                    => 'monthly',
            'category_primary'             => 'INCOME',
            'category_detailed'            => 'INCOME_WAGES',
            'average_amount'               => '2500.5000',
            'average_currency'             => 'USD',
            'average_currency_is_official' => true,
            'last_amount'                  => '2500.5000',
            'last_currency'                => 'USD',
            'last_currency_is_official'    => true,
            'first_date'                   => '2026-01-01',
            'last_date'                    => '2026-11-01',
            'predicted_next_date'          => '2026-12-01',
            'state'                        => 'active',
            'ended_at'                     => null,
            'end_reason'                   => null,
            'plaid_status'                 => 'mature',
            'logo_id'                      => null,
            'link_removed'                 => false,
        ], $salary, 'salary');

        $rent = null;
        foreach ($rows as $row) {
            if ($row['id'] === $this->streamUuid($uid, 'PLAID-STREAM-RENT')) {
                $rent = $row;
            }
        }
        $this->assertNotNull($rent, 'the rent stream is listed');
        $this->assertStream([
            'id'                => $this->streamUuid($uid, 'PLAID-STREAM-RENT'),
            'direction'         => 'out',
            'description'       => 'BIG LANDLORD',
            'frequency'         => 'monthly',
            'category_primary'  => 'RENT_AND_UTILITIES',
            'average_amount'    => '1200.0000',
            'last_amount'       => '1200.0000',
            'first_date'        => '2026-10-03',
            'last_date'         => '2026-11-03',
            'predicted_next_date' => '2026-12-03',
            'state'             => 'active',
        ], $rent, 'rent (money out is a magnitude with no sign)');

        $frequencies = [];
        foreach ($rows as $row) {
            $frequencies[$row['description']] = [$row['frequency'], $row['plaid_status']];
        }
        $this->assertSame(['weekly', 'mature'], $frequencies['FIXTURE COFFEE CARD']);
        $this->assertSame(['biweekly', 'mature'], $frequencies['FIXTURE COFFEE SAVINGS']);
        $this->assertSame(['semi_monthly', 'mature'], $frequencies['EURO STREAMING']);
        $this->assertSame(['annually', 'early_detection'], $frequencies['MYSTERY BILL']);
        $this->assertSame(['monthly', 'tombstoned'], $frequencies['OLD GIG']);

        $this->assertCount(1, $body['links']);
        $this->assertSame(array_values(self::LINK_KEYS), array_keys($body['links'][0]), 'API RecurringLink keys, in order');
        $this->assertSame([
            'item_id'          => $itemId,
            'institution_name' => 'First Platypus Bank',
            'state'            => 'current',
            'reason'           => null,
            'message'          => null,
            'received_at'      => Carbon::now()->toIso8601ZuluString(),
            'next_check_at'    => null,
        ], $body['links'][0]);

        // A run right after the first, and every run inside the hour, asks nothing.
        $this->runRecurringCheck();
        $this->travel(30)->minutes();
        $this->runRecurringCheck();
        $this->travel(29)->minutes();
        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($this->plaid), 'interval and owed rule a hold every later run');
    }

    #[Test]
    public function the_list_is_ordered_inflows_first_then_active_before_ended_then_newest_last_date_then_description_then_id(): void
    {
        $this->linkAndAskOnce();

        $order = array_map(fn (array $row) => $row['description'], $this->recurringList($this->owner)->assertOk()->json('data'));

        $this->assertSame([
            'ACME PAYROLL',            // in, active, 2026-11-01
            'OLD GIG',                 // in, ended (tombstoned), 2026-11-20: ended after every active one however new
            'ZED REFUND',              // in, ended (inactive), 2026-10-15
            'FIXTURE COFFEE CARD',     // out, active, 2026-11-10; description breaks the tie with the next
            'FIXTURE COFFEE SAVINGS',  // out, active, 2026-11-10
            'BIG LANDLORD',            // out, active, 2026-11-03
            'EURO STREAMING',          // out, active, 2026-10-20
            'MYSTERY BILL',            // out, active, no last date: nulls last
        ], $order);
    }

    #[Test]
    public function streams_reported_inactive_or_tombstoned_are_stored_ended_and_served_with_no_next_date(): void
    {
        $this->linkAndAskOnce();
        $uid = (string) $this->owner->id;
        $now = Carbon::now()->toIso8601ZuluString();

        $rows = $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'));

        foreach (['PLAID-STREAM-REFUND' => 'mature', 'PLAID-STREAM-TOMB' => 'tombstoned'] as $plaidId => $status) {
            $row = $rows[$this->streamUuid($uid, $plaidId)] ?? $this->fail("{$plaidId} is not listed");
            $this->assertSame('ended', $row['state'], $plaidId);
            $this->assertSame($now, $row['ended_at'], "{$plaidId}: ended when Clarion learnt of it");
            $this->assertSame('inactive', $row['end_reason'], $plaidId);
            $this->assertNull($row['predicted_next_date'], "{$plaidId}: an ended stream shows no next date");
            $this->assertSame($status, $row['plaid_status'], $plaidId);
        }

        $stored = DB::table('plaid_recurring_streams')->where('plaid_stream_id', 'PLAID-STREAM-REFUND')->first();
        $this->assertNotNull($stored->ended_at, 'stored ended');
        $this->assertSame('inactive', $stored->end_reason);
        $this->assertSame(8, DB::table('plaid_recurring_streams')->count());
        $this->assertSame(0, (int) DB::table('plaid_recurring_streams')->where('plaid_stream_id', 'PLAID-STREAM-SALARY')->whereNotNull('ended_at')->count(), 'an active stream stays active');
    }

    #[Test]
    public function two_currencies_are_shown_each_in_its_own_currency_and_no_total_of_any_kind_exists(): void
    {
        $this->linkAndAskOnce();
        $uid = (string) $this->owner->id;

        $body = $this->recurringList($this->owner)->assertOk()->json();
        $rows = $this->streamsByPlaidId($this->owner, $body['data']);
        $this->assertArrayHasKey($this->streamUuid($uid, 'PLAID-STREAM-EUR'), $rows, 'the euro stream is listed');
        $eur = $rows[$this->streamUuid($uid, 'PLAID-STREAM-EUR')];
        $this->assertSame('EUR', $eur['average_currency']);
        $this->assertSame('EUR', $eur['last_currency']);
        $this->assertSame('9.9900', $eur['average_amount']);
        $this->assertSame('10.4900', $eur['last_amount'], 'the last amount keeps its own value');
        $this->assertTrue($eur['average_currency_is_official']);
        $this->assertSame('USD', $rows[$this->streamUuid($uid, 'PLAID-STREAM-RENT')]['average_currency']);

        $this->assertSame(['data', 'links'], array_keys($body), 'no total at the top level');
        $keys = [];
        array_walk_recursive($body, function ($value, $key) use (&$keys) {
            $keys[] = (string) $key;
        });
        foreach ($keys as $key) {
            // "count" as a word of the key: contracts/api.md's own keys include account_id, account_name and account_mask.
            $this->assertDoesNotMatchRegularExpression('/total|sum|combined|overall|net_|(^|_)count(_|$)/i', $key, "no key may be a total: {$key}");
        }
        foreach ([2500.5 + 1200 + 9.99, 1200 + 9.99, 2500.5 + 9.99] as $sum) {
            $this->assertStringNotContainsString((string) $sum, json_encode($body), 'no sum of amounts appears');
        }
    }

    #[Test]
    public function the_same_merchant_on_two_accounts_is_two_entries_each_with_its_own_account_and_transactions(): void
    {
        $this->linkAndAskOnce();
        $uid = (string) $this->owner->id;
        $rows = $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'));
        $this->assertArrayHasKey($this->streamUuid($uid, 'PLAID-STREAM-COFFEE-A'), $rows, 'both coffee streams are listed');
        $this->assertArrayHasKey($this->streamUuid($uid, 'PLAID-STREAM-COFFEE-B'), $rows, 'both coffee streams are listed');
        $a = $rows[$this->streamUuid($uid, 'PLAID-STREAM-COFFEE-A')];
        $b = $rows[$this->streamUuid($uid, 'PLAID-STREAM-COFFEE-B')];

        $this->assertSame('Fixture Coffee', $a['merchant_name']);
        $this->assertSame('Fixture Coffee', $b['merchant_name']);
        $this->assertNotSame($a['id'], $b['id']);
        $this->assertSame([DeterministicId::account($uid, 'acc-1'), 'Fixture Checking', '1111'], [$a['account_id'], $a['account_name'], $a['account_mask']]);
        $this->assertSame([DeterministicId::account($uid, 'acc-2'), 'Fixture Savings', '2222'], [$b['account_id'], $b['account_name'], $b['account_mask']]);

        $held = fn (array $stream) => array_map(fn (array $t) => $t['name'], $this->recurringDetail($this->owner, $stream['id'])->assertOk()->json('data.transactions'));
        $this->assertSame(['FIXTURE COFFEE CARD', 'FIXTURE COFFEE CARD', 'FIXTURE COFFEE CARD'], $held($a), 'the card stream groups only the card transactions');
        $this->assertSame(['FIXTURE COFFEE SAVINGS', 'FIXTURE COFFEE SAVINGS'], $held($b), 'the savings stream groups only the savings transactions');
    }

    #[Test]
    public function the_detail_lists_exactly_the_held_members_newest_first_rendered_as_the_transactions_list_renders_them(): void
    {
        $this->linkAndAskOnce();
        $uid = (string) $this->owner->id;
        $all = $this->transactionRows();
        $idOf = fn (string $plaidId) => DeterministicId::transaction($uid, $plaidId);

        $response = $this->recurringDetail($this->owner, $this->streamUuid($uid, 'PLAID-STREAM-SALARY'))->assertOk();
        $data = $response->json('data');

        $this->assertEqualsCanonicalizing(array_merge(self::STREAM_KEYS, ['transactions', 'link']), array_keys($data));
        $this->assertSame('ACME PAYROLL', $data['description']);
        $this->assertSame([$idOf('txn-pay-3'), $idOf('txn-pay-2'), $idOf('txn-pay-1')], array_column($data['transactions'], 'id'), 'only the held members (the id not yet downloaded is not listed), newest first');
        foreach ($data['transactions'] as $row) {
            $this->assertEqualsCanonicalizing(self::TRANSACTION_KEYS, array_keys($row), 'every key of a transaction row');
            $this->assertEquals($all[$row['id']], $row, 'rendered exactly as GET /transactions renders it');
        }
        $this->assertEqualsCanonicalizing(self::LINK_KEYS, array_keys($data['link']));
        $this->assertSame('current', $data['link']['state']);

        // Equal dates are ordered by id, descending.
        $coffee = $this->recurringDetail($this->owner, $this->streamUuid($uid, 'PLAID-STREAM-COFFEE-A'))->assertOk()->json('data.transactions');
        $ids = array_column($coffee, 'id');
        $expected = [$idOf('txn-coffee-a-2'), $idOf('txn-coffee-a-3')];
        rsort($expected);
        $this->assertSame(array_merge($expected, [$idOf('txn-coffee-a-1')]), $ids, 'date desc, then id desc');

        // Another id, a malformed id: 404.
        $missing = (string) Str::uuid();
        $this->recurringDetail($this->owner, $missing)->assertStatus(404)->assertExactJson(['message' => 'Not found.']);
        $this->actingAs($this->owner, 'api')->getJson($this->api('/recurring/not-a-uuid'))->assertStatus(404);
    }

    #[Test]
    public function a_streams_logo_is_the_served_logo_of_its_newest_held_member_among_its_last_five_ids(): void
    {
        $url = 'https://logos.example.test/recurring-newest.png';
        $pendingUrl = 'https://logos.example.test/recurring-pending.png';
        $image = (string) Str::uuid();

        $held = [];
        // L: the newest of six members has a served logo.
        foreach ([1, 2, 3, 4, 5, 6] as $i) {
            $held[] = PlaidResponses::transaction("lg-l-{$i}", 'acc-1', date: sprintf('2026-11-%02d', $i), name: 'LOGO L', logoUrl: $i === 6 ? $url : null);
        }
        // M: its newest member's logo is not served (pending); an older member's is.
        $held[] = PlaidResponses::transaction('lg-m-1', 'acc-1', date: '2026-11-01', name: 'LOGO M', logoUrl: $url);
        $held[] = PlaidResponses::transaction('lg-m-2', 'acc-1', date: '2026-11-02', name: 'LOGO M');
        $held[] = PlaidResponses::transaction('lg-m-3', 'acc-1', date: '2026-11-03', name: 'LOGO M', logoUrl: $pendingUrl);
        // N: the newest member is the FIRST of six ids, outside the last five.
        $held[] = PlaidResponses::transaction('lg-n-1', 'acc-1', date: '2026-12-01', name: 'LOGO N', logoUrl: $url);
        foreach ([2, 3, 4, 5, 6] as $i) {
            $held[] = PlaidResponses::transaction("lg-n-{$i}", 'acc-1', date: sprintf('2026-11-%02d', $i), name: 'LOGO N');
        }

        $this->linkTwoAccounts($this->owner, $this->plaid, $held);
        DB::table('plaid_merchant_logos')->updateOrInsert(['url' => $url], [
            'id' => (string) Str::uuid(), 'status' => 'stored', 'attempts' => 0, 'image_id' => $image,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('plaid_merchant_logos')->updateOrInsert(['url' => $pendingUrl], [
            'id' => (string) Str::uuid(), 'status' => 'pending', 'attempts' => 0, 'image_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->answerStreams($this->plaid, [], [
            PlaidResponses::stream(['stream_id' => 'LOGO-L', 'description' => 'LOGO L', 'transaction_ids' => array_map(fn ($i) => "lg-l-{$i}", [1, 2, 3, 4, 5, 6])]),
            PlaidResponses::stream(['stream_id' => 'LOGO-M', 'description' => 'LOGO M', 'transaction_ids' => ['lg-m-1', 'lg-m-2', 'lg-m-3']]),
            PlaidResponses::stream(['stream_id' => 'LOGO-N', 'description' => 'LOGO N', 'transaction_ids' => array_map(fn ($i) => "lg-n-{$i}", [1, 2, 3, 4, 5, 6])]),
        ]);
        $this->runRecurringCheck();

        $uid = (string) $this->owner->id;
        $rows = $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'));
        $this->assertCount(3, $rows);
        $this->assertSame($image, $rows[$this->streamUuid($uid, 'LOGO-L')]['logo_id'], 'the newest held member has a served logo');
        $this->assertNull($rows[$this->streamUuid($uid, 'LOGO-M')]['logo_id'], 'the newest member decides: its logo is not served');
        $this->assertNull($rows[$this->streamUuid($uid, 'LOGO-N')]['logo_id'], 'a member outside the last five ids does not count');
        $this->assertStringNotContainsString($url, json_encode($rows), 'never an address');
    }

    #[Test]
    public function filters_narrow_the_streams_and_the_links_and_a_malformed_value_is_refused_with_field_errors(): void
    {
        $mainId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->heldTransactions());
        $this->travel(1)->minutes();
        $secondId = $this->linkForRecurring($this->owner, $this->plaid, 'second');
        [$inflow, $outflow] = $this->firstAnswer();
        $this->answerStreamsWith($this->plaid, function (array $body) use ($inflow, $outflow) {
            return ($body['access_token'] ?? '') === $this->accessTokenFor('second')
                ? PlaidResponses::recurringGet([], [PlaidResponses::stream(['stream_id' => 'PLAID-STREAM-SECOND', 'account_id' => 'acc-second', 'description' => 'SECOND LINK BILL'])])
                : PlaidResponses::recurringGet($inflow, $outflow);
        });
        $this->runRecurringCheck();
        $uid = (string) $this->owner->id;

        $all = $this->recurringList($this->owner)->assertOk()->json();
        $this->assertCount(9, $all['data']);
        $this->assertSame([$mainId, $secondId], array_column($all['links'], 'item_id'), 'links ordered by creation');

        $byItem = $this->recurringList($this->owner, ['item_id' => $secondId])->assertOk()->json();
        $this->assertSame(['SECOND LINK BILL'], array_column($byItem['data'], 'description'));
        $this->assertSame([$secondId], array_column($byItem['links'], 'item_id'), 'links narrowed to the chosen link');

        $byAccount = $this->recurringList($this->owner, ['account_id' => DeterministicId::account($uid, 'acc-2')])->assertOk()->json();
        $this->assertSame(['FIXTURE COFFEE SAVINGS', 'EURO STREAMING'], array_column($byAccount['data'], 'description'));
        $this->assertSame([$mainId], array_column($byAccount['links'], 'item_id'), 'links narrowed to the account\'s link');

        foreach (['false', '0'] as $off) {
            $active = $this->recurringList($this->owner, ['include_ended' => $off])->assertOk()->json();
            $this->assertCount(7, $active['data'], "include_ended={$off} hides the two ended streams");
            $this->assertNotContains('ended', array_column($active['data'], 'state'));
            $this->assertCount(2, $active['links'], 'links are not narrowed by include_ended');
        }
        foreach (['true', '1'] as $on) {
            $this->assertCount(9, $this->recurringList($this->owner, ['include_ended' => $on])->assertOk()->json('data'), "include_ended={$on} keeps them");
        }

        $other = $this->makeUser();
        $foreign = $this->recurringList($other, ['item_id' => $mainId])->assertOk()->json();
        $this->assertSame([], $foreign['data'], 'another user\'s link id matches nothing');
        $this->assertSame([], $foreign['links']);

        $this->recurringList($this->owner, ['item_id' => 'not-a-uuid'])->assertStatus(422)->assertJsonValidationErrors(['item_id']);
        $this->recurringList($this->owner, ['account_id' => 'not-a-uuid'])->assertStatus(422)->assertJsonValidationErrors(['account_id']);
        $this->recurringList($this->owner, ['include_ended' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors(['include_ended']);
    }

    #[Test]
    public function nothing_in_either_body_carries_a_stream_id_a_transaction_id_list_a_user_a_secret_or_plaid_text(): void
    {
        $this->linkAndAskOnce();
        $uid = (string) $this->owner->id;
        $list = $this->recurringList($this->owner)->assertOk()->getContent();
        $detail = $this->recurringDetail($this->owner, $this->streamUuid($uid, 'PLAID-STREAM-SALARY'))->assertOk()->getContent();
        $this->assertStringContainsString('ACME PAYROLL', $list, 'premise: streams were served');

        foreach (['list' => $list, 'detail' => $detail] as $name => $text) {
            foreach (['plaid_stream_id', 'transaction_ids', 'user_id', 'deleted_at', 'plaid_item_id', 'PLAID-STREAM-', 'txn-pay-', 'txn-not-held-yet', $uid,
                self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID,
                'req-recurring-get-1', 'is_user_modified', 'last_user_modified_datetime', 'updated_datetime', 'Transfer'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text, "{$name} must not carry '{$forbidden}'");
            }
        }
    }

    // ---- Later downloads (spec 143 T045: G2, SC-002, SC-003, FR-009/010, US2 scenarios 1-4, QS §3) ----

    /** @var array<string, array{0: string, 1: array}> plaid stream id => [direction, stream] as Plaid currently answers */
    private array $answered = [];

    private string $linkId = '';
    private Carbon $lastAsk;
    private int $changeCount = 0;

    /** The first answer, as the map the later steps edit. */
    private function startLater(): RecordingMultiChain
    {
        $bridge = $this->enableRecordingBridge();
        $this->linkId = $this->linkAndAskOnce();
        [$inflow, $outflow] = $this->firstAnswer();
        $this->answered = [];
        foreach ($inflow as $stream) {
            $this->answered[$stream['stream_id']] = ['in', $stream];
        }
        foreach ($outflow as $stream) {
            $this->answered[$stream['stream_id']] = ['out', $stream];
        }
        $this->lastAsk = Carbon::now();

        return $bridge;
    }

    /** @param array<string, mixed> $overrides nested objects (amounts) replace only the keys named */
    private function edit(string $plaidId, array $overrides): void
    {
        $stream = $this->answered[$plaidId][1];
        foreach ($overrides as $key => $value) {
            $stream[$key] = is_array($value) && !array_is_list($value) && is_array($stream[$key] ?? null)
                ? array_replace($stream[$key], $value)
                : $value;
        }
        $this->answered[$plaidId][1] = $stream;
    }

    /**
     * One later cycle: a download that brings a changed transaction (through
     * the production enqueue path and a real worker), then the next run after
     * the hour, with Plaid now answering `$this->answered`. Returns the time
     * the run was made.
     */
    private function changeThenAsk(RecordingMultiChain $bridge): Carbon
    {
        $this->changeCount++;
        $this->downloadAgain($this->linkId, $this->plaid, [
            PlaidResponses::transaction('txn-extra-'.$this->changeCount, 'acc-1', amount: 5, date: '2026-12-0'.min(9, $this->changeCount), name: 'EXTRA '.$this->changeCount, merchantName: null),
        ], cursor: 'cursor-later-'.$this->changeCount);
        $this->travelTo($this->lastAsk->copy()->addSeconds(3601));

        $inflow = [];
        $outflow = [];
        foreach ($this->answered as [$direction, $stream]) {
            $direction === 'in' ? $inflow[] = $stream : $outflow[] = $stream;
        }
        $this->answerStreams($this->plaid, $inflow, $outflow);
        $bridge->reset();
        $before = count($this->streamRequests($this->plaid));

        $this->runRecurringCheck();

        $this->assertCount($before + 1, $this->streamRequests($this->plaid), 'the change owed exactly one request, asked right after the hour');

        return $this->lastAsk = Carbon::now();
    }

    /** @return list<string> the ids of the streams published since the bridge was last reset */
    private function publishedStreamIds(RecordingMultiChain $bridge): array
    {
        $ids = array_values(array_unique(array_column(array_column($bridge->payloadsFor('plaid_recurring_streams'), 'tableData'), 'id')));
        sort($ids);

        return $ids;
    }

    /** @return array<string, array> the served streams by Plaid stream id, asserting every id ever shown is still listed (SC-003) */
    private function listedByPlaidId(array &$everShown): array
    {
        $uid = (string) $this->owner->id;
        $rows = $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'));
        $byPlaidId = [];
        foreach (array_unique(array_merge(array_keys($this->answered), array_keys($everShown))) as $plaidId) {
            $plaidId = (string) $plaidId;
            if (isset($rows[$this->streamUuid($uid, $plaidId)])) {
                $byPlaidId[$plaidId] = $rows[$this->streamUuid($uid, $plaidId)];
                $everShown[$plaidId] = true;
            }
        }
        foreach (array_keys($everShown) as $plaidId) {
            $this->assertArrayHasKey((string) $plaidId, $byPlaidId, "{$plaidId} was shown before and is still listed");
        }

        return $byPlaidId;
    }

    #[Test]
    public function a_later_download_and_a_run_after_the_hour_add_a_stream_and_update_only_the_one_that_changed(): void
    {
        $bridge = $this->startLater();
        $uid = (string) $this->owner->id;
        $everShown = [];
        $this->listedByPlaidId($everShown);
        $this->assertCount(8, $everShown, 'premise: the first answer showed eight streams');

        $this->answered['PLAID-STREAM-GYM'] = ['out', PlaidResponses::stream([
            'stream_id' => 'PLAID-STREAM-GYM', 'account_id' => 'acc-1', 'description' => 'NEW GYM', 'merchant_name' => 'New Gym',
            'average_amount' => ['amount' => 30], 'last_amount' => ['amount' => 30], 'transaction_ids' => [],
        ])];
        $this->edit('PLAID-STREAM-RENT', ['average_amount' => ['amount' => 1250], 'last_amount' => ['amount' => 1250]]);

        $this->changeThenAsk($bridge);

        $rows = $this->listedByPlaidId($everShown);
        $this->assertCount(9, $rows, 'the new stream appears');
        $this->assertSame('NEW GYM', $rows['PLAID-STREAM-GYM']['description']);
        $this->assertSame('active', $rows['PLAID-STREAM-GYM']['state']);
        $this->assertSame('1250.0000', $rows['PLAID-STREAM-RENT']['average_amount'], 'the changed amount is the new value');
        $this->assertSame('1250.0000', $rows['PLAID-STREAM-RENT']['last_amount']);
        $this->assertSame('2500.5000', $rows['PLAID-STREAM-SALARY']['average_amount'], 'an untouched stream is as before');

        $expected = [$this->streamUuid($uid, 'PLAID-STREAM-GYM'), $this->streamUuid($uid, 'PLAID-STREAM-RENT')];
        sort($expected);
        $this->assertSame($expected, $this->publishedStreamIds($bridge), 'only the new and the changed stream are published');
    }

    #[Test]
    public function a_stream_reported_inactive_is_ended_keeping_its_values_and_an_omitted_one_is_ended_as_vanished_and_never_deleted(): void
    {
        $bridge = $this->startLater();
        $uid = (string) $this->owner->id;
        $everShown = [];
        $this->listedByPlaidId($everShown);

        // Inactive: ended/inactive, last date and amounts kept, no next date.
        $this->edit('PLAID-STREAM-RENT', ['is_active' => false]);
        $inactiveAt = $this->changeThenAsk($bridge);
        $rows = $this->listedByPlaidId($everShown);
        $rent = $rows['PLAID-STREAM-RENT'];
        $this->assertSame('ended', $rent['state']);
        $this->assertSame('inactive', $rent['end_reason']);
        $this->assertSame($inactiveAt->toIso8601ZuluString(), $rent['ended_at'], 'ended when the run learnt of it');
        $this->assertSame('2026-11-03', $rent['last_date'], 'the last date is kept');
        $this->assertSame('1200.0000', $rent['average_amount'], 'the amounts are kept');
        $this->assertSame('1200.0000', $rent['last_amount']);
        $this->assertNull($rent['predicted_next_date'], 'no next date for an ended stream');
        $this->assertSame([$this->streamUuid($uid, 'PLAID-STREAM-RENT')], $this->publishedStreamIds($bridge), 'only that stream is published');

        // Omitted: ended/vanished, values and membership kept, the row not deleted.
        unset($this->answered['PLAID-STREAM-COFFEE-A']);
        $vanishedAt = $this->changeThenAsk($bridge);
        $rows = $this->listedByPlaidId($everShown);
        $coffee = $rows['PLAID-STREAM-COFFEE-A'];
        $this->assertSame('ended', $coffee['state']);
        $this->assertSame('vanished', $coffee['end_reason']);
        $this->assertSame($vanishedAt->toIso8601ZuluString(), $coffee['ended_at']);
        $this->assertSame('4.5000', $coffee['average_amount'], 'values kept');
        $this->assertSame('2026-11-10', $coffee['last_date']);
        $this->assertNull($coffee['predicted_next_date']);
        $stored = DB::table('plaid_recurring_streams')->where('plaid_stream_id', 'PLAID-STREAM-COFFEE-A')->first();
        $this->assertNotNull($stored, 'the row is still there');
        $this->assertNull($stored->deleted_at, 'not deleted, not even soft-deleted');
        $this->assertCount(3, $this->recurringDetail($this->owner, $coffee['id'])->assertOk()->json('data.transactions'), 'its membership is kept');
        $this->assertSame([$this->streamUuid($uid, 'PLAID-STREAM-COFFEE-A')], $this->publishedStreamIds($bridge));

        // Still absent from the next answer: unchanged and not published (something else changes so a run is owed).
        $this->edit('PLAID-STREAM-SALARY', ['last_amount' => ['amount' => -2600]]);
        $this->changeThenAsk($bridge);
        $again = $this->listedByPlaidId($everShown)['PLAID-STREAM-COFFEE-A'];
        $this->assertSame($coffee, $again, 'a vanished stream still absent is exactly as it was');
        $this->assertSame([$this->streamUuid($uid, 'PLAID-STREAM-SALARY')], $this->publishedStreamIds($bridge), 'only the stream that changed is published');
        $this->assertSame('2600.0000', $this->listedByPlaidId($everShown)['PLAID-STREAM-SALARY']['last_amount']);
    }

    #[Test]
    public function an_ended_stream_reported_active_is_active_again_and_one_reported_inactive_again_keeps_its_first_ended_at(): void
    {
        $bridge = $this->startLater();
        $uid = (string) $this->owner->id;
        $everShown = [];
        $before = $this->listedByPlaidId($everShown);
        $refund = $before['PLAID-STREAM-REFUND'];
        $this->assertSame('ended', $refund['state'], 'premise: ended on the first answer');
        $firstEndedAt = $refund['ended_at'];

        // Reported inactive again on a later answer: the first ended_at stays and the row is not saved.
        $this->changeThenAsk($bridge);
        $same = $this->listedByPlaidId($everShown)['PLAID-STREAM-REFUND'];
        $this->assertSame($firstEndedAt, $same['ended_at'], 'the first ended_at is kept');
        $this->assertSame('inactive', $same['end_reason']);
        $this->assertNotContains($this->streamUuid($uid, 'PLAID-STREAM-REFUND'), $this->publishedStreamIds($bridge), 'nothing changed on it, so nothing is published for it');

        // Reported active, with new current values: active again.
        $this->edit('PLAID-STREAM-REFUND', ['is_active' => true, 'last_date' => '2026-12-01', 'predicted_next_date' => '2027-01-01', 'last_amount' => ['amount' => -45], 'average_amount' => ['amount' => -42]]);
        $this->changeThenAsk($bridge);
        $back = $this->listedByPlaidId($everShown)['PLAID-STREAM-REFUND'];
        $this->assertSame('active', $back['state']);
        $this->assertNull($back['ended_at'], 'ended_at is cleared');
        $this->assertNull($back['end_reason'], 'end_reason is cleared');
        $this->assertSame('2027-01-01', $back['predicted_next_date'], 'the next date is shown again');
        $this->assertSame('2026-12-01', $back['last_date']);
        $this->assertSame('45.0000', $back['last_amount']);
        $this->assertSame('42.0000', $back['average_amount']);
        $this->assertSame([$this->streamUuid($uid, 'PLAID-STREAM-REFUND')], $this->publishedStreamIds($bridge));

        // A vanished stream that Plaid names again is active again too.
        unset($this->answered['PLAID-STREAM-EUR']);
        $this->changeThenAsk($bridge);
        $this->assertSame('vanished', $this->listedByPlaidId($everShown)['PLAID-STREAM-EUR']['end_reason'], 'premise: vanished');
        $this->answered['PLAID-STREAM-EUR'] = ['out', PlaidResponses::stream([
            'stream_id' => 'PLAID-STREAM-EUR', 'account_id' => 'acc-2', 'description' => 'EURO STREAMING', 'merchant_name' => 'Euro Streaming',
            'average_amount' => ['amount' => 9.99, 'iso_currency_code' => 'EUR'], 'last_amount' => ['amount' => 10.49, 'iso_currency_code' => 'EUR'],
            'last_date' => '2026-10-20', 'transaction_ids' => ['txn-eur-1'],
        ])];
        $this->changeThenAsk($bridge);
        $eur = $this->listedByPlaidId($everShown)['PLAID-STREAM-EUR'];
        $this->assertSame('active', $eur['state']);
        $this->assertNull($eur['ended_at']);
        $this->assertNull($eur['end_reason']);
    }

    #[Test]
    public function an_answer_identical_to_the_previous_one_publishes_no_stream_and_only_moves_the_links_received_time(): void
    {
        $bridge = $this->startLater();
        $everShown = [];
        $before = $this->listedByPlaidId($everShown);

        $at = $this->changeThenAsk($bridge);

        $this->assertSame([], $this->publishedStreamIds($bridge), 'no stream is published for an identical answer');
        $items = $bridge->payloadsFor('plaid_items');
        $this->assertCount(1, $items, 'the link is published once: its received time moved');
        $this->assertArrayHasKey('recurring_received_at', $items[0]['tableData']);
        $this->assertNotNull($items[0]['tableData']['recurring_received_at']);
        $this->assertSame($before, $this->listedByPlaidId($everShown), 'every served stream is as it was');
        $link = $this->recurringList($this->owner)->assertOk()->json('links.0');
        $this->assertSame($at->toIso8601ZuluString(), $link['received_at'], 'the link shows the new time');
        $this->assertSame('current', $link['state']);
    }

    // ---- Journeys from earlier state (Phase 8, T092, T093) ----

    /** Answer each link's streams request with one stream of its own account, told apart by the access token. */
    private function answerOneStreamPerLink(): void
    {
        $this->answerStreamsWith($this->plaid, function (array $body) {
            $key = substr((string) ($body['access_token'] ?? ''), strlen($this->accessTokenFor('')));

            return PlaidResponses::recurringGet([], [PlaidResponses::stream([
                'stream_id' => 'UP-'.$key, 'account_id' => 'acc-'.$key, 'description' => 'BILL '.$key, 'transaction_ids' => [],
            ])]);
        });
    }

    /** A download of a one-account link (made by linkForRecurring) that brings one new transaction. */
    private function changingDownload(string $itemId, string $key, int $n): void
    {
        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key.'-new-'.$n, 'acc-'.$key, amount: 3, date: '2026-12-04', name: 'NEW '.$n)],
                nextCursor: 'cursor-'.$key.'-new-'.$n,
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], [PlaidResponses::account('acc-'.$key, mask: $this->maskFor($key))]);
    }

    /**
     * Run the command every five minutes from $from + 5 minutes to $from + 70
     * minutes and return the offsets (in five-minute steps) at which the
     * number of requests went up.
     *
     * @return list<int>
     */
    private function ticksThatAsked(Carbon $from): array
    {
        $asked = [];
        for ($step = 1; $step <= 14; $step++) {
            $before = count($this->streamRequests($this->plaid));
            $this->travelTo($from->copy()->addMinutes(5 * $step));
            $this->runRecurringCheck();
            if (count($this->streamRequests($this->plaid)) > $before) {
                $asked[] = $step;
            }
        }

        return $asked;
    }

    #[Test]
    public function two_links_made_before_the_feature_are_asked_once_each_at_the_first_runs_and_then_follow_the_hourly_cadence(): void
    {
        $ids = [];
        foreach (['upa', 'upb'] as $key) {
            $ids[$key] = $this->linkForRecurring($this->owner, $this->plaid, $key);
            $this->predateRecurring($ids[$key]);
        }
        $this->answerOneStreamPerLink();
        $this->assertSame([], $this->streamRequests($this->plaid), 'premise: nothing has asked for streams');

        $this->travel(5)->minutes();
        $this->runRecurringCheck();
        $this->assertEqualsCanonicalizing([$this->accessTokenFor('upa'), $this->accessTokenFor('upb')], $this->streamRequestTokens($this->plaid), 'one request for each link at the first run');
        $firstAsk = Carbon::now();
        $this->assertSame(2, DB::table('plaid_recurring_streams')->count(), 'each link got its stream');

        $this->travel(5)->minutes();
        $this->runRecurringCheck();
        $this->assertCount(2, $this->streamRequests($this->plaid), 'the second run asks nothing: nothing changed');

        // Both links download something new within the hour.
        $this->travelTo($firstAsk->copy()->addMinutes(10));
        $this->changingDownload($ids['upa'], 'upa', 1);
        $this->changingDownload($ids['upb'], 'upb', 1);
        $this->assertCount(2, $this->streamRequests($this->plaid), 'premise: downloads ask nothing themselves');

        // Nothing inside the hour; both asked once at the first run after it (+65 min is step 13).
        $this->assertSame([13], $this->ticksThatAsked($firstAsk), 'asked at the first run after the hour and at no other');
        $this->assertCount(4, $this->streamRequests($this->plaid));
        $this->assertEqualsCanonicalizing(
            [$this->accessTokenFor('upa'), $this->accessTokenFor('upb')],
            array_slice($this->streamRequestTokens($this->plaid), 2),
            'once for each link'
        );

        // Only one link changes in the next hour: only that one is asked, once, after the hour.
        $secondAsk = $firstAsk->copy()->addMinutes(65);
        $this->travelTo($secondAsk->copy()->addMinutes(20));
        $this->changingDownload($ids['upa'], 'upa', 2);
        $this->assertSame([13], $this->ticksThatAsked($secondAsk), 'asked once, at the first run after the hour from the second ask');
        $this->assertCount(5, $this->streamRequests($this->plaid));
        $this->assertSame($this->accessTokenFor('upa'), $this->streamRequestTokens($this->plaid)[4], 'only the link that changed');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_link_still_downloading_its_first_history_at_the_upgrade_is_asked_nothing_until_it_completes_and_then_exactly_once(): void
    {
        $slow = $this->linkForRecurring($this->owner, $this->plaid, 'slow', historyComplete: false);
        $quick = $this->linkForRecurring($this->owner, $this->plaid, 'quick');
        $this->predateRecurring($slow);
        $this->predateRecurring($quick);
        $this->answerOneStreamPerLink();

        $this->travel(5)->minutes();
        $this->runRecurringCheck();
        $this->travel(2)->hours();
        $this->runRecurringCheck();
        $this->assertSame([$this->accessTokenFor('quick')], $this->streamRequestTokens($this->plaid), 'only the link whose history is complete was asked, once');

        $links = array_column($this->recurringList($this->owner)->assertOk()->json('links'), null, 'item_id');
        $this->assertSame(['waiting', self::NOT_YET_SENTENCE], [$links[$slow]['state'], $links[$slow]['message']]);
        $this->assertNull($links[$slow]['received_at']);

        // Its history completes through a real download.
        $this->syncAgain($slow, $this->plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-slow-done', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-slow', mask: $this->maskFor('slow'))]);
        $this->assertCount(1, $this->streamRequests($this->plaid), 'premise: the download asked nothing');

        $this->runRecurringCheck();
        $this->assertSame([$this->accessTokenFor('quick'), $this->accessTokenFor('slow')], $this->streamRequestTokens($this->plaid), 'exactly one request for it, at the first run after it completed');

        $this->travel(5)->minutes();
        $this->runRecurringCheck();
        $this->travel(10)->minutes();
        $this->runRecurringCheck();
        $this->assertCount(2, $this->streamRequests($this->plaid), 'and not again');
        $links = array_column($this->recurringList($this->owner)->assertOk()->json('links'), null, 'item_id');
        $this->assertSame('current', $links[$slow]['state']);
    }

    #[Test]
    public function a_failed_link_with_a_pending_retry_keeps_its_retry_and_its_ladder_while_its_streams_are_requested(): void
    {
        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->heldTransactions());
        $this->answerStreams($this->plaid, [], [PlaidResponses::stream(['stream_id' => 'RT-OUT', 'account_id' => 'acc-1', 'description' => 'RETRY BILL', 'transaction_ids' => ['txn-rent-1']])]);
        $this->runRecurringCheck();
        $firstAsk = Carbon::now();
        $this->assertCount(1, $this->streamRequests($this->plaid), 'premise: the first request');

        // A download brings a change, the next one fails the way Plaid fails.
        $this->travelTo($firstAsk->copy()->addMinutes(61));
        $this->downloadAgain($itemId, $this->plaid, [PlaidResponses::transaction('txn-rt-new', 'acc-1', amount: 5, date: '2026-12-04', name: 'RT NEW')], cursor: 'cursor-rt-1');
        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', status: 500)], $this->twoAccounts());
        $state = fn () => DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();
        $failedAt = Carbon::now();
        $this->assertSame('failed', $state()->status, 'premise: the download failed');
        $this->assertSame(1, (int) $state()->retry_count);
        $this->assertSame($failedAt->copy()->addMinutes(1)->getTimestamp(), Carbon::parse((string) $state()->next_retry_at)->getTimestamp(), 'premise: the first rung of the ladder');
        $before = (array) $state();
        $asks = count($this->streamRequests($this->plaid));

        $this->runRecurringCheck();

        $this->assertCount($asks + 1, $this->streamRequests($this->plaid), 'the failed link is asked for its streams');
        $this->assertSame('ok', DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->value('outcome'));
        $this->assertSame($before, (array) $state(), 'the link row is exactly as the failed download left it: same retry time, same count, same message');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing was queued by the streams request');

        // The retry falls due when it would have, and the ladder goes on from where it was.
        $this->travelTo(Carbon::parse((string) $before['next_retry_at']));
        $this->plaid->route('/transactions/sync', PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', status: 500));
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->assertSame(1, DB::table('jobs')->count(), 'the sweep queued the retry at its time');
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(2, (int) $state()->retry_count, 'the second failure is the second rung');
        $this->assertSame(Carbon::now()->addMinutes(5)->getTimestamp(), Carbon::parse((string) $state()->next_retry_at)->getTimestamp(), 'five minutes: the next rung');

        $this->travelTo(Carbon::parse((string) $state()->next_retry_at));
        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(nextCursor: 'cursor-rt-2'));
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet($this->twoAccounts()));
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(['active', 0, null], [$state()->status, (int) $state()->retry_count, $state()->next_retry_at], 'the retry succeeded and cleared the ladder');
    }

    #[Test]
    public function a_bank_fetch_whose_follow_up_download_changes_rows_makes_the_next_allowed_check_ask_exactly_once(): void
    {
        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->heldTransactions());
        $this->answerStreams($this->plaid, [], [PlaidResponses::stream(['stream_id' => 'BF-OUT', 'account_id' => 'acc-1', 'description' => 'FETCH BILL', 'transaction_ids' => ['txn-rent-1']])]);
        $this->runRecurringCheck();
        $firstAsk = Carbon::now();
        $this->assertCount(1, $this->streamRequests($this->plaid), 'premise: the first request');

        // The fetch: asked a minute later so the first download started before Plaid accepted it.
        $this->travel(1)->minutes();
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
        $this->plaid->route('/transactions/sync',
            PlaidResponses::syncPage(nextCursor: 'cursor-bf-1'),
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('txn-bf-new', 'acc-1', amount: 8, date: '2026-12-05', name: 'FETCH ARRIVAL')], nextCursor: 'cursor-bf-2'),
        );
        $this->plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-bf-quiet'));
        $this->plaid->routeAlways('/accounts/get', fn () => PlaidResponses::accountsGet($this->twoAccounts()));
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$itemId.'/bank-fetch'))
            ->assertStatus(202)->assertJsonPath('data.bank_fetch.state', 'in_progress');
        $accepted = Carbon::now();
        $seq = fn () => (int) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('transactions_change_seq');
        $seqBefore = $seq();

        // The sweep's follow-ups, each minute for 15 minutes; the command runs each minute too.
        $downloads = [];
        for ($minute = 1; $minute <= 15; $minute++) {
            $this->travelTo($accepted->copy()->addMinutes($minute));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if (DB::table('jobs')->count() > 0) {
                $downloads[] = $minute;
                for ($i = 0; $i < 5 && DB::table('jobs')->count() > 0; $i++) {
                    $this->workQueueOnce();
                }
            }
            $this->runRecurringCheck();
        }
        $this->assertNoFailedJobs();
        $this->assertSame([1, 3], $downloads, 'premise: the follow-ups of spec 142 stop once one finds a row');
        $this->assertSame($seqBefore + 1, $seq(), 'premise: only the follow-up that brought a row moved the counter');
        $this->assertCount(1, $this->streamRequests($this->plaid), 'nothing is asked inside the hour, however the follow-ups went');

        // The next allowed check: the first run strictly after an hour from the first request.
        $this->travelTo($firstAsk->copy()->addSeconds(3600));
        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($this->plaid), 'not at exactly the hour');
        $this->travelTo($firstAsk->copy()->addSeconds(3601));
        $this->runRecurringCheck();
        $this->assertCount(2, $this->streamRequests($this->plaid), 'asked at the next allowed check');
        $this->travelTo($firstAsk->copy()->addSeconds(3601 + 3601));
        $this->runRecurringCheck();
        $this->assertCount(2, $this->streamRequests($this->plaid), 'and exactly once: the change is no longer owed');
    }
}
