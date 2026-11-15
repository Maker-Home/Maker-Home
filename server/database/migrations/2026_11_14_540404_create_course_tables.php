<?php

/*
 * The courses part's records (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13).
 *
 * A course (`courses`) is what every class of it shares: its name, its description as plain text, and its
 * defaults, each null where the course gives none: a member's price, a nonmember's price and a materials
 * fee, each an amount with its currency, a length of a meeting in seconds and a number of seats. Null is no
 * default and zero is free, so neither is ever written for the other. A course is retired, never deleted,
 * since an event made from it names it. What it requires, what it grants, who may teach it, its chat
 * channel and its pay are kept by the parts that own them, in tables of their own that name a course.
 *
 * A course's line for an age band (`course_age_lines`) is a row of its own, named by the age the band
 * starts at, one for a band at most; a band with no row reads alone.
 *
 * Like every record table, neither has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables.
     */
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->text('description');
            $table->bigInteger('member_price_amount')->nullable();
            $table->text('member_price_currency')->nullable();
            $table->bigInteger('nonmember_price_amount')->nullable();
            $table->text('nonmember_price_currency')->nullable();
            $table->bigInteger('materials_fee_amount')->nullable();
            $table->text('materials_fee_currency')->nullable();
            $table->integer('length_seconds')->nullable();
            $table->integer('seats')->nullable();
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('name');
        });
        foreach (['member_price', 'nonmember_price', 'materials_fee'] as $price) {
            DB::statement("ALTER TABLE courses ADD CONSTRAINT courses_{$price}_not_below_nothing CHECK ({$price}_amount >= 0)");
            DB::statement("ALTER TABLE courses ADD CONSTRAINT courses_{$price}_whole CHECK (({$price}_amount IS NULL) = ({$price}_currency IS NULL))");
        }
        DB::statement('ALTER TABLE courses ADD CONSTRAINT courses_length_above_nothing CHECK (length_seconds > 0)');
        DB::statement('ALTER TABLE courses ADD CONSTRAINT courses_seats_above_nothing CHECK (seats > 0)');

        Schema::create('course_age_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->constrained('courses');
            $table->integer('from_age');
            $table->text('line');
            $table->timestampsTz(6);

            $table->unique(['course_id', 'from_age']);
        });
        DB::statement('ALTER TABLE course_age_lines ADD CONSTRAINT course_age_lines_from_age_not_below_nothing CHECK (from_age >= 0)');
        DB::statement("ALTER TABLE course_age_lines ADD CONSTRAINT course_age_lines_line_known CHECK (line IN ('alone', 'withGuardian', 'notAtAll'))");
    }
};
