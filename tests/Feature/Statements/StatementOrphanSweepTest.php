<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\TestCase;

/**
 * The command's first step (G28): a file of the store's own shape that no
 * download row names and that is older than the orphan age (30 minutes) is
 * deleted; nothing else is. The files here hold a line of ordinary text, the
 * ages are set on the files themselves, and the sweep is run by the real
 * `plaid:check-statements`.
 */
class StatementOrphanSweepTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
    }

    /** A file named like a document, aged $seconds relative to the simulated clock. */
    private function orphan(int $ageSeconds, ?string $name = null): string
    {
        $name ??= (string) Str::uuid().'.cps';
        $path = $this->statementStore()->path($name);
        file_put_contents($path, 'not a document, only text');
        chmod($path, 0600);
        touch($path, Carbon::now()->getTimestamp() - $ageSeconds);

        return $name;
    }

    #[Test]
    public function an_unnamed_file_is_deleted_one_second_past_the_orphan_age_and_kept_at_exactly_that_age_or_younger(): void
    {
        $this->statementStore()->directory();
        $tooOld = $this->orphan(1801);
        $edge = $this->orphan(1800);
        $young = $this->orphan(60);
        $fresh = $this->orphan(0);
        $ancient = $this->orphan(400 * 86400);

        $this->runStatementCheck();

        $this->assertEqualsCanonicalizing([$edge, $young, $fresh], array_keys($this->storeListing()), 'the orphans older than 30 minutes are gone, the rest stay');
        $this->assertFileDoesNotExist($this->statementStore()->path($tooOld));
        $this->assertFileDoesNotExist($this->statementStore()->path($ancient));

        $this->travelTo(Carbon::now()->addSeconds(1));
        $this->runStatementCheck();
        $this->assertEqualsCanonicalizing([$young, $fresh], array_keys($this->storeListing()), 'a second later the one at the edge is one second over');
    }

    #[Test]
    public function a_stored_file_is_kept_whatever_its_age_while_an_unnamed_neighbour_of_that_age_goes(): void
    {
        $itemId = $this->consentedStatementLink($this->owner, $this->scriptPlaidRoutes());
        $this->downloadStandIn();
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $storedId = $this->plaidIdsInState('stored');
        $this->assertCount(1, $storedId, 'premise: one document is stored');
        $name = (string) $this->downloadRowOf($this->owner, $storedId[0])['file_name'];
        $this->assertNotSame('', $name);
        touch($this->statementStore()->path($name), Carbon::now()->getTimestamp() - 400 * 86400);
        $orphan = $this->orphan(400 * 86400);

        $this->runStatementCheck();

        $this->assertFileExists($this->statementStore()->path($name), 'the stored file stays');
        $this->assertFileDoesNotExist($this->statementStore()->path($orphan), 'the unnamed one goes');
        $this->documentOf($this->owner, $storedId[0])->assertOk();
    }

    #[Test]
    public function a_file_a_row_names_is_not_an_orphan_until_the_row_is_gone(): void
    {
        $this->statementStore()->directory();
        $named = $this->orphan(3600);
        $this->assertFileExists($this->statementStore()->path($named));
        \Illuminate\Support\Facades\DB::table('plaid_statement_downloads')->insert([
            'statement_id' => (string) Str::uuid(), 'plaid_item_id' => (string) Str::uuid(), 'attempts' => 1, 'outcome' => 'stored',
            'file_name' => $named, 'file_bytes' => 25, 'stored_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        $this->runStatementCheck();
        $this->assertFileExists($this->statementStore()->path($named), 'a file a row names is not an orphan');

        \Illuminate\Support\Facades\DB::table('plaid_statement_downloads')->where('file_name', $named)->delete();
        $this->runStatementCheck();
        $this->assertFileDoesNotExist($this->statementStore()->path($named), 'with the row gone it is');
    }

    #[Test]
    public function a_file_whose_name_is_not_the_stores_own_shape_and_a_directory_are_never_touched(): void
    {
        $this->statementStore()->directory();
        $uuid = (string) Str::uuid();
        $others = [
            'notes.txt',
            strtoupper($uuid).'.cps',
            $uuid.'.cps.bak',
            $uuid.'.pdf',
            substr($uuid, 0, 35).'.cps',
            'x'.$uuid.'.cps',
            '.hidden',
        ];
        foreach ($others as $name) {
            $this->orphan(400 * 86400, $name);
        }
        $directory = $this->statementStore()->path((string) Str::uuid().'.cps');
        mkdir($directory, 0700);
        file_put_contents($directory.'/inside.txt', 'kept');
        touch($directory, Carbon::now()->getTimestamp() - 400 * 86400);
        $gone = $this->orphan(400 * 86400);

        $this->runStatementCheck();

        foreach ($others as $name) {
            $this->assertFileExists($this->statementStore()->path($name), "{$name} is not the store's shape and stays");
        }
        $this->assertDirectoryExists($directory);
        $this->assertFileExists($directory.'/inside.txt');
        $this->assertFileDoesNotExist($this->statementStore()->path($gone), 'premise: the sweep ran and removed the one orphan of the right shape');
    }
}
