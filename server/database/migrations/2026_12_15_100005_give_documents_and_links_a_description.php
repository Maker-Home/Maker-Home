<?php

/*
 * A short description on a document and on each link of a program and of a session (docs/design.md CNT-7,
 * EVT-11): one line saying what it is, empty for none. A document's belongs to the document and to no version. The
 * rows on file take an empty one from the column's default, which then goes, since a record table has no default
 * but its key and public id: the models write it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the description to documents and to both tables of links.
     */
    public function up(): void
    {
        foreach (['documents', 'program_links', 'session_links'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN description text NOT NULL DEFAULT ''");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN description DROP DEFAULT");
        }
    }
};
