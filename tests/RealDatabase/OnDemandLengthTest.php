<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\OnDemandCases;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Spec 142 T067 (G19, FR-028, FR-030, research R14, quickstart section 12):
 * the text and money bounds of the two on-demand actions on strict MariaDB.
 * SQLite never enforces a length; the production engine refuses an over-long
 * string, so only a real write through the real endpoints and the real job
 * proves the writers stay inside every column.
 *
 * Plaid's errors come from the package's real Guzzle client against the local
 * stand-in (a 300-character multibyte display_message, an error_code longer
 * than 64 characters); the 19-digit balance goes through the job on the wire as
 * Plaid sends it.
 */
#[Group('real-db')]
class OnDemandLengthTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const URL = '/api/clarion-app/plaid-integration';

    protected array $seedTables = [
        'plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos', 'jobs', 'failed_jobs',
    ];

    private ?PlaidStandInServer $server = null;
    private string $itemId = '';
    private string $accountId = '';
    private User $owner;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 600, 'after_commit' => false,
        ]);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        if (!Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function (Blueprint $table) {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->delete();
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    /** An owner with keys, a live link and one credit-card account that is ready to be read. */
    private function setUpLink(): void
    {
        $this->assertReady();
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
        $userId = $this->ownerWithKeys();
        $this->itemId = $this->makeLink('len', 'ins_a');
        PlaidItemSyncState::where('plaid_item_id', $this->itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE']);
        $this->accountId = DeterministicId::account($userId, 'acc-1');
        $account = new PlaidAccount();
        $account->forceFill([
            'id' => $this->accountId, 'user_id' => $userId, 'plaid_item_id' => $this->itemId, 'plaid_account_id' => 'acc-1',
            'name' => 'Fixture Card', 'mask' => '4444', 'type' => 'credit', 'subtype' => 'credit card',
            'currency_code' => 'USD', 'currency_is_official' => true,
            'current_balance' => '250.0000', 'available_balance' => '750.0000',
            'balance_updated_at' => Carbon::now()->subHour(),
        ])->save();

        $this->owner = new User();
        $this->owner->forceFill(['id' => $userId, 'name' => 'Real DB User', 'email' => $userId.'@example.test']);
        $this->travel(1)->minutes();
    }

    private function standIn(array $behaviour): void
    {
        $this->server ??= PlaidStandInServer::start();
        $this->server->script($behaviour);
        $this->server->bind($this->app);
    }

    /** Forget the previous request's rows, so the next one is a first request (no interval, no memo). */
    private function forgetRows(): void
    {
        foreach (['plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos'] as $table) {
            DB::table($table)->delete();
        }
    }

    private function postFetch(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner, 'api')->postJson(self::URL.'/items/'.$this->itemId.'/bank-fetch');
    }

    /** Ask for a reading and let a real worker take the queued job. */
    private function readOnce(): \Illuminate\Testing\TestResponse
    {
        $response = $this->actingAs($this->owner, 'api')->postJson(self::URL.'/accounts/'.$this->accountId.'/realtime-balance');
        $response->assertStatus(202);
        $this->travel(5)->seconds();
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
        $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'the job did not fail');

        return $response;
    }

    private function assertWithin(string $table, array $columns): void
    {
        foreach (DB::table($table)->get() as $row) {
            foreach ($columns as $column => $max) {
                $value = $row->{$column};
                if ($value !== null) {
                    $this->assertLessThanOrEqual($max, mb_strlen((string) $value, 'UTF-8'), "{$table}.{$column} within {$max} characters");
                    $this->assertTrue(mb_check_encoding((string) $value, 'UTF-8'), "{$table}.{$column} is valid UTF-8");
                }
            }
        }
    }

    private function assertEveryBound(): void
    {
        $this->assertWithin('plaid_bank_fetches', ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64]);
        $this->assertWithin('plaid_balance_reads', ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64]);
        $this->assertWithin('plaid_action_memos', ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64]);
        $this->assertWithin('plaid_item_sync_states', ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255]);
    }

    #[Test]
    public function a_300_character_multibyte_display_message_and_an_over_long_error_code_never_reach_a_column(): void
    {
        $this->setUpLink();
        $long = ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'API_ERROR', 'error_code' => str_repeat('E', 70),
            'display_message' => str_repeat('é', 300), 'error_message' => str_repeat('😀', 300)];

        $this->standIn($long);
        $this->postFetch()->assertStatus(200)->assertJsonPath('data.bank_fetch.state', 'ended');
        $this->assertCount(1, array_filter($this->server->requests(), fn (array $r) => $r['path'] === '/transactions/refresh'), 'premise: the real client met the long answer');
        $fetch = DB::table('plaid_bank_fetches')->where('plaid_item_id', $this->itemId)->first();
        $this->assertSame('ended', $fetch->state, 'the write succeeded on strict MariaDB');
        $this->assertSame('failed', $fetch->outcome);
        $this->assertSame('The fetch from the bank did not complete. You can try again later.', $fetch->message, 'the sentence, never Plaid\'s text');
        $this->assertLessThanOrEqual(64, mb_strlen((string) $fetch->last_error_code), 'the over-long code is dropped or cut, never stored whole');
        $this->assertStringNotContainsString(str_repeat('E', 65), (string) $fetch->last_error_code);

        $this->readOnce();
        $reading = DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId)->first();
        $this->assertSame('ended', $reading->state, 'the write succeeded on strict MariaDB');
        $this->assertSame('failed', $reading->outcome);
        $this->assertSame('The real-time balance reading did not complete. You can try again later.', $reading->message);
        $this->assertLessThanOrEqual(64, mb_strlen((string) $reading->last_error_code));

        $this->assertEveryBound();
        $text = json_encode([DB::table('plaid_bank_fetches')->get(), DB::table('plaid_balance_reads')->get(), DB::table('plaid_action_memos')->get()]);
        $this->assertStringNotContainsString('é', (string) str_replace('é', 'é', (string) $text), 'none of Plaid\'s display_message is stored');
        $this->assertStringNotContainsString('😀', (string) $text);
    }

    #[Test]
    public function every_catalogue_sentence_is_written_once_into_the_fetch_the_reading_and_the_memo_within_its_bound(): void
    {
        $this->setUpLink();
        $written = 0;
        $seen = [];

        foreach (OnDemandCases::table() as $name => $case) {
            if ($case['kind'] === 'link' || $case['behaviour'] === null || isset($case['timeout'])) {
                continue;
            }
            foreach (['fetch', 'reading'] as $action) {
                $expected = OnDemandCases::expected($action, $case);
                $this->forgetRows();
                $this->standIn($case['behaviour'] + ['display_message' => str_repeat('é', 300)]);
                if ($action === 'fetch') {
                    $this->postFetch()->assertStatus(200);
                    $row = DB::table('plaid_bank_fetches')->where('plaid_item_id', $this->itemId)->first();
                    $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->where('action', 'bank_fetch')->first();
                } else {
                    $this->readOnce();
                    $row = DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId)->first();
                    $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->where('action', 'realtime_balance')->first();
                }
                $this->assertSame($expected['outcome'], $row->outcome, "{$action}: outcome for {$name}");
                $this->assertSame($expected['message'], $row->message, "{$action}: the sentence for {$name} is stored whole");
                $this->assertLessThanOrEqual(255, mb_strlen((string) $row->message));
                if ($case['kind'] === 'unavailable') {
                    $this->assertNotNull($memo, "{$action}: the memo for {$name}");
                    $this->assertSame($expected['message'], $memo->message, 'the memo holds the same sentence whole');
                    $this->assertSame($case['memo'], $memo->kind);
                    $seen['memo:'.$expected['message']] = true;
                } else {
                    $this->assertNull($memo);
                }
                $seen[$action.':'.$expected['message']] = true;
                $written++;
                $this->travel(31)->minutes();
            }
        }

        // A reading taken by a worker after its start window: the expired sentence.
        $this->forgetRows();
        $this->actingAs($this->owner, 'api')->postJson(self::URL.'/accounts/'.$this->accountId.'/realtime-balance')->assertStatus(202);
        $this->travel(10)->minutes();
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
        $expired = DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId)->first();
        $this->assertSame('ended', $expired->state);
        $this->assertSame('expired', $expired->outcome);
        $this->assertSame('The real-time balance did not complete. You can ask again.', $expired->message);

        // A link error writes the link's own sentence into the sync state last, since it ends the link's use.
        $this->forgetRows();
        $this->travel(31)->minutes();
        $this->standIn(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'display_message' => str_repeat('é', 300)]);
        $this->postFetch()->assertStatus(200)->assertJsonPath('data.bank_fetch.outcome', 'link_error');
        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('needs_attention', $state->status);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $state->last_error_message));

        $this->assertGreaterThanOrEqual(20, $written, 'premise: every case ran for both actions');
        $this->assertGreaterThanOrEqual(14, count($seen), 'premise: every distinct sentence was written at least once');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_nineteen_digit_balance_goes_through_the_job_exactly(): void
    {
        $this->setUpLink();
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $wire = fn (array $answer, string $current, string $available) => (function () use ($answer, $current, $available) {
            $answer['body'] = str_replace(
                ['"available":0', '"current":0'],
                ['"available":'.$available, '"current":'.$current],
                json_encode($answer['body'])
            );
            $this->assertStringContainsString('"current":'.$current, $answer['body'], 'premise: the wire carries the exact token');

            return $answer;
        })();
        $plaid->routeAlways('/accounts/balance/get', fn (RequestInterface $request) => $wire(
            PlaidResponses::balanceGet([PlaidResponses::account('acc-1', type: 'credit', subtype: 'credit card', current: 0, available: 0)], 'item-len'),
            '999999999999999.9999',
            '-999999999999999.9999'
        ));

        $this->readOnce();

        $account = DB::table('plaid_accounts')->where('id', $this->accountId)->first();
        $this->assertSame('999999999999999.9999', (string) $account->current_balance, '19 digits, 15 before the point and 4 after, stored exactly');
        $this->assertSame('-999999999999999.9999', (string) $account->available_balance);
        $reading = DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId)->first();
        $this->assertSame('ended', $reading->state);
        $this->assertSame('ok', $reading->outcome);
        $this->assertSame('250.0000', (string) $reading->baseline_current, 'the baseline is the pair the account held, written within DECIMAL(19,4)');
        $this->assertSame('750.0000', (string) $reading->baseline_available);
        $this->assertEveryBound();
    }
}
