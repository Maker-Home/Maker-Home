<?php

/*
 * A class's picture is its course's (docs/design.md EVT-1, EVT-38, SEC-17): `course_pictures`, the record a
 * course's one picture belongs to in the stored files, with the width and height its header gave when it
 * was kept. A course has at most one; the one course to a picture is checked at the end of the change, so a
 * picture set in place of another may stand beside it until the earlier one is removed in the same change.
 * Like every record table, none has a default but its key and public id, and its reference acts on nothing
 * (R51).
 *
 * Then the pictures kept on classes move to their courses, as the system's doing, each change through the
 * records' audit path. For each course, the picture of the class of it made last that has one becomes the
 * course's: a course picture is made with its width and height, and its stored file is given to it, so its
 * bytes stay where they are and nothing is copied. Every other class's picture is removed as a removal
 * removes one: its stored file goes, with the stored files' own job pushed to remove its bytes from the
 * storage plugin once the change commits, and then its record. A course whose classes have none gets none,
 * a general event's picture is left as it is, and a database with no pictures changes nothing. The move
 * announces nothing, so a listing made before it keeps the old picture's address until the event next
 * changes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table, and move the classes' pictures to their courses.
     */
    public function up(): void
    {
        if (! Schema::hasTable('course_pictures')) {
            Schema::create('course_pictures', function (Blueprint $table): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->foreignId('course_id')->constrained('courses');
                $table->integer('width');
                $table->integer('height');
                $table->timestampsTz(6);
            });
            DB::statement('ALTER TABLE course_pictures ADD CONSTRAINT course_pictures_size_above_nothing CHECK (width > 0 AND height > 0)');
            DB::statement('ALTER TABLE course_pictures ADD CONSTRAINT course_pictures_one_per_course UNIQUE (course_id) DEFERRABLE INITIALLY DEFERRED');
        }
    }
};
