<?php

/*
 * Import runs, the records a run could not place and its comparison lines become working state
 * (docs/design.md R88, D154, AUD-1): they say how a run went, are written without audit entries through
 * the imports part's working store, and a daily purge removes a run past a setting's age with its lists.
 * What a real run writes to people, households and memberships stays audited record by record.
 *
 * A list's line is never named outside the server, so its public id goes. One run of a source at a time
 * is held by the database as well as by the start lock: a partial unique index allows one waiting or
 * running run of each source (L24-12). The purge reads runs by when they ended.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the lists' public ids, and add the index of one run in progress and the purge's index.
     */
    public function up(): void
    {
        Schema::table('import_unplaced_records', function (Blueprint $table): void {
            $table->dropColumn('public_id');
        });
        Schema::table('import_comparison_rows', function (Blueprint $table): void {
            $table->dropColumn('public_id');
        });
        DB::statement("CREATE UNIQUE INDEX import_runs_one_in_progress ON import_runs (provider_id) WHERE state IN ('waiting', 'running')");
        Schema::table('import_runs', function (Blueprint $table): void {
            $table->index('finished_at');
        });
    }
};
