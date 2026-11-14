<?php

/*
 * A link from a source's membership record can end a fourth way (docs/design.md MIG-2, MIG-3, R208,
 * R117): the run that ends a membership because its person moved to another plan at the source ends the
 * links of the records that led to it, in the same transaction, so later runs neither count the old
 * record as no longer given nor list it, and nothing is left that no admin could settle. Until this is
 * applied, the run ends the membership and leaves its links live, as before.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let a link's end be the move to another plan.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT import_links_end_known');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_end_known CHECK ((ended_at IS NULL) = (end_kind IS NULL) AND (end_kind IS NULL OR end_kind IN ('undone', 'leftHousehold', 'settled', 'movedPlan')))");
    }
};
