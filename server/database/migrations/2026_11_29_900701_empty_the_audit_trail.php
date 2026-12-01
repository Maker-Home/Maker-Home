<?php

/*
 * Nothing records a reading of a record or a pull of one (docs/design.md AUD-1, PRM-12), so the audit trail's
 * entry type and the actions of a reading are gone, and so are the exports that recorded a person shown
 * their own report run and a key's pull of a run. Those exports are deleted. The trail and the values it keeps
 * apart are emptied, so no entry names a type that is no longer one, and the chain starts again from its first
 * place on the next change. The refusing triggers stand down for the one statement and stand again after it.
 * A record of a backup or a restore test made before points into the trail that is gone, so every one is
 * deleted, and the next backup is the first. A copy of the trail made before and still kept at the
 * destination holds places the trail no longer holds, so the restore test refuses it until it is removed.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Delete the exports of reads, empty both tables of the trail, and delete every record of a backup or a
     * restore test made before.
     */
    public function up(): void
    {
        DB::table('exports')->whereIn('path', ['shown', 'keyPull'])->delete();
        DB::statement('ALTER TABLE audit_sensitive_values DISABLE TRIGGER audit_sensitive_values_never_truncated');
        DB::statement('ALTER TABLE audit_entries DISABLE TRIGGER audit_entries_never_truncated');
        DB::statement('TRUNCATE audit_sensitive_values, audit_entries RESTART IDENTITY');
        DB::statement('ALTER TABLE audit_entries ENABLE TRIGGER audit_entries_never_truncated');
        DB::statement('ALTER TABLE audit_sensitive_values ENABLE TRIGGER audit_sensitive_values_never_truncated');
        DB::table('backup_runs')->delete();
    }
};
