<?php

/*
 * Guests (docs/design.md R569, EVT-6): an event says how many guests one registration may bring
 * (`events.guest_limit`), and a registration says how many it brings (`event_registrations.guest_count`).
 * A guest takes a seat and is counted, is not named and has no record. Both are 0 to 8, and every row
 * there is given 0. No column keeps a default.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add and fill the number of guests an event takes and a registration brings.
     */
    public function up(): void
    {
        foreach (['events' => 'guest_limit', 'event_registrations' => 'guest_count'] as $table => $column) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN {$column} integer NOT NULL DEFAULT 0");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} DROP DEFAULT");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_range CHECK ({$column} BETWEEN 0 AND 8)");
        }
    }
};
