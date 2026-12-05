<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The schema the harness-migrated MariaDB ends up with once the transaction
 * detail migration has run (FR-019; research R12, R13; data-model.md).
 *
 * The expectations are a literal copy of the data model, not read back from
 * the migration. The column default of `detail_backfill` is the mechanism
 * that marks every link that existed before the migration as `pending`
 * (`ADD COLUMN ... DEFAULT` fills existing rows), so the test inserts a row
 * the way such a row exists: without naming the column.
 */
#[Group('real-db')]
class DetailBackfillMigrationTest extends RealDatabaseTestCase
{
    /** column => [DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE] for plaid_transactions. */
    private const TRANSACTION_COLUMNS = [
        'payment_channel'          => ['varchar', 16, null, null],
        'merchant_website'         => ['varchar', 255, null, null],
        'merchant_entity_id'       => ['varchar', 64, null, null],
        'category_confidence'      => ['varchar', 16, null, null],
        'transaction_datetime'     => ['datetime', null, null, null],
        'authorized_datetime'      => ['datetime', null, null, null],
        'check_number'             => ['varchar', 64, null, null],
        'account_owner'            => ['varchar', 255, null, null],
        'original_description'     => ['varchar', 512, null, null],
        'logo_url'                 => ['varchar', 512, null, null],
        'category_icon_url'        => ['varchar', 512, null, null],
        'location_address'         => ['varchar', 255, null, null],
        'location_city'            => ['varchar', 128, null, null],
        'location_region'          => ['varchar', 128, null, null],
        'location_postal_code'     => ['varchar', 32, null, null],
        'location_country'         => ['varchar', 32, null, null],
        'location_store_number'    => ['varchar', 64, null, null],
        'location_lat'             => ['decimal', null, 9, 6],
        'location_lon'             => ['decimal', null, 10, 6],
        'payment_reference_number' => ['varchar', 128, null, null],
        'payment_ppd_id'           => ['varchar', 128, null, null],
        'payment_payee'            => ['varchar', 255, null, null],
        'payment_payer'            => ['varchar', 255, null, null],
        'payment_by_order_of'      => ['varchar', 255, null, null],
        'payment_method'           => ['varchar', 64, null, null],
        'payment_processor'        => ['varchar', 128, null, null],
        'payment_reason'           => ['varchar', 255, null, null],
        'counterparties'           => ['mediumtext', 16777215, null, null],
    ];

    #[Test]
    public function strict_sql_mode_is_the_premise(): void
    {
        $this->assertReady();

        $mode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;

        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode, 'the harness engine refuses over-long writes');
    }

    #[Test]
    public function every_transaction_detail_column_has_the_data_model_type_and_is_nullable(): void
    {
        $this->assertReady();

        $this->assertCount(28, self::TRANSACTION_COLUMNS);

        foreach (self::TRANSACTION_COLUMNS as $name => [$type, $length, $precision, $scale]) {
            $column = $this->column('plaid_transactions', $name);
            $this->assertNotNull($column, "plaid_transactions.{$name} must exist");

            $this->assertSame($type, strtolower((string) $column->DATA_TYPE), "{$name} data type");
            $this->assertSame('YES', $column->IS_NULLABLE, "{$name} is nullable (null means not supplied)");
            $this->assertContains($column->COLUMN_DEFAULT, [null, 'NULL'], "{$name} has no non-null default");

            if ($length !== null) {
                $this->assertSame($length, (int) $column->CHARACTER_MAXIMUM_LENGTH, "{$name} length");
            }
            if ($precision !== null) {
                $this->assertSame($precision, (int) $column->NUMERIC_PRECISION, "{$name} precision");
                $this->assertSame($scale, (int) $column->NUMERIC_SCALE, "{$name} scale");
            }
        }
    }

    #[Test]
    public function the_date_times_are_datetime_not_timestamp(): void
    {
        $this->assertReady();

        foreach (['transaction_datetime', 'authorized_datetime'] as $name) {
            $column = $this->column('plaid_transactions', $name);
            $this->assertNotNull($column, "{$name} must exist");
            $this->assertSame('datetime', strtolower((string) $column->DATA_TYPE));
            $this->assertNotSame('timestamp', strtolower((string) $column->DATA_TYPE));
        }
    }

    #[Test]
    public function the_account_credit_limit_is_a_nullable_decimal_nineteen_four(): void
    {
        $this->assertReady();

        $column = $this->column('plaid_accounts', 'credit_limit');

        $this->assertNotNull($column, 'plaid_accounts.credit_limit must exist');
        $this->assertSame('decimal', strtolower((string) $column->DATA_TYPE));
        $this->assertSame(19, (int) $column->NUMERIC_PRECISION);
        $this->assertSame(4, (int) $column->NUMERIC_SCALE);
        $this->assertSame('YES', $column->IS_NULLABLE);
    }

    #[Test]
    public function the_sync_state_marker_columns_have_the_data_model_shape(): void
    {
        $this->assertReady();

        $marker = $this->column('plaid_item_sync_states', 'detail_backfill');
        $this->assertNotNull($marker, 'plaid_item_sync_states.detail_backfill must exist');
        $this->assertSame('varchar', strtolower((string) $marker->DATA_TYPE));
        $this->assertSame(16, (int) $marker->CHARACTER_MAXIMUM_LENGTH);
        $this->assertSame('NO', $marker->IS_NULLABLE);
        $this->assertSame("'pending'", $marker->COLUMN_DEFAULT, 'the column default is pending (R12)');

        $started = $this->column('plaid_item_sync_states', 'detail_backfill_started_at');
        $this->assertNotNull($started, 'plaid_item_sync_states.detail_backfill_started_at must exist');
        $this->assertSame('timestamp', strtolower((string) $started->DATA_TYPE));
        $this->assertSame('YES', $started->IS_NULLABLE);
    }

    #[Test]
    public function the_channel_index_covers_user_channel_and_date_in_that_order(): void
    {
        $this->assertReady();

        $rows = DB::select(
            'SELECT COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            ['plaid_transactions', 'plaid_transactions_user_channel_date_index']
        );

        $this->assertSame(['user_id', 'payment_channel', 'date'], array_map(fn ($r) => $r->COLUMN_NAME, $rows));
    }

    #[Test]
    public function a_sync_state_row_inserted_without_naming_the_marker_reads_pending(): void
    {
        $this->assertReady();

        $id = (string) Str::uuid();
        DB::statement(
            'INSERT INTO plaid_item_sync_states (id, plaid_item_id, user_id, status, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$id, (string) Str::uuid(), (string) Str::uuid(), 'active']
        );

        $row = DB::table('plaid_item_sync_states')->where('id', $id)->first();

        $this->assertObjectHasProperty('detail_backfill', $row, 'the marker column must exist');
        $this->assertSame('pending', $row->detail_backfill);
        $this->assertNull($row->detail_backfill_started_at);
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }
}
