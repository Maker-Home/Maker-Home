<?php

/*
 * The files each version of a page lists (docs/design.md CNT-4): putting, replacing or removing a page's
 * file is a change to the page, so it writes a version of the page with who made it, and every version
 * lists the files the page held when it was made.
 *
 * Each row of `page_version_files` is one file one version held: the public id of the page file it was,
 * the name it was put at, its type and its size, and the public id of the stored file that held its bytes
 * then. Neither id is a reference that acts, since the page file and the stored file are removed when the
 * file is taken off or replaced while the version stays for good: so the bytes of a file since replaced or
 * removed are not kept, and a version says so by comparing the stored file it names with the page as it
 * stands. A row is never changed and never removed, as its version is not.
 *
 * Like every record table, it has no default but its key and public id, and its reference acts on nothing
 * (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('page_version_files', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('page_version_id')->constrained('page_versions');
            $table->text('page_file');
            $table->text('name');
            $table->text('file_type');
            $table->bigInteger('size_bytes');
            $table->text('stored_file');
            $table->timestampsTz(6);

            $table->unique(['page_version_id', 'page_file']);
            $table->unique(['page_version_id', 'name']);
        });
        DB::statement('ALTER TABLE page_version_files ADD CONSTRAINT page_version_files_size_in_bounds CHECK (size_bytes >= 0)');
    }
};
