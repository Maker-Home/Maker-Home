<?php

/*
 * A blast's shared place keeps its name (docs/design.md MSG-12): the name its message transport listed for
 * it when the place was written to the blast, a fact of what was sent that never follows a later rename.
 * Null where the transport did not list the place then.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the name.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE blast_shared_places ADD COLUMN name text');
    }
};
