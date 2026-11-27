<?php

/*
 * items.shown_in_store and `listed_items`, a record (docs/design.md SVC-13, EVT-45).
 *
 * An item says whether the Store shows it. Every item there is shown, as a new one is unless said, and
 * the default that gives them so is dropped once they have it, so no column of a record is filled by
 * the database (R51).
 *
 * A course, for every class of it, and a general event list Store items that go with them: one row for
 * each item a course or a general event lists, at its place in the list, from 1. A row belongs to a
 * course or to an event, exactly one of the two. A list names an item once and one item at each place;
 * the place is checked when the change commits, so a list put in another order is written row by row.
 * Each row is a record, audited as a change of the course or the event it belongs to, with a public id.
 * No row names a person, so a merge touches neither. No reference acts by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and the table.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE items ADD COLUMN shown_in_store boolean NOT NULL DEFAULT true');
        DB::statement('ALTER TABLE items ALTER COLUMN shown_in_store DROP DEFAULT');

        Schema::create('listed_items', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->nullable()->constrained('courses');
            $table->foreignId('event_id')->nullable()->constrained('events');
            $table->foreignId('item_id')->constrained('items');
            $table->smallInteger('position');
            $table->timestampsTz(6);

            $table->index('item_id');
        });
        DB::statement('ALTER TABLE listed_items ADD CONSTRAINT listed_items_one_owner CHECK ((course_id IS NULL) <> (event_id IS NULL))');
        DB::statement('ALTER TABLE listed_items ADD CONSTRAINT listed_items_position_from_one CHECK (position >= 1)');
        DB::statement('ALTER TABLE listed_items ADD CONSTRAINT listed_items_once_on_a_course UNIQUE (course_id, item_id)');
        DB::statement('ALTER TABLE listed_items ADD CONSTRAINT listed_items_once_on_an_event UNIQUE (event_id, item_id)');
        DB::statement('ALTER TABLE listed_items ADD CONSTRAINT listed_items_one_at_each_place_of_a_course UNIQUE (course_id, position) DEFERRABLE INITIALLY DEFERRED');
        DB::statement('ALTER TABLE listed_items ADD CONSTRAINT listed_items_one_at_each_place_of_an_event UNIQUE (event_id, position) DEFERRABLE INITIALLY DEFERRED');
    }
};
