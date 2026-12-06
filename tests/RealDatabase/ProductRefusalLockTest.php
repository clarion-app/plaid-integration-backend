<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Two of one owner's requests remembering the same keys refusal at the same
 * moment never deadlock on strict MariaDB, and the new link is still made.
 *
 * A keys refusal is keyed by owner, key fingerprint and product, not by link,
 * so no sync-state lock serialises its writers: two new-link token requests
 * (a double click, two tabs), or two links' consent starts, can write the same
 * row at once. When that row already exists (an earlier refusal that has
 * lapsed), INSERT IGNORE takes a shared lock on it in each transaction, and
 * the two FOR UPDATE reads that follow then wait for each other: InnoDB rolls
 * one back, and its request fails instead of making the link.
 *
 * Each forked child stops twice until the other has run the same statement:
 * after reading the refusal (so both ask Plaid with the product and are both
 * refused), and right after its INSERT on plaid_product_refusals (so the two
 * writes overlap exactly there). A deadlock is read from the engine's own counter.
 */
#[Group('real-db')]
class ProductRefusalLockTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb;

    private const MEET_SECONDS = 10.0;

    protected array $seedTables = [
        'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    #[Test]
    public function two_new_link_tokens_refused_for_the_plan_at_once_both_make_the_link_without_a_deadlock(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');

        $userId = $this->ownerWithKeys();
        // An earlier refusal for these keys that has lapsed: the row exists.
        DB::table('plaid_product_refusals')->insert([
            'id'              => (string) Str::uuid(),
            'user_id'         => $userId,
            'key_fingerprint' => KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-137'),
            'product'         => 'liabilities',
            'retry_at'        => Carbon::now()->subDay(),
            'last_error_code' => 'INVALID_PRODUCT',
            'created_at'      => Carbon::now()->subDays(3),
            'updated_at'      => Carbon::now()->subDays(2),
        ]);

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true);

            return array_key_exists('optional_products', $body)
                ? PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT')
                : PlaidResponses::linkTokenCreate();
        });

        $dir = $this->tempDir('plaid-refusal-lock');
        $roles = ['t1', 't2'];
        $pids = [];
        try {
            $before = $this->deadlocks();
            foreach ($roles as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);
                    $met = [];
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                        // Two meeting points: after this request has read the refusal
                        // (so both ask Plaid with the product), and after its write.
                        if (!str_contains($query->sql, 'plaid_product_refusals')) {
                            return;
                        }
                        $stage = str_starts_with(strtolower(ltrim($query->sql)), 'insert') ? 'write' : 'read';
                        if (isset($met[$stage])) {
                            return;
                        }
                        $met[$stage] = true;
                        touch("{$dir}/{$stage}-{$role}");
                        $deadline = microtime(true) + self::MEET_SECONDS;
                        while (microtime(true) < $deadline) {
                            clearstatcache();
                            if (count(glob("{$dir}/{$stage}-*") ?: []) >= 2) {
                                return;
                            }
                            usleep(5_000);
                        }
                    });

                    $response = $this->consentPost('/link-token');

                    return [$response->getStatusCode(), $response->json('link_token')];
                });
            }
            $this->releaseWhenReady($dir, $roles);
            $this->waitForChildren($pids);

            $this->assertCount(2, glob("{$dir}/read-*") ?: [], 'premise: both requests found no live refusal and asked with the product');
            $this->assertCount(2, glob("{$dir}/write-*") ?: [], 'premise: both requests reached the refusal write');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two requests remembered the same refusal');
            foreach ($roles as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame([200, 'link-sandbox-fixture-0001'], $result['value'], "{$role}: the link token was issued without the product");
            }

            $row = DB::table('plaid_product_refusals')->where('user_id', $userId)->get();
            $this->assertCount(1, $row, 'one refusal row for the keys and the product');
            $this->assertGreaterThan(Carbon::now()->addHours(23)->getTimestamp(), Carbon::parse($row[0]->retry_at)->getTimestamp(), 'the refusal is live again');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
