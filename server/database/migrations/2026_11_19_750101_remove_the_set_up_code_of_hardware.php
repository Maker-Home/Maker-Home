<?php

/*
 * A piece of hardware is set up by making an integration key tied to it, as any key is made (docs/design.md
 * HW-3, HW-4), so the set-up code and who started a set-up are no longer kept: the hardware's set-up
 * columns go, with their checks and index.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Drop the set-up columns, their checks first.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE hardware DROP CONSTRAINT IF EXISTS hardware_one_set_up_by');
        DB::statement('ALTER TABLE hardware DROP CONSTRAINT IF EXISTS hardware_set_up_whole');
        DB::statement('ALTER TABLE hardware DROP CONSTRAINT IF EXISTS hardware_set_up_fingerprint_shape');
        DB::statement('DROP INDEX IF EXISTS hardware_set_up_by_integration_key_id_index');
        DB::statement('ALTER TABLE hardware DROP COLUMN IF EXISTS set_up_fingerprint, DROP COLUMN IF EXISTS set_up_expires_at, DROP COLUMN IF EXISTS set_up_by_person_id, DROP COLUMN IF EXISTS set_up_by_integration_key_id');
    }
};
