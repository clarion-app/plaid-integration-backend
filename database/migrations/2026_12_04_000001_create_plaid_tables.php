<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The six Plaid tables (spec 137, data-model.md).
 *
 * tests/TestCase.php::declarePlaidTables() declares the same tables for the
 * SQLite fast suite and must stay identical, column for column.
 *
 * No foreign-key constraints: a transaction's plaid_account_id is the
 * deterministic id of its Plaid account, whose row /accounts/get creates only
 * after the sync loop (research R5), so an FK would refuse the first
 * download's writes on MariaDB. The bridge also applies rows on peers in any
 * order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plaid_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('environment', 16);
            $table->text('client_id');
            $table->text('secret');
            $table->string('key_fingerprint', 64);
            $table->string('redirect_uri', 512)->nullable();
            $table->timestamp('secret_updated_at');
            $table->timestamps();
            $table->softDeletes();

            $table->unique('user_id'); // one key set per user; DELETE force-deletes (D5)
        });

        Schema::create('plaid_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('plaid_item_id', 64);
            $table->string('institution_id', 64)->nullable();
            $table->string('institution_name', 255);
            $table->string('key_fingerprint', 64);
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_item_secrets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->text('access_token');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plaid_item_sync_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('status', 24);
            $table->string('attention_reason', 48)->nullable();
            $table->text('cursor')->nullable();
            $table->string('update_status', 48)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error_message', 255)->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamp('readiness_deadline')->nullable();
            $table->timestamp('sync_requested_at')->nullable();
            $table->timestamp('sync_started_at')->nullable();
            $table->timestamp('sync_heartbeat_at')->nullable();
            $table->timestamp('sync_finished_at')->nullable();
            $table->timestamp('removal_requested_at')->nullable();
            $table->boolean('removal_keep_data')->nullable();
            $table->boolean('revoke_unconfirmed')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plaid_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('plaid_item_id')->index();
            $table->string('plaid_account_id', 64);
            $table->string('name', 255);
            $table->string('official_name', 255)->nullable();
            $table->string('mask', 16)->nullable();
            $table->string('type', 32);
            $table->string('subtype', 48)->nullable();
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official');
            $table->decimal('current_balance', 19, 4)->nullable();
            $table->decimal('available_balance', 19, 4)->nullable();
            $table->timestamp('balance_updated_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
        });

        Schema::create('plaid_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_account_id');
            $table->string('plaid_transaction_id', 64);
            $table->string('pending_transaction_id', 64)->nullable();
            $table->date('date');
            $table->date('authorized_date')->nullable();
            $table->string('name', 512);
            $table->string('merchant_name', 255)->nullable();
            $table->decimal('amount', 19, 4);
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official');
            $table->string('category_primary', 128)->nullable();
            $table->string('category_detailed', 128)->nullable();
            $table->boolean('pending');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_transaction_id']);
            $table->index(['user_id', 'date']);
            $table->index(['plaid_account_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plaid_transactions');
        Schema::dropIfExists('plaid_accounts');
        Schema::dropIfExists('plaid_item_sync_states');
        Schema::dropIfExists('plaid_item_secrets');
        Schema::dropIfExists('plaid_items');
        Schema::dropIfExists('plaid_credentials');
    }
};
