<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transaction detail, the account credit limit and the re-download marker.
 *
 * Every transaction detail column is nullable: null means "not supplied".
 * `detail_backfill` defaults to 'pending' at the column level, so links that
 * exist before this migration are marked as predating the detail; the model's
 * own default is 'done' for a link created afterwards.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same columns for the
 * SQLite fast suite and must stay identical to this file and to
 * 2026_12_04_000001_create_plaid_tables.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plaid_transactions', function (Blueprint $table) {
            $table->string('payment_channel', 16)->nullable();
            $table->string('merchant_website', 255)->nullable();
            $table->string('merchant_entity_id', 64)->nullable();
            $table->string('category_confidence', 16)->nullable();
            $table->dateTime('transaction_datetime')->nullable();
            $table->dateTime('authorized_datetime')->nullable();
            $table->string('check_number', 64)->nullable();
            $table->string('account_owner', 255)->nullable();
            $table->string('original_description', 512)->nullable();
            $table->string('logo_url', 512)->nullable();
            $table->string('category_icon_url', 512)->nullable();
            $table->string('location_address', 255)->nullable();
            $table->string('location_city', 128)->nullable();
            $table->string('location_region', 128)->nullable();
            $table->string('location_postal_code', 32)->nullable();
            $table->string('location_country', 32)->nullable();
            $table->string('location_store_number', 64)->nullable();
            $table->decimal('location_lat', 9, 6)->nullable();
            $table->decimal('location_lon', 10, 6)->nullable();
            $table->string('payment_reference_number', 128)->nullable();
            $table->string('payment_ppd_id', 128)->nullable();
            $table->string('payment_payee', 255)->nullable();
            $table->string('payment_payer', 255)->nullable();
            $table->string('payment_by_order_of', 255)->nullable();
            $table->string('payment_method', 64)->nullable();
            $table->string('payment_processor', 128)->nullable();
            $table->string('payment_reason', 255)->nullable();
            $table->mediumText('counterparties')->nullable();

            $table->index(['user_id', 'payment_channel', 'date'], 'plaid_transactions_user_channel_date_index');
        });

        Schema::table('plaid_accounts', function (Blueprint $table) {
            $table->decimal('credit_limit', 19, 4)->nullable();
        });

        Schema::table('plaid_item_sync_states', function (Blueprint $table) {
            $table->string('detail_backfill', 16)->default('pending');
            $table->timestamp('detail_backfill_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plaid_item_sync_states', function (Blueprint $table) {
            $table->dropColumn(['detail_backfill', 'detail_backfill_started_at']);
        });

        Schema::table('plaid_accounts', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });

        Schema::table('plaid_transactions', function (Blueprint $table) {
            $table->dropIndex('plaid_transactions_user_channel_date_index');
            $table->dropColumn([
                'payment_channel',
                'merchant_website',
                'merchant_entity_id',
                'category_confidence',
                'transaction_datetime',
                'authorized_datetime',
                'check_number',
                'account_owner',
                'original_description',
                'logo_url',
                'category_icon_url',
                'location_address',
                'location_city',
                'location_region',
                'location_postal_code',
                'location_country',
                'location_store_number',
                'location_lat',
                'location_lon',
                'payment_reference_number',
                'payment_ppd_id',
                'payment_payee',
                'payment_payer',
                'payment_by_order_of',
                'payment_method',
                'payment_processor',
                'payment_reason',
                'counterparties',
            ]);
        });
    }
};
