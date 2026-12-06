<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Investments (spec 145): the four bridged tables (securities, the holdings
 * set of each investment account, the receipt times of each account and the
 * investment transactions), the per-node unbridged check and owner-lock
 * tables, and whether an institution offers investments.
 *
 * The one column added to an existing table is nullable, so institutions that
 * exist before this migration read exactly as before. The two per-node tables
 * have no soft deletes: a soft-deleted row would keep its unique key and block
 * every later claim. plaid_product_refusals is not altered.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same tables and
 * columns for the SQLite fast suite and must stay identical to this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plaid_securities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('plaid_security_id', 64);
            $table->string('name', 255)->nullable();
            $table->string('ticker_symbol', 32)->nullable();
            $table->string('type', 32)->nullable();
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official')->default(false);
            $table->timestamp('described_at');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_security_id']);
            $table->index('user_id');
        });

        Schema::create('plaid_investment_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->mediumText('holdings')->default('[]');
            $table->unsignedInteger('holdings_count')->default(0);
            $table->boolean('holdings_truncated')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_investment_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->timestamp('holdings_received_at')->nullable();
            $table->timestamp('transactions_received_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_investment_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->string('plaid_investment_transaction_id', 64);
            $table->uuid('security_id')->nullable();
            $table->date('date');
            $table->string('type', 16)->nullable();
            $table->string('subtype', 48)->nullable();
            $table->string('name', 255)->nullable();
            $table->decimal('quantity', 32, 10)->nullable();
            $table->decimal('price', 28, 10)->nullable();
            $table->decimal('amount', 24, 6)->nullable();
            $table->decimal('fees', 24, 6)->nullable();
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_investment_transaction_id'], 'plaid_inv_tx_user_tx_id_unique');
            $table->index(['user_id', 'plaid_account_id', 'date'], 'plaid_inv_tx_user_account_date_index');
            $table->index('plaid_item_id');
        });

        Schema::create('plaid_investment_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('progress_at')->nullable();
            $table->string('recent_requests', 64)->default('');
            $table->timestamp('completed_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('holdings_outcome', 16)->nullable();
            $table->string('transactions_outcome', 16)->nullable();
            $table->string('failed_part', 16)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->date('complete_through')->nullable();
            $table->date('window_start')->nullable();
            $table->date('window_end')->nullable();
            $table->boolean('window_full')->default(false);
            $table->unsignedInteger('next_offset')->default(0);
            $table->unsignedInteger('window_total')->nullable();
            $table->unsignedInteger('seen_count')->default(0);
            $table->unsignedTinyInteger('incomplete_reads')->default(0);
            $table->timestamp('gap_noted_at')->nullable();
            $table->timestamp('first_complete_at')->nullable();
            $table->timestamp('last_full_read_at')->nullable();
            $table->timestamp('history_settled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_investment_owner_locks', function (Blueprint $table) {
            $table->uuid('user_id')->primary();
            $table->timestamp('locked_at');
        });

        Schema::table('plaid_institutions', function (Blueprint $table) {
            $table->boolean('supports_investments')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plaid_institutions', function (Blueprint $table) {
            $table->dropColumn('supports_investments');
        });

        Schema::dropIfExists('plaid_investment_owner_locks');
        Schema::dropIfExists('plaid_investment_checks');
        Schema::dropIfExists('plaid_investment_transactions');
        Schema::dropIfExists('plaid_investment_receipts');
        Schema::dropIfExists('plaid_investment_accounts');
        Schema::dropIfExists('plaid_securities');
    }
};
