<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * operation_search_index as llm-client's three migrations leave it (create,
 * add type and prompt_content, add coding_project_id and make package_name
 * nullable), declared by hand for the SQLite suite. It has no FULLTEXT index,
 * which SQLite cannot hold. No migration is run.
 *
 * For a Tests\TestCase; call it from defineDatabaseMigrations() or after the
 * application is built.
 */
trait DeclaresOperationIndexTable
{
    protected function declareOperationIndexTable(): void
    {
        Schema::create('operation_search_index', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->default('operation');
            $table->string('coding_project_id')->nullable()->index();
            $table->string('operation_id')->unique();
            $table->string('package_name')->nullable();
            $table->string('summary', 500)->nullable();
            $table->string('method', 10)->nullable();
            $table->string('path', 1000)->nullable();
            $table->text('searchable_text');
            $table->json('param_schema')->nullable();
            $table->text('prompt_content')->nullable();
            $table->timestamps();
        });
    }
}
