<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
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
    protected array $seedTables = ['plaid_institutions'];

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
}
