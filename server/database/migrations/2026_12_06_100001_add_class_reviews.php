<?php

/*
 * Class reviews (docs/design.md EVT-47).
 *
 * courses.class_reviews_asked says whether the course's classes ask their attendees for a review. It is
 * false for every course that exists.
 *
 * A review, `class_reviews`, a record, is one person's answers about one class: its registration, one review
 * for a registration by the database, with the class and its course; when it was answered; and whether the
 * person lets the organization quote their words, with when they last answered that. When it was asked is
 * its created_at. Its person is its registration's, and whether it is open, answered or closed is worked out
 * and never stored.
 *
 * A review's questions, `class_review_questions`, a record, are kept as they were asked, one row each in
 * their order, so a change of the setting changes no review on file: the question's key, its words, its
 * type, and the one answer its type takes, null until answered and where it was left out. No column has a
 * default and no foreign key acts (R51). Nobody has been asked for a review before this.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the course's field and the two tables.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE courses ADD COLUMN class_reviews_asked boolean NOT NULL DEFAULT false');
        // The default fills the rows that exist and is dropped: every new row states it.
        DB::statement('ALTER TABLE courses ALTER COLUMN class_reviews_asked DROP DEFAULT');

        Schema::create('class_reviews', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_registration_id')->unique()->constrained('event_registrations');
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('course_id')->constrained('courses');
            $table->timestampTz('answered_at', 6)->nullable();
            $table->boolean('quotable')->nullable();
            $table->timestampTz('quote_answered_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['event_id', 'created_at', 'id']);
            $table->index(['course_id', 'created_at', 'id']);
            $table->index(['created_at', 'id']);
            $table->index(['answered_at', 'created_at', 'id']);
        });
        DB::statement('ALTER TABLE class_reviews ADD CONSTRAINT class_reviews_quote_answered_whole CHECK ((quotable IS NULL) = (quote_answered_at IS NULL))');
        DB::statement('ALTER TABLE class_reviews ADD CONSTRAINT class_reviews_quote_with_answer CHECK (quotable IS NULL OR answered_at IS NOT NULL)');

        Schema::create('class_review_questions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('class_review_id')->constrained('class_reviews');
            $table->smallInteger('position');
            $table->text('key');
            $table->text('text');
            $table->text('type');
            $table->smallInteger('rating')->nullable();
            $table->boolean('yes')->nullable();
            $table->text('words')->nullable();
            $table->timestampsTz(6);

            $table->unique(['class_review_id', 'position']);
            $table->unique(['class_review_id', 'key']);
        });
        DB::statement("ALTER TABLE class_review_questions ADD CONSTRAINT class_review_questions_type_known CHECK (type IN ('scale', 'yesNo', 'text'))");
        DB::statement("ALTER TABLE class_review_questions ADD CONSTRAINT class_review_questions_one_answer CHECK ((rating IS NULL OR (type = 'scale' AND rating BETWEEN 1 AND 5)) AND (yes IS NULL OR type = 'yesNo') AND (words IS NULL OR (type = 'text' AND words <> '')))");
    }
};
