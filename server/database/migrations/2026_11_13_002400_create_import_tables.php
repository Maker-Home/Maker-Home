<?php

/*
 * The import's records (docs/design.md MIG-2, MIG-3, MIG-6, MIG-29): every run of an import, the links
 * that join a source's record to the local record it became, the records a run could not place, and
 * each run's comparison with its source. All four are records, audited, with a public id; no column has
 * a default and no foreign key acts by itself (R51).
 *
 * A run names who started it by their public id, as the trail does, and the person it brought up to
 * date by row key, since a merge moves that reference. A link names exactly one local record, in the
 * column of its kind, and a source's record is linked once per source and kind.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and the checks that hold their rules.
     */
    public function up(): void
    {
        Schema::create('import_runs', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('provider_id')->constrained('providers');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->text('started_by_person')->nullable();
            $table->boolean('dry_run');
            $table->text('state');
            $table->integer('made_count');
            $table->integer('changed_count');
            $table->integer('unchanged_count');
            $table->integer('unplaced_count');
            $table->integer('refused_count');
            $table->integer('possible_duplicate_count');
            $table->text('failure')->nullable();
            $table->timestampTz('started_at', 6)->nullable();
            $table->timestampTz('finished_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['provider_id', 'state']);
            $table->index('person_id');
        });
        DB::statement("ALTER TABLE import_runs ADD CONSTRAINT import_runs_state_known CHECK (state IN ('waiting', 'running', 'finished', 'failed'))");
        DB::statement('ALTER TABLE import_runs ADD CONSTRAINT import_runs_counts_not_negative CHECK (made_count >= 0 AND changed_count >= 0 AND unchanged_count >= 0 AND unplaced_count >= 0 AND refused_count >= 0 AND possible_duplicate_count >= 0)');

        Schema::create('import_links', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('provider_id')->constrained('providers');
            $table->text('kind');
            $table->text('source_reference');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->foreignId('household_id')->nullable()->constrained('households');
            $table->foreignId('membership_id')->nullable()->constrained('memberships');
            $table->timestampsTz(6);

            $table->unique(['provider_id', 'kind', 'source_reference']);
            $table->index('person_id');
            $table->index('household_id');
            $table->index('membership_id');
        });
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_kind_known CHECK (kind IN ('person', 'household', 'membership'))");
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_one_local_record CHECK ((kind = 'person') = (person_id IS NOT NULL) AND (kind = 'household') = (household_id IS NOT NULL) AND (kind = 'membership') = (membership_id IS NOT NULL))");

        Schema::create('import_unplaced_records', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('import_run_id')->constrained('import_runs');
            $table->text('kind');
            $table->text('source_reference');
            $table->text('reason');
            $table->timestampsTz(6);

            $table->index('import_run_id');
        });

        Schema::create('import_comparison_rows', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('import_run_id')->constrained('import_runs');
            $table->integer('position');
            $table->text('measure');
            $table->bigInteger('source_figure');
            $table->bigInteger('here_figure');
            $table->timestampsTz(6);

            $table->unique(['import_run_id', 'position']);
        });
    }
};
