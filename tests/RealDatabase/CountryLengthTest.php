<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Plaid\PlaidCountries;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * The bound of the link's countries on strict MariaDB (R8, G22; the pattern of
 * ConnectionHealthLengthTest). SQLite never enforces a length; the production
 * engine refuses an over-long string, so only a real write through the real
 * endpoint and the real model proves the writer stays inside the 64 characters.
 *
 * The longest value Clarion itself writes is all twenty supported countries:
 * twenty two-letter codes and nineteen commas, 59 characters.
 */
#[Group('real-db')]
class CountryLengthTest extends RealDatabaseTestCase
{
    private const URL = '/api/clarion-app/plaid-integration';

    protected array $seedTables = ['plaid_item_secrets', 'plaid_item_sync_states', 'jobs', 'failed_jobs'];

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

    /** An owner with keys, Plaid's exchange scripted. */
    private function ownerWithExchange(): User
    {
        $userId = (string) Str::uuid();
        $credential = new PlaidCredential();
        $credential->forceFill([
            'user_id'           => $userId,
            'environment'       => 'sandbox',
            'client_id'         => 'SENTINEL-CLIENT-ID-147',
            'secret'            => 'SENTINEL-PLAID-SECRET-147',
            'key_fingerprint'   => KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-147'),
            'secret_updated_at' => Carbon::now(),
        ])->save();

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->route('/item/public_token/exchange', PlaidResponses::publicTokenExchange('access-sandbox-SENTINEL-147', 'item-country-1'));

        $owner = new User();
        $owner->forceFill(['id' => $userId, 'name' => 'Real DB User', 'email' => $userId.'@example.test']);

        return $owner;
    }

    private function link(User $owner): void
    {
        $this->actingAs($owner, 'api')->postJson(self::URL.'/items', [
            'public_token' => 'public-sandbox-country-1',
            'institution'  => ['id' => 'ins_country_1', 'name' => 'Country Bank'],
            'accounts'     => [['id' => 'acc-1', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']],
        ])->assertStatus(201);
    }

    #[Test]
    public function all_twenty_countries_are_stored_as_59_characters_and_read_back_equal(): void
    {
        $this->assertReady();
        $this->assertCount(20, PlaidCountries::SUPPORTED, 'premise: twenty supported countries');
        config(['plaid-integration.country_codes' => implode(',', PlaidCountries::SUPPORTED)]);
        $owner = $this->ownerWithExchange();

        $this->link($owner);

        $rows = DB::table('plaid_items')->where('user_id', $owner->id)->get();
        $this->assertCount(1, $rows, 'the strict engine accepted the link');
        $this->assertObjectHasProperty('country_codes', $rows[0], 'the column exists');
        $this->assertSame(implode(',', PlaidCountries::SUPPORTED), $rows[0]->country_codes);
        $this->assertSame(59, strlen((string) $rows[0]->country_codes));
        $this->assertSame(implode(',', PlaidCountries::SUPPORTED), PlaidItem::where('user_id', $owner->id)->sole()->country_codes, 'the model reads the same value');
    }

    #[Test]
    public function a_setting_of_sixty_four_repeated_tokens_still_stores_at_most_59_characters(): void
    {
        $this->assertReady();
        $tokens = [];
        while (count($tokens) < 64) {
            $tokens = array_merge($tokens, PlaidCountries::SUPPORTED);
        }
        config(['plaid-integration.country_codes' => array_slice($tokens, 0, 64)]);
        $owner = $this->ownerWithExchange();

        $this->link($owner);

        $stored = (string) DB::table('plaid_items')->where('user_id', $owner->id)->value('country_codes');
        $this->assertNotSame('', $stored, 'premise: the link stored its countries');
        $this->assertLessThanOrEqual(59, strlen($stored), 'never more than the twenty distinct codes');
        $this->assertSame(implode(',', PlaidCountries::SUPPORTED), $stored);
    }

    #[Test]
    public function a_65_character_write_through_the_model_is_cut_to_64_and_the_strict_engine_accepts_it(): void
    {
        $this->assertReady();
        $userId = (string) Str::uuid();
        $long = str_repeat('US,', 22); // 66 characters
        $this->assertSame(66, strlen($long), 'premise: over the column');

        $item = new PlaidItem();
        $item->forceFill([
            'user_id'          => $userId,
            'plaid_item_id'    => 'item-country-long',
            'institution_id'   => 'ins_country_long',
            'institution_name' => 'Long Bank',
            'key_fingerprint'  => str_repeat('f', 64),
            'country_codes'    => substr($long, 0, 65),
        ])->save();

        $row = DB::table('plaid_items')->where('user_id', $userId)->first();
        $this->assertNotNull($row, 'the save succeeded on strict MariaDB');
        $this->assertSame(64, strlen((string) $row->country_codes), 'cut to the column, not refused');
    }
}
