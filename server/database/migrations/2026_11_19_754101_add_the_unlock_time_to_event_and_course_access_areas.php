<?php

/*
 * A door kept unlocked by itself for an event (docs/design.md EVT-39): each area an event's or a course's
 * access names may carry how long its door stays unlocked, in seconds from the opening of the window
 * before each meeting (`unlock_seconds`). Null keeps the door locked, and a time is at least a minute.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column to the areas of an event's and a course's access.
     */
    public function up(): void
    {
        foreach (['event_access_areas', 'course_access_areas'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN unlock_seconds integer NULL");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_unlock_seconds_at_least_a_minute CHECK (unlock_seconds IS NULL OR unlock_seconds >= 60)");
        }
    }
};
