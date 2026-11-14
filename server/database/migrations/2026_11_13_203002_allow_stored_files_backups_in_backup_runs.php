<?php

/*
 * A row of backup_runs may record the stored files of a backup (docs/design.md OPS-3, OPS-30, OPS-35),
 * sent with the database and the copy of the audit trail on every run, so a restore brings back the bytes
 * of the files the restored rows name: the check on what a row holds takes the third value. The table is a
 * working table, so nothing else changes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Replace the check on what a row holds.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE backup_runs DROP CONSTRAINT backup_runs_contents_known');
        DB::statement("ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_contents_known CHECK (contents IN ('database', 'auditTrail', 'storedFiles'))");
    }
};
