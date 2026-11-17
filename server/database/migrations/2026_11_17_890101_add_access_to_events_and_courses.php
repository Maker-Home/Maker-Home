<?php

/*
 * What a registration lets its holder into (docs/design.md EVT-34, D122, D285, R392): an event holds the
 * areas whose readers it opens (`event_access_areas`), the tools it opens with whether each waits for an
 * instructor (`event_access_tools`), the window before each meeting starts and after it ends
 * (`events.access_starts_before_seconds`, `events.access_ends_after_seconds`, each 0 to 7,200 seconds),
 * and whether an outside door waits for an instructor (`events.instructor_first_at_outside_doors`). A
 * course holds the same as a usual arrangement, which a class takes when it is made (`course_access_areas`,
 * `course_access_tools` and the same three columns on `courses`).
 *
 * Every event and course on record is given what a new one starts with: no place, a quarter of an hour
 * either side and an outside door that waits, so nothing opens that did not before. A place is named once
 * on each. Like every record table, none has a default but its key and public id, and their references act
 * on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the three columns to events and courses, and the four tables of places.
     */
    public function up(): void
    {
        foreach (['events' => 'event', 'courses' => 'course'] as $table => $owner) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN access_starts_before_seconds integer NOT NULL DEFAULT 900");
            DB::statement("ALTER TABLE {$table} ADD COLUMN access_ends_after_seconds integer NOT NULL DEFAULT 900");
            DB::statement("ALTER TABLE {$table} ADD COLUMN instructor_first_at_outside_doors boolean NOT NULL DEFAULT true");
            foreach (['access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors'] as $column) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} DROP DEFAULT");
            }
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_access_window_in_bounds CHECK (access_starts_before_seconds BETWEEN 0 AND 7200 AND access_ends_after_seconds BETWEEN 0 AND 7200)");

            Schema::create("{$owner}_access_areas", function (Blueprint $places) use ($owner, $table): void {
                $places->id();
                $places->text('public_id')->unique();
                $places->foreignId("{$owner}_id")->constrained($table);
                $places->foreignId('area_id')->constrained('areas');
                $places->timestampsTz(6);

                $places->unique(["{$owner}_id", 'area_id']);
                $places->index('area_id');
            });

            Schema::create("{$owner}_access_tools", function (Blueprint $places) use ($owner, $table): void {
                $places->id();
                $places->text('public_id')->unique();
                $places->foreignId("{$owner}_id")->constrained($table);
                $places->foreignId('tool_id')->constrained('tools');
                $places->boolean('instructor_first');
                $places->timestampsTz(6);

                $places->unique(["{$owner}_id", 'tool_id']);
                $places->index('tool_id');
            });
        }
    }
};
