<?php

/*
 * An admin assigns a membership in one of two ways: sponsored, which is without charge, or to be paid by
 * the person (docs/design.md MEM-11, D309). Scholarship and volunteer are no types of membership, so a
 * membership no longer stores a type: a sponsored one is a row that holds its reason and who assigned it,
 * and one to be paid holds neither, as one joined online does.
 *
 * In order, all in the one transaction of the upgrade:
 *
 * 1. It drops the check that listed the three types and the check that held the type, the reason and the
 *    assigner together.
 * 2. It drops the column of the type. Every row that held one keeps its reason and its assigner, so every
 *    membership assigned before, of any of the three types, is a sponsored one now, with its spans, its
 *    end and its reason as they were.
 * 3. It adds the check again over the two columns that stay: a reason and an assigner are held together.
 * 4. It empties the kept answers of idempotent calls and Laravel's cache, which hold the old shape of a
 *    membership's answer.
 *
 * These are the migration's own statements and write no audit entry: the audit trail keeps every entry as
 * it was written, the type among them.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Drop the type and its checks, hold the reason and the assigner together, and empty what holds the old shape.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_assignment_type_known');
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_assignment_whole');
        DB::statement('ALTER TABLE memberships DROP COLUMN assignment_type');
        DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_assignment_whole CHECK ((assignment_reason IS NULL) = (assigned_by_person_id IS NULL))');

        DB::statement('DELETE FROM idempotency_keys');
        DB::statement('DELETE FROM cache');
    }
};
