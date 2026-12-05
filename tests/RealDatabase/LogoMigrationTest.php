<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The logo migration on the production engine (FR-012, FR-019, research R13,
 * quickstart §11; data-model §1–§4).
 *
 * The harness has already migrated everything, so the test rolls back only the
 * logo migration inside its own throwaway database, writes earlier data the
 * way spec 137, 139 and 140 left it, migrates up again and compares. The
 * expected schema is a literal copy of the data model, not read back from the
 * migration.
 */
#[Group('real-db')]
class LogoMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_07_000001_add_local_logos.php';

    protected array $seedTables = [
        'plaid_institutions', 'plaid_item_health_polls', 'plaid_institution_polls',
        'plaid_merchant_logos', 'plaid_logo_images', 'plaid_institution_logos',
    ];

    /** column => [DATA_TYPE(s), CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE or null when the data model is silent, 'unsigned'?] */
    private const MERCHANT_COLUMNS = [
        'id'              => [['char', 'uuid'], null, 'NO', false],
        'url'             => [['varchar'], 512, 'NO', false],
        'status'          => [['varchar'], 16, 'NO', false],
        'attempts'        => [['tinyint'], null, 'NO', true],
        'next_attempt_at' => [['datetime'], null, 'YES', false],
        'claim_token'     => [['char'], 36, 'YES', false],
        'last_attempt_at' => [['datetime'], null, 'YES', false],
        'failure'         => [['varchar'], 32, 'YES', false],
        'http_status'     => [['smallint'], null, 'YES', true],
        'image_id'        => [['char', 'uuid'], null, 'YES', false],
        'stored_at'       => [['datetime'], null, 'YES', false],
        'created_at'      => [['timestamp'], null, 'YES', false],
        'updated_at'      => [['timestamp'], null, 'YES', false],
    ];

    private const IMAGE_COLUMNS = [
        'id'             => [['char', 'uuid'], null, 'NO', false],
        'content_sha256' => [['char'], 64, 'NO', false],
        'format'         => [['varchar'], 8, 'NO', false],
        'width'          => [['smallint'], null, 'NO', true],
        'height'         => [['smallint'], null, 'NO', true],
        'byte_size'      => [['int'], null, 'NO', true],
        'data'           => [['mediumblob'], null, 'NO', false],
        'created_at'     => [['timestamp'], null, 'YES', false],
        'updated_at'     => [['timestamp'], null, 'YES', false],
    ];

    private const INSTITUTION_LOGO_COLUMNS = [
        'id'             => [['char', 'uuid'], null, 'NO', false],
        'user_id'        => [['char', 'uuid'], null, 'NO', false],
        'institution_id' => [['varchar'], 64, 'NO', false],
        'served_id'      => [['char', 'uuid'], null, 'NO', false],
        'content_sha256' => [['char'], 64, 'NO', false],
        'format'         => [['varchar'], 8, 'NO', false],
        'width'          => [['smallint'], null, 'NO', true],
        'height'         => [['smallint'], null, 'NO', true],
        'byte_size'      => [['int'], null, 'NO', true],
        'data'           => [['mediumtext'], null, 'NO', false],
        'created_at'     => [['timestamp'], null, 'YES', false],
        'updated_at'     => [['timestamp'], null, 'YES', false],
        'deleted_at'     => [['timestamp'], null, 'YES', false],
    ];

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    private function migrateLogos(): int
    {
        return Artisan::call('migrate', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function rollBackLogos(): int
    {
        return Artisan::call('migrate:rollback', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function hasTable(string $table): bool
    {
        return DB::getSchemaBuilder()->hasTable($table);
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(string $table): array
    {
        return array_map(fn ($row) => (array) $row, DB::select("SELECT * FROM `{$table}` ORDER BY id"));
    }

    #[Test]
    public function strict_sql_mode_is_the_premise(): void
    {
        $this->assertReady();

        $this->assertStringContainsString('STRICT_TRANS_TABLES', (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m);
    }

    #[Test]
    public function the_migration_exists_and_the_three_tables_have_the_data_model_columns(): void
    {
        $this->assertReady();

        $this->assertFileExists($this->migrationFile(), 'the logo migration is part of the package');
        $this->assertColumns('plaid_merchant_logos', self::MERCHANT_COLUMNS);
        $this->assertColumns('plaid_logo_images', self::IMAGE_COLUMNS);
        $this->assertColumns('plaid_institution_logos', self::INSTITUTION_LOGO_COLUMNS);

        $this->assertNull($this->column('plaid_merchant_logos', 'deleted_at'), 'merchant fetch state has no soft delete');
        $this->assertNull($this->column('plaid_logo_images', 'deleted_at'), 'images have no soft delete');
        $this->assertContains((string) $this->column('plaid_merchant_logos', 'attempts')->COLUMN_DEFAULT, ['0'], 'attempts defaults to 0');
    }

    #[Test]
    public function the_unique_keys_and_the_lookup_indexes_exist(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasIndex('plaid_merchant_logos', ['url'], unique: true), 'unique(url)');
        $this->assertTrue($this->hasIndex('plaid_merchant_logos', ['status', 'next_attempt_at'], unique: false), 'index(status, next_attempt_at)');
        $this->assertTrue($this->hasIndex('plaid_merchant_logos', ['image_id'], unique: false), 'index(image_id)');
        $this->assertTrue($this->hasIndex('plaid_logo_images', ['content_sha256'], unique: true), 'unique(content_sha256)');
        $this->assertTrue($this->hasIndex('plaid_institution_logos', ['user_id', 'institution_id'], unique: true), 'unique(user_id, institution_id)');
        $this->assertTrue($this->hasIndex('plaid_institution_logos', ['served_id'], unique: true), 'unique(served_id)');
        $this->assertTrue($this->hasIndex('plaid_institution_logos', ['user_id'], unique: false), 'user_id is indexed');
        $this->assertTrue($this->hasIndex('plaid_transactions', ['logo_url'], unique: false, name: 'plaid_transactions_logo_url_index'), 'plaid_transactions_logo_url_index');
    }

    #[Test]
    public function a_262144_byte_blob_round_trips_with_the_same_sha256(): void
    {
        $this->assertReady();

        $bytes = random_bytes(262144);
        $id = (string) Str::uuid();
        DB::statement(
            'INSERT INTO plaid_logo_images (id, content_sha256, format, width, height, byte_size, data, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, ?, UNHEX(?), NOW(), NOW())',
            [$id, hash('sha256', $bytes), 'png', 64, 64, 262144, bin2hex($bytes)]
        );

        $row = DB::selectOne('SELECT LENGTH(data) AS n, SHA2(data, 256) AS h FROM plaid_logo_images WHERE id = ?', [$id]);
        $this->assertSame(262144, (int) $row->n, 'the whole blob is stored (a plain BLOB would refuse it)');
        $this->assertSame(hash('sha256', $bytes), $row->h);
        $this->assertSame(hash('sha256', $bytes), hash('sha256', (string) DB::table('plaid_logo_images')->where('id', $id)->value('data')), 'and reads back identical');
    }

    #[Test]
    public function rolling_the_migration_back_and_up_leaves_every_earlier_row_byte_identical(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the logo migration is part of the package');

        $this->assertSame(0, $this->rollBackLogos(), 'down() succeeds on the production engine');
        try {
            foreach (['plaid_merchant_logos', 'plaid_logo_images', 'plaid_institution_logos'] as $table) {
                $this->assertFalse($this->hasTable($table), "down() drops {$table}");
            }
            $this->assertFalse(
                $this->hasIndex('plaid_transactions', ['logo_url'], unique: false, name: 'plaid_transactions_logo_url_index'),
                'down() drops the logo_url index'
            );
            $this->assertTrue($this->hasTable('plaid_transactions'), 'down() drops only what this migration made');
            $this->assertTrue($this->hasTable('plaid_institutions'));

            $this->seedEarlierData();
            $before = [
                'plaid_items'        => $this->snapshot('plaid_items'),
                'plaid_transactions' => $this->snapshot('plaid_transactions'),
                'plaid_institutions' => $this->snapshot('plaid_institutions'),
            ];
            $this->assertCount(3, $before['plaid_transactions'], 'premise: earlier data exists');

            $this->assertSame(0, $this->migrateLogos(), 'the migration runs against data from specs 137, 139 and 140');

            foreach ($before as $table => $rows) {
                $this->assertSame($rows, $this->snapshot($table), "{$table} is byte-identical after the migration");
            }
            foreach (['plaid_merchant_logos', 'plaid_logo_images', 'plaid_institution_logos'] as $table) {
                $this->assertTrue($this->hasTable($table), "{$table} exists after the migration");
                $this->assertSame(0, (int) DB::table($table)->count(), "{$table} starts empty (discovery fills it later)");
            }
            $this->assertTrue($this->hasIndex('plaid_transactions', ['logo_url'], unique: false, name: 'plaid_transactions_logo_url_index'));
        } finally {
            if (!$this->hasTable('plaid_merchant_logos')) {
                $this->migrateLogos();
            }
        }
    }

    private function seedEarlierData(): void
    {
        $userId = (string) Str::uuid();
        $itemId = (string) Str::uuid();
        $accountId = (string) Str::uuid();

        DB::statement(
            'INSERT INTO plaid_items (id, user_id, plaid_item_id, institution_id, institution_name, key_fingerprint, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$itemId, $userId, 'item-logo-mig', 'ins_logo_mig', 'Migration Bank', str_repeat('a', 64)]
        );
        DB::statement(
            'INSERT INTO plaid_institutions (id, user_id, institution_id, name, website, oauth, health, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())',
            [(string) Str::uuid(), $userId, 'ins_logo_mig', 'Migration Bank', 'https://bank.example', 'healthy']
        );

        $logoUrls = ['https://logos.example/one.png', null, 'https://logos.example/'.str_repeat('é', 490)];
        foreach ($logoUrls as $i => $logoUrl) {
            DB::table('plaid_transactions')->insert([
                'id'                   => (string) Str::uuid(),
                'user_id'              => $userId,
                'plaid_account_id'     => $accountId,
                'plaid_transaction_id' => 'txn-logo-mig-'.$i,
                'date'                 => '2026-12-0'.($i + 1),
                'name'                 => 'Migration purchase '.$i,
                'amount'               => '12.3400',
                'currency_is_official' => true,
                'pending'              => false,
                'logo_url'             => $logoUrl,
                'payment_channel'      => 'online',
                'created_at'           => '2026-12-05 10:00:00',
                'updated_at'           => '2026-12-05 10:00:00',
            ]);
        }
    }

    /** @param array<string, array{0: list<string>, 1: int|null, 2: string, 3: bool}> $expected */
    private function assertColumns(string $table, array $expected): void
    {
        $this->assertTrue($this->hasTable($table), "{$table} must exist");

        foreach ($expected as $name => [$types, $length, $nullable, $unsigned]) {
            $column = $this->column($table, $name);
            $this->assertNotNull($column, "{$table}.{$name} must exist");

            $this->assertContains(strtolower((string) $column->DATA_TYPE), $types, "{$table}.{$name} data type");
            $this->assertSame($nullable, $column->IS_NULLABLE, "{$table}.{$name} nullability");
            if ($length !== null) {
                $this->assertSame($length, (int) $column->CHARACTER_MAXIMUM_LENGTH, "{$table}.{$name} length");
            }
            if ($unsigned) {
                $this->assertStringContainsString('unsigned', strtolower((string) $column->COLUMN_TYPE), "{$table}.{$name} is unsigned");
            }
        }
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }

    /** @param list<string> $columns in index order */
    private function hasIndex(string $table, array $columns, bool $unique, ?string $name = null): bool
    {
        $rows = DB::select(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        );

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->INDEX_NAME]['unique'] = (int) $row->NON_UNIQUE === 0;
            $indexes[$row->INDEX_NAME]['columns'][] = $row->COLUMN_NAME;
        }

        foreach ($indexes as $indexName => $index) {
            if ($name !== null && $indexName !== $name) {
                continue;
            }
            if ($index['columns'] === $columns && $index['unique'] === $unique) {
                return true;
            }
        }

        return false;
    }
}
