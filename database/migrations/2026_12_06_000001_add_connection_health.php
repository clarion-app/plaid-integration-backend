<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connection health: what Plaid reports about a link's consent and the
 * bank's recent updates, the institution's own details and health, and this
 * node's polling bookkeeping.
 *
 * The six new plaid_items columns are nullable, so links that exist before
 * this migration read them all as null until their first check. The
 * Plaid-supplied instants are datetime, not timestamp: a timestamp ends in
 * 2038. health_checked_at and repaired_at are Clarion's own clock, so they
 * are timestamps.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same columns and
 * tables for the SQLite fast suite and must stay identical to this file and
 * to 2026_12_04_000001_create_plaid_tables.php and
 * 2026_12_05_000001_add_transaction_detail.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plaid_items', function (Blueprint $table) {
            $table->dateTime('consent_expires_at')->nullable();
            $table->dateTime('bank_last_success_at')->nullable();
            $table->dateTime('bank_last_failure_at')->nullable();
            $table->timestamp('health_checked_at')->nullable();
            $table->string('health_problem', 255)->nullable();
            $table->timestamp('repaired_at')->nullable();
        });

        Schema::create('plaid_institutions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('institution_id', 64);
            $table->string('name', 255)->nullable();
            $table->string('website', 512)->nullable();
            $table->boolean('oauth')->nullable();
            $table->string('health', 16)->nullable();
            $table->timestamp('health_checked_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'institution_id']);
        });

        Schema::create('plaid_item_health_polls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->timestamp('next_check_at')->nullable()->index();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('recheck_due_at')->nullable();
            $table->timestamp('last_recheck_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->timestamps();
        });

        Schema::create('plaid_institution_polls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('institution_id', 64);
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'institution_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plaid_institution_polls');
        Schema::dropIfExists('plaid_item_health_polls');
        Schema::dropIfExists('plaid_institutions');

        Schema::table('plaid_items', function (Blueprint $table) {
            $table->dropColumn([
                'consent_expires_at',
                'bank_last_success_at',
                'bank_last_failure_at',
                'health_checked_at',
                'health_problem',
                'repaired_at',
            ]);
        });
    }
};
