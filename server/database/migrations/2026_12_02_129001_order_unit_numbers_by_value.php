<?php

/*
 * A unit's number orders by value where it is one (docs/design.md SVC-14, SVC-12).
 *
 * `item_units.number` is text, so a tote numbered 10 came before one numbered 2. The column takes a
 * collation of the database's own, `by_value`, an ICU collation with numeric ordering, under which runs
 * of digits compare by their value and everything else as text: 2 before 10, A-9 before A-10, and A before
 * B. It is deterministic, so equality and the unique index on the lower-cased number are as they were.
 * Every order by the column, the list's and its cursors' included, then follows without naming it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make the collation and give the column it.
     */
    public function up(): void
    {
        DB::statement("CREATE COLLATION IF NOT EXISTS by_value (provider = icu, locale = 'und-u-kn-true')");
        DB::statement('ALTER TABLE item_units ALTER COLUMN number TYPE text COLLATE by_value');
    }
};
