<?php

/*
 * What a report schedule sends, and the claim that it was sent (docs/design.md REP-5, REP-7).
 *
 * A schedule now holds the parameters and the group of the saved view it was made with, copied when it
 * was made with a proof, and names that view by its public id alone: a later change or removal of the
 * view changes nothing the schedule sends, so no foreign key ties the two. The copy is filled from each
 * view a schedule named.
 *
 * An export that a schedule made names the schedule and the day it was sent for, and one schedule and
 * day records one export, which a partial unique index keeps.
 *
 * A schedule's sends (`report_schedule_sends`) are working state: one claim for each schedule and each
 * day it was due, taken before it is sent and marked finished once every holder was told, so a send
 * that failed part way is finished by a later run, a day missed is found from the last day claimed, and
 * no day is sent twice.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Copy the views onto the schedules, name the schedule on its exports, and make the claims' table.
     */
    public function up(): void
    {
        Schema::table('report_schedules', function (Blueprint $table): void {
            $table->text('saved_view')->nullable();
            $table->jsonb('parameters')->nullable();
            $table->text('group_by')->nullable();
        });
        DB::statement('UPDATE report_schedules SET saved_view = saved_views.public_id, parameters = saved_views.parameters, group_by = saved_views.group_by FROM saved_views WHERE saved_views.id = report_schedules.saved_view_id');
        DB::statement("UPDATE report_schedules SET parameters = '{}'::jsonb WHERE parameters IS NULL");
        DB::statement('ALTER TABLE report_schedules ALTER COLUMN parameters SET NOT NULL');
        Schema::table('report_schedules', function (Blueprint $table): void {
            $table->dropForeign(['saved_view_id']);
            $table->dropIndex(['saved_view_id']);
            $table->dropColumn('saved_view_id');
        });

        Schema::table('exports', function (Blueprint $table): void {
            $table->text('report_schedule')->nullable();
            $table->date('schedule_day')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX exports_one_for_a_schedules_day ON exports (report_schedule, schedule_day) WHERE report_schedule IS NOT NULL');
        DB::statement('ALTER TABLE exports ADD CONSTRAINT exports_schedule_and_day CHECK ((report_schedule IS NULL) = (schedule_day IS NULL))');

        Schema::create('report_schedule_sends', function (Blueprint $table): void {
            $table->id();
            $table->text('schedule_public_id');
            $table->date('day');
            $table->timestampTz('claimed_at', 6);
            $table->timestampTz('finished_at', 6)->nullable();

            $table->unique(['schedule_public_id', 'day']);
        });
    }
};
