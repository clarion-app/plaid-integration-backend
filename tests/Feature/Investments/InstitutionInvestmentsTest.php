<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * Whether an institution offers investments is recorded by the institution
 * check, from /institutions/get_by_id, beside the flag for liabilities.
 * Links are made through POST /items; the checks run through
 * `plaid:check-health` against a real Guzzle client talking to the stand-in.
 */
class InstitutionInvestmentsTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';
    private const INSTITUTION = 'ins_fixture_1';

    private User $owner;
    private PlaidStandInServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->linkPollable($this->owner, $this->scriptPlaidRoutes(), 'one', self::INSTITUTION);

        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
        $this->server->scriptFor('/item/get', ['mode' => 'item_get']);
    }

    /** What /institutions/get_by_id answers from now on (a PlaidResponses::institution() call's arguments each). */
    private function institutionAnswers(array ...$arguments): void
    {
        $this->server->scriptFor('/institutions/get_by_id', ...array_map(
            fn (array $named) => ['mode' => 'ok_json', 'body' => PlaidResponses::institution(...$named)['body']],
            $arguments
        ));
    }

    private function institutionRow(): PlaidInstitution
    {
        $row = PlaidInstitution::where('user_id', $this->owner->id)->where('institution_id', self::INSTITUTION)->first();
        $this->assertNotNull($row, 'the owner\'s institution row exists');

        return $row;
    }

    private function institutionCalls(): int
    {
        return count(array_filter($this->server->requests(), fn (array $r) => $r['path'] === '/institutions/get_by_id'));
    }

    private function checkAgain(): void
    {
        $this->travelTo(Carbon::now()->addHours(25));
        $this->assertSame(0, $this->runHealthCheck());
    }

    public static function offered(): array
    {
        return [
            'both offered'          => [['transactions', 'liabilities', 'investments'], true, true],
            'investments only'      => [['transactions', 'investments'], false, true],
            'liabilities only'      => [['transactions', 'liabilities'], true, false],
            'transactions only'     => [['transactions'], false, false],
            'an empty list'         => [[], false, false],
        ];
    }

    #[DataProvider('offered')]
    #[Test]
    public function the_check_records_each_flag_from_the_products_the_institution_lists(array $products, bool $liabilities, bool $investments): void
    {
        $this->institutionAnswers(['products' => $products]);

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(1, $this->institutionCalls(), 'premise: the real client asked the stand-in');
        $row = $this->institutionRow();
        $this->assertSame($investments, $row->supports_investments, 'false, not null: Plaid answered');
        $this->assertSame($liabilities, $row->supports_liabilities, 'the liabilities flag is written exactly as before');
    }

    #[Test]
    public function the_next_institution_check_records_a_change_in_either_flag(): void
    {
        $this->institutionAnswers(['products' => ['transactions']], ['products' => ['transactions', 'investments']], ['products' => ['transactions', 'liabilities']]);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame([false, false], [$this->institutionRow()->supports_liabilities, $this->institutionRow()->supports_investments], 'premise');

        $this->checkAgain();
        $this->assertSame(2, $this->institutionCalls(), 'premise: the second check was made');
        $this->assertSame([false, true], [$this->institutionRow()->supports_liabilities, $this->institutionRow()->supports_investments]);

        $this->checkAgain();
        $this->assertSame(3, $this->institutionCalls(), 'premise: the third check was made');
        $this->assertSame([true, false], [$this->institutionRow()->supports_liabilities, $this->institutionRow()->supports_investments]);
    }

    public static function storedValues(): array
    {
        return ['true stays true' => [true], 'false stays false' => [false], 'null stays null' => [null]];
    }

    #[DataProvider('storedValues')]
    #[Test]
    public function an_answer_without_products_keeps_the_stored_value_of_both_flags(?bool $stored): void
    {
        $this->institutionAnswers(['products' => ['transactions']], ['omit' => ['institution.products']]);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertNotNull($this->institutionRow()->supports_investments, 'premise: the first answer set the flag');
        $this->assertNotNull($this->institutionRow()->supports_liabilities, 'premise: and the other flag');
        $rows = DB::table('plaid_institutions')->where('user_id', $this->owner->id)->update(['supports_investments' => $stored, 'supports_liabilities' => $stored]);
        $this->assertSame(1, $rows, 'premise: the stored values were set');

        $this->checkAgain();

        $this->assertSame(2, $this->institutionCalls(), 'premise: the second check was made');
        $this->assertArrayNotHasKey('products', json_decode((string) $this->server->lastResponseBody(), true)['institution'], 'premise: the answer carried no products');
        $this->assertSame($stored, $this->institutionRow()->supports_investments, 'kept');
        $this->assertSame($stored, $this->institutionRow()->supports_liabilities, 'kept');
        $this->assertSame(Carbon::now()->toDateTimeString(), $this->institutionRow()->health_checked_at->toDateTimeString(), 'but the check was recorded');
    }

    #[Test]
    public function the_published_institution_row_carries_the_flag_as_a_boolean_beside_the_other(): void
    {
        $this->institutionAnswers(['products' => ['transactions', 'investments']]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $published = $bridge->payloadsFor('plaid_institutions');
        $this->assertCount(1, $published, 'one publish');
        $data = $published[0]['tableData'] ?? [];
        $this->assertArrayHasKey('supports_investments', $data);
        $this->assertSame(true, $data['supports_investments'], 'a boolean');
        $this->assertArrayHasKey('supports_liabilities', $data);
        $this->assertSame(false, $data['supports_liabilities'], 'a boolean, and the other flag is its own');
    }

    #[Test]
    public function the_published_row_of_an_institution_that_does_not_offer_it_says_false_not_null(): void
    {
        $this->institutionAnswers(['products' => ['transactions']]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $data = $bridge->payloadsFor('plaid_institutions')[0]['tableData'] ?? [];
        $this->assertArrayHasKey('supports_investments', $data);
        $this->assertSame(false, $data['supports_investments']);
    }

    #[Test]
    public function the_checks_other_columns_and_its_poll_row_behave_as_before(): void
    {
        $this->institutionAnswers(['products' => ['transactions', 'liabilities', 'investments']]);

        $this->assertSame(0, $this->runHealthCheck());

        $row = $this->institutionRow();
        $this->assertTrue($row->supports_investments, 'premise: the new flag was written');
        $this->assertSame('First Platypus Bank', $row->name);
        $this->assertSame('https://www.platypus.example', $row->website);
        $this->assertFalse($row->oauth);
        $this->assertSame('healthy', $row->health);
        $this->assertSame(Carbon::now()->toDateTimeString(), $row->health_checked_at->toDateTimeString());
        $poll = DB::table('plaid_institution_polls')->where('user_id', $this->owner->id)->where('institution_id', self::INSTITUTION)->first();
        $this->assertNotNull($poll, 'the institution poll row exists');
        $this->assertSame(Carbon::now()->addHours(24)->toDateTimeString(), Carbon::parse($poll->next_check_at)->toDateTimeString());
        $this->assertSame(1, DB::table('plaid_institutions')->count());
    }
}
