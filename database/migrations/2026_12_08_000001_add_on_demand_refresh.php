<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fetch from the bank on demand and real-time balance (spec 142): two new
 * nullable columns and three per-node, unbridged tables.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same columns and
 * tables for the SQLite fast suite and must stay identical to this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plaid_accounts', function (Blueprint $table) {
            $table->timestamp('balance_realtime_at')->nullable();
        });

        Schema::table('plaid_item_sync_states', function (Blueprint $table) {
            $table->timestamp('transactions_changed_at')->nullable();
        });

        Schema::create('plaid_bank_fetches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedTinyInteger('checks_used')->default(0);
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('check_requested_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->index(['state', 'next_check_at']);
        });

        Schema::create('plaid_balance_reads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_account_id')->unique();
            $table->uuid('plaid_item_id')->index();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->decimal('baseline_current', 19, 4)->nullable();
            $table->decimal('baseline_available', 19, 4)->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_action_memos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id');
            $table->uuid('user_id');
            $table->string('action', 24);
            $table->string('kind', 16);
            $table->string('message', 255);
            $table->timestamp('answered_at');
            $table->timestamp('retry_at');
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['plaid_item_id', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plaid_action_memos');
        Schema::dropIfExists('plaid_balance_reads');
        Schema::dropIfExists('plaid_bank_fetches');

        Schema::table('plaid_item_sync_states', function (Blueprint $table) {
            $table->dropColumn('transactions_changed_at');
        });

        Schema::table('plaid_accounts', function (Blueprint $table) {
            $table->dropColumn('balance_realtime_at');
        });
    }
};
