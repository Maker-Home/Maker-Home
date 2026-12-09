<?php

/*
 * A class suggestion's area and its thread (docs/design.md EVT-17, EVT-46). A suggestion may name the area it
 * belongs to, `class_requests.area_id`, null for none, so that the area's stewards are told of it and reach it;
 * an ask for a course names none. A suggestion that names an area has one thread of messages between the person
 * who suggested and the area's stewards, `class_request_messages`, one row for each message written: a record,
 * audited, with a public id, kept as it was written. Who wrote it is a person, or an integration key that called
 * alone, never both, and what the writer was to the suggestion when they wrote is kept as a fact. No column has a
 * default and no foreign key acts by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column, the table and their checks.
     */
    public function up(): void
    {
        Schema::table('class_requests', function (Blueprint $table): void {
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->index('area_id');
        });
        DB::statement('ALTER TABLE class_requests ADD CONSTRAINT class_requests_area_of_suggestion CHECK (area_id IS NULL OR suggested_name IS NOT NULL)');
        Schema::create('class_request_messages', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('class_request_id')->constrained('class_requests');
            $table->foreignId('written_by_person_id')->nullable()->constrained('people');
            $table->foreignId('written_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('written_as');
            $table->text('text');
            $table->timestampsTz(6);

            $table->index(['class_request_id', 'id']);
            $table->index('written_by_person_id');
        });
        DB::statement("ALTER TABLE class_request_messages ADD CONSTRAINT class_request_messages_written_as CHECK (written_as IN ('member', 'steward', 'admin'))");
        DB::statement('ALTER TABLE class_request_messages ADD CONSTRAINT class_request_messages_one_writer CHECK ((written_by_person_id IS NULL) <> (written_by_integration_key_id IS NULL))');
        DB::statement('ALTER TABLE class_request_messages ADD CONSTRAINT class_request_messages_text CHECK (char_length(text) BETWEEN 1 AND 4000)');
    }
};
