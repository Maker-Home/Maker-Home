<?php

/*
 * A class's rules are its course's, and are kept there alone (docs/design.md EVT-1, R570, R392, D234). A
 * course now states its categories, who it is for and whether the waiver is asked, beside its age lines,
 * and every class of it reads them from the course. A class keeps only what is its own. Whether an event is
 * private becomes a fact of its own, apart from who it is for, which has two values. An event may carry a
 * note for that one event.
 *
 * It changes the schema alone, since it runs on a database with no course and no event.
 *
 * Like every column of a record table, none has a default (R51): the two columns that must not be empty
 * are added empty, filled, and only then made required.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the course's rules and the event's own facts, fill them from what is on file, drop a class's
     * copies, and hold the new shape with constraints.
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->text('audience')->nullable();
            $table->boolean('waiver_asked')->nullable();
        });
        Schema::create('course_category_links', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->constrained('courses');
            $table->foreignId('event_category_id')->constrained('event_categories');
            $table->timestampsTz(6);

            $table->unique(['course_id', 'event_category_id']);
            $table->index('event_category_id');
        });
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_audience_known');
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_private_never_published');
        Schema::table('events', function (Blueprint $table): void {
            $table->boolean('private')->nullable();
            $table->text('note')->nullable();
            $table->text('title')->nullable()->change();
            $table->text('description')->nullable()->change();
            $table->text('audience')->nullable()->change();
            $table->boolean('waiver_asked')->nullable()->change();
        });

        DB::statement('ALTER TABLE courses ALTER COLUMN audience SET NOT NULL');
        DB::statement('ALTER TABLE courses ALTER COLUMN waiver_asked SET NOT NULL');
        DB::statement("ALTER TABLE courses ADD CONSTRAINT courses_audience_known CHECK (audience IN ('everyone', 'members'))");
        DB::statement('ALTER TABLE events ALTER COLUMN private SET NOT NULL');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_audience_known CHECK (audience IN ('everyone', 'members'))");
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_private_never_published CHECK (NOT private OR published_at IS NULL)');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_rules_of_a_general_event_alone CHECK ((course_id IS NULL) = (title IS NOT NULL) AND (course_id IS NULL) = (description IS NOT NULL) AND (course_id IS NULL) = (audience IS NOT NULL) AND (course_id IS NULL) = (waiver_asked IS NOT NULL))');
    }
};
