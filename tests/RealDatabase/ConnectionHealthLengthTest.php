<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Artisan;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Text and date bounds of the connection health values on the production
 * engine (CLAUDE.md length rule). SQLite never enforces a length or a
 * TIMESTAMP range; strict MariaDB refuses an over-long string and a
 * TIMESTAMP after 2038, so only a real save proves the models cut or store
 * exactly what the columns hold.
 *
 * This is the model half: values are written straight through the models.
 */
#[Group('real-db')]
class ConnectionHealthLengthTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    protected array $seedTables = ['plaid_institutions', 'plaid_item_health_polls', 'plaid_institution_polls'];

    #[Test]
    public function an_institution_with_over_long_values_saves_and_every_text_is_cut_to_its_column(): void
    {
        $this->assertReady();

        $userId = (string) Str::uuid();
        // A 4-byte character straddles the 255th position of the name.
        $name = str_repeat('n', 254).'😀'.str_repeat('x', 345);
        $this->assertSame(600, mb_strlen($name, 'UTF-8'), 'premise: a 600-character name');

        $institution = new PlaidInstitution();
        $institution->forceFill([
            'id'                => DeterministicId::institution($userId, 'ins_long_1'),
            'user_id'           => $userId,
            'institution_id'    => 'ins_long_1',
            'name'              => $name,
            'website'           => 'https://platypus.example/'.str_repeat('w', 575),
            'oauth'             => true,
            'health'            => str_repeat('h', 20),
            'health_checked_at' => Carbon::now(),
        ])->save();

        $row = DB::table('plaid_institutions')->where('user_id', $userId)->first();
        $this->assertNotNull($row, 'the save succeeded on strict MariaDB');

        $this->assertSame(255, mb_strlen((string) $row->name, 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $row->name, 'UTF-8'));
        $this->assertSame(str_repeat('n', 254).'😀', $row->name, 'cut in characters, never inside a character');

        $this->assertLessThanOrEqual(512, mb_strlen((string) $row->website, 'UTF-8'));
        $this->assertSame(16, mb_strlen((string) $row->health, 'UTF-8'));
        $this->assertSame(1, (int) $row->oauth);
        $this->assertSame('ins_long_1', $row->institution_id);
    }

    #[Test]
    public function a_multibyte_website_is_cut_in_characters_not_bytes(): void
    {
        $this->assertReady();

        $userId = (string) Str::uuid();
        $institution = new PlaidInstitution();
        $institution->forceFill([
            'id'             => DeterministicId::institution($userId, 'ins_long_2'),
            'user_id'        => $userId,
            'institution_id' => 'ins_long_2',
            'website'        => 'https://platypus.example/'.str_repeat('é', 600),
        ])->save();

        $website = (string) DB::table('plaid_institutions')->where('user_id', $userId)->value('website');

        $this->assertSame(512, mb_strlen($website, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($website, 'UTF-8'));
    }

    #[Test]
    public function an_item_with_a_long_health_problem_and_a_far_future_expiry_saves(): void
    {
        $this->assertReady();

        $userId = (string) Str::uuid();
        $item = new PlaidItem();
        $item->forceFill([
            'user_id'              => $userId,
            'plaid_item_id'        => 'item-long-1',
            'institution_id'       => 'ins_long_3',
            'institution_name'     => 'Long Bank',
            'key_fingerprint'      => str_repeat('f', 64),
            'health_problem'       => str_repeat('é', 300),
            'consent_expires_at'   => Carbon::parse('2040-06-01 00:00:00', 'UTC'),
            'bank_last_success_at' => Carbon::parse('2099-12-31 23:59:59', 'UTC'),
            'bank_last_failure_at' => Carbon::parse('2000-01-01 00:00:00', 'UTC'),
            'health_checked_at'    => Carbon::now(),
            'repaired_at'          => Carbon::now(),
        ])->save();

        $row = DB::table('plaid_items')->where('user_id', $userId)->first();
        $this->assertNotNull($row, 'the save succeeded on strict MariaDB');

        $this->assertSame(255, mb_strlen((string) $row->health_problem, 'UTF-8'), 'cut to the column');
        $this->assertTrue(mb_check_encoding((string) $row->health_problem, 'UTF-8'));
        $this->assertStringStartsWith('2040-06-01 00:00:00', (string) $row->consent_expires_at, 'a 2040 date is stored exactly (datetime, not timestamp)');
        $this->assertStringStartsWith('2099-12-31 23:59:59', (string) $row->bank_last_success_at);
        $this->assertStringStartsWith('2000-01-01 00:00:00', (string) $row->bank_last_failure_at);
    }

    #[Test]
    public function an_item_keeps_a_255_character_sentence_exactly(): void
    {
        $this->assertReady();

        $userId = (string) Str::uuid();
        $sentence = str_repeat('s', 255);

        $item = new PlaidItem();
        $item->forceFill([
            'user_id'          => $userId,
            'plaid_item_id'    => 'item-long-2',
            'institution_name' => 'Long Bank',
            'key_fingerprint'  => str_repeat('f', 64),
            'health_problem'   => $sentence,
        ])->save();

        $this->assertSame($sentence, DB::table('plaid_items')->where('user_id', $userId)->value('health_problem'));
    }

    #[Test]
    public function the_real_command_stores_cuts_and_drops_each_value_as_the_columns_allow_and_keeps_the_rest_of_the_answer(): void
    {
        $this->assertReady();

        $this->ownerWithKeys();
        $dates = $this->makeLink('dates', null);
        $names = $this->makeLink('names', 'ins_names');
        $script = $this->makeLink('script', 'ins_script');
        $relative = $this->makeLink('relative', 'ins_relative');
        $broken = $this->makeLink('broken', 'ins_broken');

        $longName = str_repeat('n', 254).'😀'.str_repeat('x', 345);
        $this->assertSame(600, mb_strlen($longName, 'UTF-8'), 'premise: a 600-character name');
        $longUrl = 'https://platypus.example/'.str_repeat('é', 600);

        $log = sys_get_temp_dir().'/plaid-health-length-'.bin2hex(random_bytes(4)).'.log';
        $this->scriptCountingPlaid(
            $log,
            function (array $body) {
                return match ($body['access_token']) {
                    // Year 9999 is out of range, 2040 is stored exactly, the id is one character too long.
                    self::SECRET_PREFIX.'dates' => PlaidResponses::itemGet('2040-06-01T00:00:00Z', '9999-12-31T00:00:00Z', '2026-12-01T10:00:00Z', str_repeat('i', 65)),
                    self::SECRET_PREFIX.'names' => PlaidResponses::itemGet('2041-01-01T00:00:00Z', '2026-12-05T08:00:00Z', null, 'ins_names'),
                    self::SECRET_PREFIX.'script' => PlaidResponses::itemGet(null, null, null, 'ins_script'),
                    self::SECRET_PREFIX.'relative' => PlaidResponses::itemGet(null, null, null, 'ins_relative'),
                    default => new ConnectException('cURL error 28: timed out', new Request('POST', 'https://sandbox.plaid.com/item/get')),
                };
            },
            function (array $body) use ($longName, $longUrl) {
                return match ($body['institution_id']) {
                    'ins_names'    => PlaidResponses::institution('ins_names', $longName, $longUrl, true, str_repeat('X', 20), 'HEALTHY'),
                    'ins_script'   => PlaidResponses::institution('ins_script', 'Script Bank', 'javascript:alert(1)', false, 'HEALTHY', 'DOWN'),
                    default        => PlaidResponses::institution((string) $body['institution_id'], 'Relative Bank', '/relative/path', null, 'DEGRADED', null),
                };
            },
        );

        try {
            $this->assertSame(0, Artisan::call('plaid:check-health'), 'every write succeeded on strict MariaDB');
        } finally {
            @unlink($log);
        }

        $item = fn (string $id) => DB::table('plaid_items')->where('id', $id)->first();

        $row = $item($dates);
        $this->assertStringStartsWith('2040-06-01 00:00:00', (string) $row->consent_expires_at, 'a 2040 date is stored exactly');
        $this->assertNull($row->bank_last_success_at, 'a year-9999 date is dropped');
        $this->assertStringStartsWith('2026-12-01 10:00:00', (string) $row->bank_last_failure_at, 'the rest of the answer is still stored');
        $this->assertNull($row->institution_id, 'a 65-character institution id is dropped');
        $this->assertNotNull($row->health_checked_at);
        $this->assertNull($row->health_problem);

        $row = $item($names);
        $this->assertStringStartsWith('2041-01-01 00:00:00', (string) $row->consent_expires_at);
        $institution = DB::table('plaid_institutions')->where('institution_id', 'ins_names')->first();
        $this->assertNotNull($institution, 'the institution with a 600-character name is stored');
        $this->assertSame(str_repeat('n', 254).'😀', $institution->name, 'the name is cut to 255 characters, not inside a character');
        $this->assertNull($institution->website, 'a URL over 512 characters is dropped, not truncated');
        $this->assertSame(1, (int) $institution->oauth, 'the rest of the answer is still stored');
        $this->assertSame('healthy', $institution->health, 'a 20-character status is ignored; the valid one counts');

        $this->assertNull(DB::table('plaid_institutions')->where('institution_id', 'ins_script')->value('website'), 'a javascript: URL is dropped');
        $this->assertSame('down', DB::table('plaid_institutions')->where('institution_id', 'ins_script')->value('health'));
        $this->assertNull(DB::table('plaid_institutions')->where('institution_id', 'ins_relative')->value('website'), 'a relative URL is dropped');
        $this->assertSame('degraded', DB::table('plaid_institutions')->where('institution_id', 'ins_relative')->value('health'));
        $this->assertNull(DB::table('plaid_institutions')->where('institution_id', 'ins_relative')->value('oauth'), 'a missing boolean stays null');

        $problem = (string) $item($broken)->health_problem;
        $this->assertSame('Clarion could not reach Plaid to check this connection. It will check again later.', $problem, 'a failure is one catalogue sentence');
        $this->assertLessThanOrEqual(255, mb_strlen($problem, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($problem, 'UTF-8'));
        $this->assertNull($item($broken)->health_checked_at, 'a failed check is not a check');
    }
}
