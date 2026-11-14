<?php

/*
 * A link from a source's membership record can end a fifth way (docs/design.md MIG-3, MIG-25, and the
 * ruling on who is a member): the run that ends a membership because the source has switched its record
 * off ends the links that led to it, in the same transaction, so the record matches nothing and is placed
 * afresh, as a new membership, once the source switches it on again. Until this is applied, the run ends
 * the membership and leaves its links live, and a record switched on again still finds the ended
 * membership by its end and is placed afresh.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let a link's end be that its record is in force no longer.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT import_links_end_known');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_end_known CHECK ((ended_at IS NULL) = (end_kind IS NULL) AND (end_kind IS NULL OR end_kind IN ('undone', 'leftHousehold', 'settled', 'movedPlan', 'notInForce')))");
    }
};
