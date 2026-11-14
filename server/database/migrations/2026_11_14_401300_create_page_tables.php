<?php

/*
 * The pages part's records (docs/design.md CNT-1 to CNT-6).
 *
 * A page (`pages`) is its id and, once retired, the moment it was; everything an admin writes on it is in
 * its numbered versions. Each version (`page_versions`) holds the page's title, its body of plain text
 * with marks, its audience (a set of people, with the plan or role the set names, or no set for everyone)
 * and the person who made it, null where an integration key did; the newest is the page as it stands, and
 * a version is never changed. A file attached to a page (`page_files`) is a name the admin chose, unique on
 * its page, and the stored file it stands for, kept by the files part for the page; putting a file at a
 * name the page has already replaces the stored file under the same id, so a body that names the file by
 * its id still names it.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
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
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('pages', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);
        });

        Schema::create('page_versions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('page_id')->constrained('pages');
            $table->integer('number');
            $table->text('title');
            $table->text('body');
            $table->text('audience_set')->nullable();
            $table->text('audience_record')->nullable();
            $table->foreignId('made_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->unique(['page_id', 'number']);
            $table->index('made_by_person_id');
        });
        DB::statement('ALTER TABLE page_versions ADD CONSTRAINT page_versions_number_in_bounds CHECK (number >= 1)');
        DB::statement('ALTER TABLE page_versions ADD CONSTRAINT page_versions_record_has_a_set CHECK (audience_record IS NULL OR audience_set IS NOT NULL)');

        Schema::create('page_files', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('page_id')->constrained('pages');
            $table->text('name');
            $table->foreignId('stored_file_id')->constrained('stored_files');
            $table->timestampsTz(6);

            $table->unique(['page_id', 'name']);
            $table->unique('stored_file_id');
        });
    }
};
