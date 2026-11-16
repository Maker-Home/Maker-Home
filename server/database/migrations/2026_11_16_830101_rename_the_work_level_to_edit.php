<?php

/*
 * The middle level of a role in an area is called edit, the name widely used systems give it
 * (docs/design.md D293, D266); it was stored as work. This rewrites the level of every role that holds
 * it and the checks that list the known levels, so the code that reads the levels by their new name
 * finds them. It names the old value as a plain string and uses no class of the code.
 *
 * In order, all in the one transaction of the upgrade:
 *
 * 1. It drops the check on each area's level column, since the old check refuses the new value.
 * 2. It rewrites every stored work to edit, one statement a column, which changes nothing where no row
 *    holds it. A fresh install has no role yet when this runs: the starting roles are made once every
 *    migration has run.
 * 3. It adds each check again under its own name, listing edit in the place of work.
 * 4. It empties the kept answers of idempotent calls and Laravel's cache, which may hold the old value.
 *
 * These are the migration's own statements, as earlier changes of stored values were, and write no audit
 * entry: the audit trail keeps every entry as it was written, with the old value.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var list<string> The areas, each a column of its level. */
    private const array AREAS = ['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'];

    /**
     * Rewrite the stored level and the checks, then empty what may hold the old value.
     */
    public function up(): void
    {
        foreach (self::AREAS as $area) {
            DB::statement("ALTER TABLE roles DROP CONSTRAINT roles_{$area}_level_known");
            DB::update("UPDATE roles SET {$area}_level = 'edit' WHERE {$area}_level = 'work'");
            DB::statement("ALTER TABLE roles ADD CONSTRAINT roles_{$area}_level_known CHECK ({$area}_level IN ('none', 'view', 'edit', 'manage'))");
        }

        DB::statement('DELETE FROM idempotency_keys');
        DB::statement('DELETE FROM cache');
    }
};
