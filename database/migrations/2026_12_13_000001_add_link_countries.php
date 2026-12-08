<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The countries on offer when the link was made (POST /items), as a comma
 * list of two-letter codes. Nullable with no default: links that exist before this
 * migration read NULL, which means the United States.
 *
 * tests/TestCase.php::declarePlaidTables() declares the same column for the
 * SQLite fast suite and must stay identical to this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plaid_items', function (Blueprint $table) {
            $table->string('country_codes', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plaid_items', function (Blueprint $table) {
            $table->dropColumn('country_codes');
        });
    }
};
