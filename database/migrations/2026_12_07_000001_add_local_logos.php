<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Local logos: this node's merchant logo fetch state, the deduplicated
 * stored pictures, the bridged institution logos, and an index on
 * plaid_transactions.logo_url for discovery and the page lookup.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same tables, columns
 * and indexes for the SQLite fast suite and must stay identical to this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plaid_merchant_logos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('url', 512);
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->char('claim_token', 36)->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->string('failure', 32)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->uuid('image_id')->nullable();
            $table->dateTime('stored_at')->nullable();
            $table->timestamps();

            $table->unique('url');
            $table->index(['status', 'next_attempt_at']);
            $table->index('image_id');
        });

        Schema::create('plaid_logo_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('content_sha256', 64)->unique();
            $table->string('format', 8);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedInteger('byte_size');
            $table->binary('data');
            $table->timestamps();
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE plaid_logo_images MODIFY data MEDIUMBLOB NOT NULL');
        }

        Schema::create('plaid_institution_logos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('institution_id', 64);
            $table->uuid('served_id');
            $table->char('content_sha256', 64);
            $table->string('format', 8);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedInteger('byte_size');
            $table->mediumText('data');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'institution_id']);
            $table->unique('served_id');
        });

        Schema::table('plaid_transactions', function (Blueprint $table) {
            $table->index('logo_url', 'plaid_transactions_logo_url_index');
        });
    }

    public function down(): void
    {
        Schema::table('plaid_transactions', function (Blueprint $table) {
            $table->dropIndex('plaid_transactions_logo_url_index');
        });

        Schema::dropIfExists('plaid_institution_logos');
        Schema::dropIfExists('plaid_logo_images');
        Schema::dropIfExists('plaid_merchant_logos');
    }
};
