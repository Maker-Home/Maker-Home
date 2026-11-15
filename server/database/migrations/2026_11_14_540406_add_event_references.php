<?php

/*
 * The events part's three references to the records of the parts beside it (docs/design.md EVT-1,
 * EVT-25, EVT-29): an event's course and its room, and the category of an event's tie to one. Each was
 * made as a row key with no foreign key, since the events part was built apart from the parts that hold
 * those records. Now that they are joined, each column refers to its record.
 *
 * Like every reference of a record table, each acts on nothing on delete or on update (R51): a room, a
 * category or a course is retired and never deleted.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the three foreign keys.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->foreign('course_id')->references('id')->on('courses');
            $table->foreign('room_id')->references('id')->on('rooms');
        });
        Schema::table('event_category_links', function (Blueprint $table): void {
            $table->foreign('event_category_id')->references('id')->on('event_categories');
        });
    }
};
