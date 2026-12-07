<?php

namespace Tests\Feature\Statements;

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
 * Whether an institution offers statements is recorded by the institution
 * check, from /institutions/get_by_id, beside the flags for liabilities and
 * investments. Links are made through POST /items; the checks run through
 * `plaid:check-health` against the real Guzzle client talking to the stand-in.
 */
class InstitutionStatementsTest extends TestCase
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

    /** @return array<string, array{0: list<string>, 1: bool, 2: bool, 3: bool}> products, liabilities, investments, statements */
    public static function offered(): array
    {
        return [
            'all three'          => [['transactions', 'liabilities', 'investments', 'statements'], true, true, true],
            'statements only'    => [['transactions', 'statements'], false, false, true],
            'without statements' => [['transactions', 'liabilities', 'investments'], true, true, false],
            'transactions only'  => [['transactions'], false, false, false],
            'an empty list'      => [[], false, false, false],
        ];
    }

    #[DataProvider('offered')]
    #[Test]
    public function the_check_records_each_flag_from_the_products_the_institution_lists(array $products, bool $liabilities, bool $investments, bool $statements): void
    {
        $this->institutionAnswers(['products' => $products]);

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(1, $this->institutionCalls(), 'premise: the real client asked the stand-in');
        $row = $this->institutionRow();
        $this->assertSame($statements, $row->supports_statements, 'false, not null: Plaid answered');
        $this->assertSame($liabilities, $row->supports_liabilities, 'the liabilities flag is written exactly as before');
        $this->assertSame($investments, $row->supports_investments, 'the investments flag is written exactly as before');
    }

    #[Test]
    public function the_next_institution_check_records_a_change_in_the_statements_flag_and_the_others_stay_their_own(): void
    {
        $this->institutionAnswers(['products' => ['transactions', 'liabilities']], ['products' => ['transactions', 'statements']], ['products' => ['transactions', 'investments']]);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame([true, false, false], [$this->institutionRow()->supports_liabilities, $this->institutionRow()->supports_investments, $this->institutionRow()->supports_statements], 'premise');

        $this->checkAgain();
        $this->assertSame(2, $this->institutionCalls(), 'premise: the second check was made');
        $this->assertSame([false, false, true], [$this->institutionRow()->supports_liabilities, $this->institutionRow()->supports_investments, $this->institutionRow()->supports_statements]);

        $this->checkAgain();
        $this->assertSame(3, $this->institutionCalls(), 'premise: the third check was made');
        $this->assertSame([false, true, false], [$this->institutionRow()->supports_liabilities, $this->institutionRow()->supports_investments, $this->institutionRow()->supports_statements]);
    }

    public static function storedValues(): array
    {
        return ['true stays true' => [true], 'false stays false' => [false], 'null stays null' => [null]];
    }

    #[DataProvider('storedValues')]
    #[Test]
    public function an_answer_without_products_keeps_the_stored_statements_value_and_the_others(?bool $stored): void
    {
        $this->institutionAnswers(['products' => ['transactions']], ['omit' => ['institution.products']]);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertNotNull($this->institutionRow()->supports_statements, 'premise: the first answer set the flag');
        $rows = DB::table('plaid_institutions')->where('user_id', $this->owner->id)
            ->update(['supports_statements' => $stored, 'supports_investments' => $stored, 'supports_liabilities' => $stored]);
        $this->assertSame(1, $rows, 'premise: the stored values were set');

        $this->checkAgain();

        $this->assertSame(2, $this->institutionCalls(), 'premise: the second check was made');
        $this->assertArrayNotHasKey('products', json_decode((string) $this->server->lastResponseBody(), true)['institution'], 'premise: the answer carried no products');
        $this->assertSame($stored, $this->institutionRow()->supports_statements, 'kept');
        $this->assertSame($stored, $this->institutionRow()->supports_investments, 'kept');
        $this->assertSame($stored, $this->institutionRow()->supports_liabilities, 'kept');
        $this->assertSame(Carbon::now()->toDateTimeString(), $this->institutionRow()->health_checked_at->toDateTimeString(), 'but the check was recorded');
    }

    #[Test]
    public function a_peer_receiving_the_institution_block_gets_the_flag_as_a_boolean(): void
    {
        $this->institutionAnswers(['products' => ['transactions', 'statements']]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $published = $bridge->payloadsFor('plaid_institutions');
        $this->assertCount(1, $published, 'one publish');
        $data = $published[0]['tableData'] ?? [];
        $this->assertArrayHasKey('supports_statements', $data);
        $this->assertSame(true, $data['supports_statements'], 'a boolean');
        $this->assertArrayHasKey('supports_investments', $data);
        $this->assertSame(false, $data['supports_investments'], 'the other flags are their own');
    }

    #[Test]
    public function the_published_row_of_an_institution_that_does_not_offer_statements_says_false_not_null(): void
    {
        $this->institutionAnswers(['products' => ['transactions']]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $data = $bridge->payloadsFor('plaid_institutions')[0]['tableData'] ?? [];
        $this->assertArrayHasKey('supports_statements', $data);
        $this->assertSame(false, $data['supports_statements']);
    }

    #[Test]
    public function the_published_row_of_an_institution_that_never_listed_products_says_null(): void
    {
        $this->institutionAnswers(['omit' => ['institution.products']]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $published = $bridge->payloadsFor('plaid_institutions');
        $this->assertCount(1, $published, 'one publish: the name and health were still written');
        $data = $published[0]['tableData'] ?? [];
        $this->assertArrayHasKey('supports_statements', $data, 'the key is there');
        $this->assertNull($data['supports_statements'], 'unknown, not false');
    }

    #[Test]
    public function the_checks_other_columns_and_its_poll_row_behave_as_before(): void
    {
        $this->institutionAnswers(['products' => ['transactions', 'liabilities', 'investments', 'statements']]);

        $this->assertSame(0, $this->runHealthCheck());

        $row = $this->institutionRow();
        $this->assertTrue($row->supports_statements, 'premise: the new flag was written');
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
