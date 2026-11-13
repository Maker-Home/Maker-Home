<?php

/*
 * A row of backup_runs may record a restore into a named empty database (docs/design.md OPS-35, R84),
 * made by mh backup restore, beside a backup and a restore test: the check on its kind takes the third
 * value. The table is a working table, so nothing else changes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Replace the check on the row's kind.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE backup_runs DROP CONSTRAINT backup_runs_kind_known');
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_kind_known CHECK (kind IN ('backup', 'restoreTest', 'restore'))");
    }
};
