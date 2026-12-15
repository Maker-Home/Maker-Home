<?php

/*
 * How a person comes to a program's sessions, `registration`, is the program's (docs/design.md EVT-1, EVT-28):
 * here, where they register here, or none, where they just come. The programs on file take here from the
 * column's default, which then goes, since a record table has no default but its key and public id: the
 * model writes it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column, with the check of its two values.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE programs ADD COLUMN registration text NOT NULL DEFAULT 'here'");
        DB::statement('ALTER TABLE programs ALTER COLUMN registration DROP DEFAULT');
        DB::statement("ALTER TABLE programs ADD CONSTRAINT programs_registration_known CHECK (registration IN ('here', 'none'))");
    }
};
