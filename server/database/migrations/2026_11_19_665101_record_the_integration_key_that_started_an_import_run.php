<?php

/*
 * The integration key that started an import run (docs/design.md MIG-29, API-22): a key given the
 * permission starts a run of a source, or one that brings a person up to date, and the run records the
 * key. `import_runs` gains `started_by_integration_key_id`, beside `started_by_person`, which may already
 * be null. A run on a schedule sets neither. At most one of the two is set. Every run on file keeps who
 * started it and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that at most one is set.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('import_runs', 'started_by_integration_key_id')) {
            Schema::table('import_runs', function (Blueprint $table): void {
                $table->foreignId('started_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('started_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE import_runs DROP CONSTRAINT IF EXISTS import_runs_one_started_by');
        DB::statement('ALTER TABLE import_runs ADD CONSTRAINT import_runs_one_started_by CHECK (started_by_person IS NULL OR started_by_integration_key_id IS NULL)');
    }
};
