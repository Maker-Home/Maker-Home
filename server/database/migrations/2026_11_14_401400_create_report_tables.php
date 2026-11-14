<?php

/*
 * The reports part's tables (docs/design.md REP-3, REP-5, REP-7, REP-8).
 *
 * A saved view (`saved_views`) is one person's named set of a report's parameters. A schedule
 * (`report_schedules`) sends a report, or a saved view of it, daily, weekly or monthly to the holders of
 * a role or to a shared place, and names who made it. An export (`exports`) records each time a report's
 * rows left the system: by which path, for whom or which key, to whom, how many rows and how many people
 * they held; it is never changed. These three are records, so none has a default but its key and public
 * id, and their references act on nothing (R51).
 *
 * A run (`report_runs`) is working state: the kept result of one run, for the one caller who ran it or
 * the one holder a schedule ran it for, as the definition gave it, before anything is taken out for that
 * caller; it is purged by age.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the four tables.
     */
    public function up(): void
    {
        Schema::create('saved_views', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('report_key');
            $table->text('name');
            $table->text('group_by')->nullable();
            $table->jsonb('parameters');
            $table->timestampsTz(6);

            $table->unique(['person_id', 'report_key', 'name']);
        });

        Schema::create('report_schedules', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('report_key');
            $table->foreignId('saved_view_id')->nullable()->constrained('saved_views');
            $table->foreignId('made_by_person_id')->constrained('people');
            $table->text('frequency');
            $table->foreignId('role_id')->nullable()->constrained('roles');
            $table->text('place_plugin')->nullable();
            $table->text('place')->nullable();
            $table->timestampsTz(6);

            $table->index('saved_view_id');
            $table->index('made_by_person_id');
        });
        DB::statement('ALTER TABLE report_schedules ADD CONSTRAINT report_schedules_one_destination CHECK ((role_id IS NULL) <> (place IS NULL) AND (place IS NULL) = (place_plugin IS NULL))');

        Schema::create('exports', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('report_key');
            $table->text('report_run');
            $table->text('path');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->foreignId('integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('sent_to');
            $table->integer('row_count');
            $table->integer('people_count');
            $table->timestampsTz(6);

            $table->index('person_id');
        });

        Schema::create('report_runs', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('report_key');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->foreignId('integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('schedule_public_id')->nullable();
            $table->date('schedule_day')->nullable();
            $table->text('state');
            $table->date('from_day');
            $table->date('to_day');
            $table->timestampTz('at', 6);
            $table->boolean('compare_previous');
            $table->text('group_by')->nullable();
            $table->jsonb('parameters');
            $table->jsonb('result')->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('finished_at', 6)->nullable();

            $table->index('created_at');
            $table->index('person_id');
            $table->unique(['schedule_public_id', 'schedule_day', 'person_id']);
        });
    }
};
