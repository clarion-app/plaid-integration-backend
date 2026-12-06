<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Links, a database queue and HTTP calls for the real-engine consent tests.
 * Builds on MakesHealthLinks (forked children on their own connections).
 *
 * For a RealDatabaseTestCase that also uses MakesHealthLinks.
 */
trait ConsentsOnMariaDb
{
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

    /** The tables every consent test truncates besides the six package tables. */
    protected static function consentTables(): array
    {
        return [
            'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
            'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
        ];
    }

    /**
     * A link with a credit card and a checking account, its history complete,
     * its record 'transactions' (a link from before the feature) and no
     * transaction yet: they come from a real download run.
     */
    protected function cardLinkOnMariaDb(string $key): string
    {
        $itemId = $this->makeLink($key, 'ins_a');
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE', 'cursor' => null]);

        foreach ([['card', 'credit', 'credit card', '4444'], ['checking', 'depository', 'checking', '0000']] as [$suffix, $type, $subtype, $mask]) {
            $account = new PlaidAccount();
            $account->forceFill([
                'id'                   => DeterministicId::account($this->userId, 'acc-'.$key.'-'.$suffix),
                'user_id'              => $this->userId,
                'plaid_item_id'        => $itemId,
                'plaid_account_id'     => 'acc-'.$key.'-'.$suffix,
                'name'                 => 'Fixture '.$suffix,
                'mask'                 => $mask,
                'type'                 => $type,
                'subtype'              => $subtype,
                'currency_code'        => 'USD',
                'currency_is_official' => true,
            ])->save();
        }

        return $itemId;
    }

    protected function ownerUser(): User
    {
        $user = new User();
        $user->forceFill(['id' => $this->userId, 'name' => 'Real DB User', 'email' => $this->userId.'@example.test']);

        return $user;
    }

    protected function consentPost(string $path, array $body = []): TestResponse
    {
        return $this->actingAs($this->ownerUser(), 'api')->postJson('/api/clarion-app/plaid-integration'.$path, $body);
    }

    protected function startConsentOf(string $itemId): TestResponse
    {
        return $this->consentPost('/link-token', ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'liabilities']);
    }

    protected function finishConsentOf(string $itemId): TestResponse
    {
        return $this->consentPost('/items/'.$itemId.'/repaired', ['mode' => 'consent', 'product' => 'liabilities']);
    }

    /** In a child: wait (bounded) for a file another process touches. */
    protected static function waitForFile(string $path, float $seconds = 25.0): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $path);
            if (is_file($path)) {
                return true;
            }
            usleep(20_000);
        }

        return false;
    }
}
