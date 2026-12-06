<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring transactions (spec 143): the bridged plaid_recurring_streams
 * table, the per-node unbridged plaid_recurring_checks table, a change counter
 * on the sync state, the time streams were last received on the link, and the
 * index membership resolution uses on plaid_transactions.
 *
 * Every added column is nullable or defaulted, so links and transactions that
 * exist before this migration read exactly as before. No separate user_id
 * index on the streams: both composite keys lead with it.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same tables, columns
 * and index for the SQLite fast suite and must stay identical to this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plaid_recurring_streams', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->string('plaid_stream_id', 64);
            $table->string('direction', 8);
            $table->string('description', 512);
            $table->string('merchant_name', 255)->nullable();
            $table->string('frequency', 16);
            $table->string('category_primary', 128)->nullable();
            $table->string('category_detailed', 128)->nullable();
            $table->decimal('average_amount', 19, 4)->nullable();
            $table->string('average_currency_code', 16)->nullable();
            $table->boolean('average_currency_is_official');
            $table->decimal('last_amount', 19, 4)->nullable();
            $table->string('last_currency_code', 16)->nullable();
            $table->boolean('last_currency_is_official');
            $table->date('first_date')->nullable();
            $table->date('last_date')->nullable();
            $table->date('predicted_next_date')->nullable();
            $table->boolean('plaid_is_active');
            $table->string('plaid_status', 24);
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 16)->nullable();
            $table->mediumText('transaction_ids');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_stream_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_recurring_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('claimed_change_seq')->default(0);
            $table->unsignedBigInteger('seen_change_seq')->default(0);
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();
        });

        Schema::table('plaid_item_sync_states', function (Blueprint $table) {
            $table->unsignedBigInteger('transactions_change_seq')->default(0);
        });

        Schema::table('plaid_items', function (Blueprint $table) {
            $table->timestamp('recurring_received_at')->nullable();
        });

        Schema::table('plaid_transactions', function (Blueprint $table) {
            $table->index(['user_id', 'pending_transaction_id'], 'plaid_transactions_user_pending_index');
        });
    }

    public function down(): void
    {
        Schema::table('plaid_transactions', function (Blueprint $table) {
            $table->dropIndex('plaid_transactions_user_pending_index');
        });

        Schema::table('plaid_items', function (Blueprint $table) {
            $table->dropColumn('recurring_received_at');
        });

        Schema::table('plaid_item_sync_states', function (Blueprint $table) {
            $table->dropColumn('transactions_change_seq');
        });

        Schema::dropIfExists('plaid_recurring_checks');
        Schema::dropIfExists('plaid_recurring_streams');
    }
};
