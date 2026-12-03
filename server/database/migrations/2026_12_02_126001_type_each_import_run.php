<?php

/*
 * The two types of import run (docs/design.md MIG-3, MIG-6): a full run reads the whole source and ends
 * with the comparison, and an incremental run brings what changed at the source since a moment.
 * `import_runs` gains `type`, `full` or `incremental`, and `changed_since`, the moment an incremental run
 * read changes since, null for a full run and set for an incremental one. Every run on file read the whole
 * source, so each is a full run. No column has a default (R51): the default on `type` stands for the length
 * of the statement that adds it, so the runs on file, each a full run, take it, and is dropped before
 * `up()` ends. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the type and the moment, and hold that only an incremental run names a moment.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('import_runs', 'type')) {
            DB::statement("ALTER TABLE import_runs ADD COLUMN type text NOT NULL DEFAULT 'full'");
            DB::statement('ALTER TABLE import_runs ALTER COLUMN type DROP DEFAULT');
        }
        if (! Schema::hasColumn('import_runs', 'changed_since')) {
            Schema::table('import_runs', function (Blueprint $table): void {
                $table->timestampTz('changed_since', 6)->nullable();
            });
        }
        DB::statement('ALTER TABLE import_runs DROP CONSTRAINT IF EXISTS import_runs_type_known');
        DB::statement("ALTER TABLE import_runs ADD CONSTRAINT import_runs_type_known CHECK (type IN ('full', 'incremental'))");
        DB::statement('ALTER TABLE import_runs DROP CONSTRAINT IF EXISTS import_runs_moment_of_incremental');
        DB::statement("ALTER TABLE import_runs ADD CONSTRAINT import_runs_moment_of_incremental CHECK ((type = 'incremental') = (changed_since IS NOT NULL))");
    }
};
