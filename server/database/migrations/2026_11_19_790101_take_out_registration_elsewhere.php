<?php

/*
 * An event's registration is `here` or `none` (docs/design.md EVT-28): an event stored as `elsewhere` becomes
 * one nobody registers for, and the check of the column takes the two values alone.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Set each event stored as `elsewhere` to `none`, then let the check take `here` and `none` alone.
     */
    public function up(): void
    {
        DB::statement("UPDATE events SET registration = 'none' WHERE registration = 'elsewhere'");
        DB::statement('ALTER TABLE events DROP CONSTRAINT IF EXISTS events_registration_known');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_registration_known CHECK (registration IN ('here', 'none'))");
    }
};
