<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statements: the bridged table of statement rows, the three per-node tables
 * (the list check of each link, the download record of each document and the
 * two store locks) and whether an institution offers statements.
 *
 * The one column added to an existing table is nullable, so institutions that
 * exist before this migration read exactly as before. The per-node tables have
 * no soft deletes: a soft-deleted row would keep its unique key and block
 * every later claim. plaid_product_refusals, plaid_action_memos and
 * plaid_consent_steps are not altered; they only gain a new value.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same tables and
 * columns for the SQLite fast suite and must stay identical to this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plaid_statements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id')->index();
            $table->uuid('plaid_account_id');
            $table->string('plaid_statement_id', 128);
            $table->unsignedSmallInteger('period_year')->nullable();
            $table->unsignedTinyInteger('period_month')->nullable();
            $table->date('posted_on')->nullable();
            $table->string('document_state', 24)->default('waiting');
            $table->unsignedBigInteger('document_bytes')->nullable();
            $table->timestamp('stored_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_statement_id'], 'plaid_statements_user_statement_unique');
            $table->index(['user_id', 'plaid_account_id', 'period_year', 'period_month'], 'plaid_statements_user_account_period_index');
        });

        Schema::create('plaid_statement_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('progress_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('first_listed_at')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('recent_requests', 255)->nullable();
            $table->timestamp('refreshed_at')->nullable();
            $table->string('refresh_outcome', 16)->nullable();
            $table->timestamp('refresh_unavailable_until')->nullable();
            $table->uuid('download_attempt_id')->nullable();
            $table->uuid('download_statement_id')->nullable();
            $table->timestamp('download_started_at')->nullable();
            $table->timestamp('download_queued_at')->nullable();
            $table->timestamp('storage_full_at')->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_statement_downloads', function (Blueprint $table) {
            $table->uuid('statement_id')->primary();
            $table->uuid('plaid_item_id');
            $table->uuid('attempt_id')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('first_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('file_name', 41)->nullable();
            $table->unsignedBigInteger('file_bytes')->nullable();
            $table->timestamp('stored_at')->nullable();
            $table->timestamps();

            $table->index(['plaid_item_id', 'next_attempt_at'], 'plaid_statement_downloads_item_next_index');
            $table->index('file_name');
        });

        Schema::create('plaid_statement_store_locks', function (Blueprint $table) {
            $table->string('name', 16)->primary();
            $table->timestamp('locked_at');
        });

        Schema::table('plaid_institutions', function (Blueprint $table) {
            $table->boolean('supports_statements')->nullable()->after('supports_investments');
        });
    }

    public function down(): void
    {
        Schema::table('plaid_institutions', function (Blueprint $table) {
            $table->dropColumn('supports_statements');
        });

        Schema::dropIfExists('plaid_statement_store_locks');
        Schema::dropIfExists('plaid_statement_downloads');
        Schema::dropIfExists('plaid_statement_checks');
        Schema::dropIfExists('plaid_statements');
    }
};
