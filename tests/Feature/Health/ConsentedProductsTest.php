<?php

namespace Tests\Feature\Health;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionPoll;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The record of which products a link may be asked about follows Plaid's
 * /item/get report at every health check. Links are made through POST /items
 * and the queued download; the command under test is `plaid:check-health`.
 */
class ConsentedProductsTest extends TestCase
{
    use ChecksLiabilities;

    private const T0 = '2026-12-05 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    /** What /item/get answers next: an answer array, or null for today's fixture (billed `transactions`). */
    private ?array $report = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($this->plaid, fn (array $body) => $this->report ?? $this->healthyItemAnswer($body));
        $this->itemId = $this->linkPollable($this->owner, $this->plaid, 'one', 'ins_one');
    }

    /** An /item/get answer for the link, with the given product lists (named arguments of PlaidResponses::itemGet()). */
    private function answer(array $lists = [], array $omit = []): array
    {
        return PlaidResponses::itemGet(...($lists + [
            'consentExpiresAt' => null,
            'lastSuccess'      => Carbon::now()->subHour()->toIso8601ZuluString(),
            'institutionId'    => 'ins_one',
            'omit'             => $omit,
        ]));
    }

    /** Move the clock past the poll interval and run one health check; returns the time Plaid was asked. */
    private function checkLater(): Carbon
    {
        $this->travelTo(Carbon::now()->addHours(13));
        $this->assertSame(0, $this->runHealthCheck());

        return Carbon::now();
    }

    private function record(): array
    {
        $row = DB::table('plaid_items')->where('id', $this->itemId)->first(['consented_products', 'consented_products_at']);

        return ['products' => $row->consented_products, 'at' => $row->consented_products_at];
    }

    private function assertAt(Carbon $expected, ?string $stored, string $why): void
    {
        $this->assertNotNull($stored, $why.': the record time is stored');
        $this->assertSame($expected->toDateTimeString(), Carbon::parse($stored)->toDateTimeString(), $why);
    }

    #[Test]
    public function a_new_link_and_a_link_that_predates_the_feature_read_transactions_with_no_time(): void
    {
        $record = $this->record();
        $this->assertSame('transactions', $record['products'], 'a new link');
        $this->assertNull($record['at']);

        $this->predateLiabilities($this->itemId);

        $record = $this->record();
        $this->assertSame('transactions', $record['products'], 'a link in the pre-feature state');
        $this->assertNull($record['at']);
    }

    #[Test]
    public function todays_fixture_billing_only_transactions_records_transactions_so_no_link_gains_liabilities_by_accident(): void
    {
        $this->assertSame(['transactions'], PlaidResponses::itemGet()['body']['item']['billed_products'], 'premise: the fixture');

        $asked = $this->checkLater();

        $record = $this->record();
        $this->assertSame('transactions', $record['products']);
        $this->assertAt($asked, $record['at'], 'the time Plaid was asked');
    }

    public static function grants(): array
    {
        return [
            'consented lists both'                   => [['consentedProducts' => ['transactions', 'liabilities']]],
            'products alone, no consented key'       => [['products' => ['transactions', 'liabilities']]],
            'consented transactions, products both'  => [['consentedProducts' => ['transactions'], 'products' => ['transactions', 'liabilities']]],
            'billed products alone'                  => [['billedProducts' => ['transactions', 'liabilities']]],
        ];
    }

    #[DataProvider('grants')]
    #[Test]
    public function a_report_naming_liabilities_in_any_list_records_both_products_at_the_time_plaid_was_asked(array $lists): void
    {
        $this->report = $this->answer($lists);

        $asked = $this->checkLater();

        $record = $this->record();
        $this->assertSame('liabilities,transactions', $record['products']);
        $this->assertAt($asked, $record['at'], 'consented_products_at is the claim time');
    }

    #[Test]
    public function a_report_naming_liabilities_only_as_available_is_never_a_grant(): void
    {
        $this->report = $this->answer(['availableProducts' => ['liabilities'], 'consentedProducts' => ['transactions']]);
        $this->assertSame(['liabilities'], $this->report['body']['item']['available_products'], 'premise: Plaid offers it but the owner has not consented');

        $asked = $this->checkLater();

        $record = $this->record();
        $this->assertSame('transactions', $record['products'], 'available_products means not yet accessed');
        $this->assertAt($asked, $record['at'], 'the time still moves');
    }

    #[Test]
    public function a_later_report_without_liabilities_in_any_list_drops_it(): void
    {
        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        $this->checkLater();
        $this->assertSame('liabilities,transactions', $this->record()['products'], 'premise: granted');

        $this->report = $this->answer(['consentedProducts' => ['transactions'], 'products' => ['transactions'], 'billedProducts' => ['transactions']]);
        $asked = $this->checkLater();

        $record = $this->record();
        $this->assertSame('transactions', $record['products'], 'withdrawn at the bank');
        $this->assertAt($asked, $record['at'], 'and the time moved');
    }

    #[Test]
    public function a_report_with_none_of_the_three_lists_keeps_the_value_and_moves_the_time(): void
    {
        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        $first = $this->checkLater();
        $this->assertSame('liabilities,transactions', $this->record()['products'], 'premise: granted');

        $this->report = $this->answer([], ['item.billed_products']);
        $this->assertArrayNotHasKey('billed_products', $this->report['body']['item'], 'premise: no list at all');
        $this->assertArrayNotHasKey('consented_products', $this->report['body']['item']);
        $this->assertArrayNotHasKey('products', $this->report['body']['item']);
        $second = $this->checkLater();

        $record = $this->record();
        $this->assertSame('liabilities,transactions', $record['products'], 'the stored value is kept');
        $this->assertAt($second, $record['at'], 'but it means "when Plaid was last asked"');
        $this->assertTrue($second->greaterThan($first));
    }

    #[Test]
    public function a_failed_item_get_moves_neither_column(): void
    {
        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        $this->checkLater();
        $before = $this->record();
        $this->assertSame('liabilities,transactions', $before['products'], 'premise');

        $this->report = PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500);
        $this->checkLater();

        $this->assertSame(2, $this->itemCallCount('one'), 'premise: the failed check was made');
        $this->assertNotNull(DB::table('plaid_items')->where('id', $this->itemId)->value('health_problem'), 'premise: it was recorded as a failure');
        $this->assertSame($before, $this->record());
    }

    #[Test]
    public function a_record_stored_later_than_an_answers_ask_time_is_not_overwritten_but_the_health_columns_still_are(): void
    {
        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        $this->checkLater();
        $stored = Carbon::now()->addHours(14);
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'investments,liabilities,transactions', 'consented_products_at' => $stored]);
        $before = $this->rowOf('plaid_items', 'id', $this->itemId);

        $expires = Carbon::now()->addDays(90);
        $this->report = PlaidResponses::itemGet(
            consentExpiresAt: $expires->toIso8601ZuluString(),
            lastSuccess: '2026-12-06T07:00:00Z',
            institutionId: 'ins_one',
            consentedProducts: ['transactions'],
        );
        $asked = $this->checkLater();
        $this->assertTrue($stored->greaterThan($asked), 'premise: the stored record is later than the ask');

        $after = $this->rowOf('plaid_items', 'id', $this->itemId);
        $this->assertSame('investments,liabilities,transactions', $after['consented_products'], 'the value is kept');
        $this->assertSame($before['consented_products_at'], $after['consented_products_at'], 'and so is its time');
        $this->assertAt($asked, $after['health_checked_at'], 'the other health columns follow newerStored() as today');
        $this->assertSame($expires->toDateTimeString(), Carbon::parse($after['consent_expires_at'])->toDateTimeString());
        $this->assertSame('2026-12-06 07:00:00', Carbon::parse($after['bank_last_success_at'])->toDateTimeString());
    }

    #[Test]
    public function a_record_stored_at_exactly_the_ask_time_is_overwritten(): void
    {
        $this->travelTo(Carbon::now()->addHours(13));
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'transactions', 'consented_products_at' => Carbon::now()]);
        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame('liabilities,transactions', $this->record()['products'], 'not later than the ask: the answer is written');
    }

    #[Test]
    public function an_answer_older_than_the_stored_health_check_writes_nothing_at_all_including_the_record(): void
    {
        $this->report = $this->answer();
        $this->checkLater();
        // A check asked for later is already stored: this answer is older news.
        $later = Carbon::now()->addHours(14);
        DB::table('plaid_items')->where('id', $this->itemId)->update(['health_checked_at' => $later, 'consented_products_at' => $later->copy()->subHour()]);
        $before = $this->rowOf('plaid_items', 'id', $this->itemId);

        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        $this->checkLater();

        $this->assertSame(2, $this->itemCallCount('one'), 'premise: the older check was made');
        $this->assertSame($before, $this->rowOf('plaid_items', 'id', $this->itemId), 'newerStored() refuses the whole write');
    }

    #[Test]
    public function the_record_is_orthogonal_to_status_the_reason_the_message_the_retry_fields_and_the_cursor(): void
    {
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update([
            'status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED',
        ]);
        $before = $this->rowOf('plaid_item_sync_states', 'plaid_item_id', $this->itemId);
        $this->assertArrayHasKey('cursor', $before);
        $this->assertSame('cursor-one', $before['cursor'], 'premise: a cursor is stored');

        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        $this->checkLater();
        $this->assertSame('liabilities,transactions', $this->record()['products'], 'premise: the record moved');
        $this->report = $this->answer(['consentedProducts' => ['transactions']]);
        $this->checkLater();
        $this->assertSame('transactions', $this->record()['products'], 'premise: and moved back');

        $this->assertSame($before, $this->rowOf('plaid_item_sync_states', 'plaid_item_id', $this->itemId), 'status, attention_reason, message, retry fields and cursor are byte-identical');
    }

    #[Test]
    public function the_published_row_carries_the_record_as_a_string_and_each_health_write_publishes_and_broadcasts_once(): void
    {
        $this->report = $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        // The institution was checked a moment ago, so only the link's own write broadcasts.
        PlaidInstitutionPoll::updateOrCreate(
            ['user_id' => $this->owner->id, 'institution_id' => 'ins_one'],
            ['next_check_at' => Carbon::now()->addDays(10)],
        );
        $broadcasts = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();

        $asked = $this->checkLater();

        $published = $bridge->payloadsFor('plaid_items');
        $this->assertCount(1, $published, 'exactly one publish');
        $data = $published[0]['tableData'] ?? [];
        $this->assertArrayHasKey('consented_products', $data);
        $this->assertSame('liabilities,transactions', $data['consented_products'], 'a string, not an array');
        $this->assertArrayHasKey('consented_products_at', $data);
        $this->assertAt($asked, (string) $data['consented_products_at'], 'the published time');
        $this->assertCount(1, $broadcasts->payloadsFor(PlaidItemStatusChanged::class), 'and exactly one PlaidItemStatusChanged');
    }

    // ---- ordering against a consent confirmation ----

    private function consentRequest(string $path, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner, 'api')->postJson($this->api($path), $body + ['mode' => 'consent', 'product' => 'liabilities']);
    }

    /** The health columns of the link: what a confirmation must never write. */
    private function healthColumns(): array
    {
        return (array) DB::table('plaid_items')->where('id', $this->itemId)->first([
            'consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at', 'health_checked_at', 'health_problem', 'repaired_at', 'institution_id',
        ]);
    }

    /** The link's one account is a card, so the consent step is offered at all (a deposit account has no liability detail). */
    private function makeTheAccountACard(): void
    {
        DB::table('plaid_accounts')->where('plaid_item_id', $this->itemId)->update(['type' => 'credit', 'subtype' => 'credit card']);
    }

    #[Test]
    public function a_confirmation_completed_while_a_health_check_is_in_flight_keeps_its_record_and_the_health_answer_still_writes_its_health_columns(): void
    {
        $this->predateLiabilities($this->itemId);
        $this->makeTheAccountACard();
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->consentRequest('/link-token', ['item_id' => $this->itemId])->assertOk();

        $healthAskedAt = Carbon::now();
        $calls = 0;
        $confirmation = null;
        $confirmedAt = null;
        $this->plaid->routeAlways('/item/get', function () use (&$calls, &$confirmation, &$confirmedAt) {
            $call = ++$calls;
            if ($call === 1) {
                // The health check has asked and Plaid has not answered: the owner's confirmation is asked and answered meanwhile.
                $healthAnswer = $this->answer(['consentedProducts' => ['transactions']]);
                $this->travel(5)->seconds();
                $confirmedAt = Carbon::now();
                $confirmation = $this->consentRequest('/items/'.$this->itemId.'/repaired', []);

                return $healthAnswer;
            }

            return $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
        });

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(2, $calls, 'premise: the health check and the confirmation each asked once');
        $this->assertNotNull($confirmation, 'premise: the confirmation ran');
        $confirmation->assertOk();
        $this->assertSame('granted', $confirmation->json('consent.outcome'));
        $record = $this->record();
        $this->assertSame('liabilities,transactions', $record['products'], 'the older health answer did not take the record back');
        $this->assertAt($confirmedAt, $record['at'], 'the confirmation\'s ask time, not the health check\'s');
        $health = $this->healthColumns();
        $this->assertAt($healthAskedAt, $health['health_checked_at'], 'the health answer\'s own columns are written as today');
        $this->assertAt($healthAskedAt->copy()->subHour(), $health['bank_last_success_at'], 'including what Plaid said of the bank');
    }

    #[Test]
    public function a_health_answer_asked_after_a_confirmation_was_asked_and_stored_first_keeps_its_record_and_the_confirmation_does_not_take_it_back(): void
    {
        $this->predateLiabilities($this->itemId);
        $this->makeTheAccountACard();
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->consentRequest('/link-token', ['item_id' => $this->itemId])->assertOk();

        $calls = 0;
        $healthAskedAt = null;
        $this->plaid->routeAlways('/item/get', function () use (&$calls, &$healthAskedAt) {
            $call = ++$calls;
            if ($call === 1) {
                // The confirmation has asked and Plaid has not answered: a health check asks later and is answered meanwhile.
                $this->travel(5)->seconds();
                $healthAskedAt = Carbon::now();
                $this->predateHealth($this->itemId);
                $this->assertSame(0, $this->runHealthCheck());

                return $this->answer(['consentedProducts' => ['transactions', 'liabilities']]);
            }

            return $this->answer(['consentedProducts' => ['transactions']]);
        });

        $response = $this->consentRequest('/items/'.$this->itemId.'/repaired', []);

        $this->assertSame(2, $calls, 'premise: the confirmation and the health check each asked once');
        $this->assertNotNull($healthAskedAt, 'premise: the health check ran inside the confirmation');
        $response->assertOk();
        $record = $this->record();
        $this->assertSame('transactions', $record['products'], 'the older confirmation answer did not take the newer record back');
        $this->assertAt($healthAskedAt, $record['at'], 'the health check\'s ask time stays');
        $this->assertSame('not_granted', $response->json('consent.outcome'), 'the record, not the older answer, decides the outcome');
    }

    #[Test]
    public function a_confirmation_asked_after_the_health_answer_was_stored_records_its_answer_and_leaves_the_health_columns_as_the_check_wrote_them(): void
    {
        $this->predateLiabilities($this->itemId);
        $this->makeTheAccountACard();
        // The institution reports that it offers liabilities (the fixture's default says it does not, which would end the offer).
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution('ins_one', products: ['liabilities', 'transactions']));
        $this->report = $this->answer(['consentedProducts' => ['transactions']]);
        $this->assertSame(0, $this->runHealthCheck());
        $health = $this->healthColumns();
        $this->assertNotNull($health['health_checked_at'], 'premise: the health answer was stored');
        $this->assertSame('transactions', $this->record()['products']);

        $this->travel(5)->seconds();
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->consentRequest('/link-token', ['item_id' => $this->itemId])->assertOk();
        $this->report = $this->answer([
            'consentedProducts' => ['transactions', 'liabilities'],
            'consentExpiresAt'  => Carbon::now()->addDays(5)->toIso8601ZuluString(),
        ]);
        $confirmedAt = Carbon::now();
        $response = $this->consentRequest('/items/'.$this->itemId.'/repaired', []);

        $response->assertOk();
        $this->assertSame('granted', $response->json('consent.outcome'));
        $record = $this->record();
        $this->assertSame('liabilities,transactions', $record['products']);
        $this->assertAt($confirmedAt, $record['at'], 'the confirmation\'s ask time');
        $this->assertSame($health, $this->healthColumns(), 'the health columns are as the check wrote them');
    }
}
