<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liabilities (spec 144): the bridged plaid_liabilities table, the per-node
 * unbridged plaid_liability_checks, plaid_consent_steps and
 * plaid_product_refusals tables, the consented-products record on
 * plaid_items and whether an institution offers liabilities.
 *
 * Every added column on an existing table is nullable or defaulted, so links
 * and institutions that exist before this migration read exactly as before.
 * The three per-node tables have no soft deletes: a soft-deleted row would
 * keep its unique key and block every later claim.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same tables and
 * columns for the SQLite fast suite and must stay identical to this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plaid_liabilities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->string('kind', 16);
            $table->text('aprs');
            $table->boolean('is_overdue')->nullable();
            $table->decimal('last_payment_amount', 19, 4)->nullable();
            $table->date('last_payment_date')->nullable();
            $table->decimal('last_statement_balance', 19, 4)->nullable();
            $table->date('last_statement_issue_date')->nullable();
            $table->decimal('minimum_payment_amount', 19, 4)->nullable();
            $table->date('next_payment_due_date')->nullable();
            $table->decimal('interest_rate_percentage', 10, 6)->nullable();
            $table->string('interest_rate_type', 16)->nullable();
            $table->decimal('origination_principal_amount', 19, 4)->nullable();
            $table->date('origination_date')->nullable();
            $table->decimal('outstanding_interest_amount', 19, 4)->nullable();
            $table->date('expected_payoff_date')->nullable();
            $table->string('loan_name', 255)->nullable();
            $table->string('loan_status_type', 32)->nullable();
            $table->date('loan_status_end_date')->nullable();
            $table->string('repayment_plan_type', 48)->nullable();
            $table->string('repayment_plan_description', 255)->nullable();
            $table->date('maturity_date')->nullable();
            $table->decimal('next_monthly_payment', 19, 4)->nullable();
            $table->decimal('past_due_amount', 19, 4)->nullable();
            $table->decimal('current_late_fee', 19, 4)->nullable();
            $table->decimal('escrow_balance', 19, 4)->nullable();
            $table->string('loan_type_description', 255)->nullable();
            $table->string('loan_term', 64)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_liability_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->string('recent_requests', 64)->default('');
            $table->timestamp('received_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_consent_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id');
            $table->uuid('user_id');
            $table->string('product', 32);
            $table->string('state', 16)->default('idle');
            $table->timestamp('started_at')->nullable();
            $table->uuid('confirm_attempt_id')->nullable();
            $table->timestamp('confirm_claimed_at')->nullable();
            $table->unsignedTinyInteger('confirm_attempts')->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['plaid_item_id', 'product']);
        });

        Schema::create('plaid_product_refusals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('key_fingerprint', 64);
            $table->string('product', 32);
            $table->timestamp('retry_at');
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'key_fingerprint', 'product']);
        });

        Schema::table('plaid_items', function (Blueprint $table) {
            $table->string('consented_products', 255)->default('transactions');
            $table->timestamp('consented_products_at')->nullable();
        });

        Schema::table('plaid_institutions', function (Blueprint $table) {
            $table->boolean('supports_liabilities')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plaid_institutions', function (Blueprint $table) {
            $table->dropColumn('supports_liabilities');
        });

        Schema::table('plaid_items', function (Blueprint $table) {
            $table->dropColumn(['consented_products', 'consented_products_at']);
        });

        Schema::dropIfExists('plaid_product_refusals');
        Schema::dropIfExists('plaid_consent_steps');
        Schema::dropIfExists('plaid_liability_checks');
        Schema::dropIfExists('plaid_liabilities');
    }
};
