<?php

/*
 * A pause of public checkout has two causes: an admin, or the declines of every public form together
 * (docs/design.md SEC-12). A pause of any other cause is deleted.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Hold a pause's cause to the two.
     */
    public function up(): void
    {
        DB::statement("DELETE FROM checkout_pauses WHERE cause NOT IN ('byHand', 'declines')");
        DB::statement('ALTER TABLE checkout_pauses DROP CONSTRAINT checkout_pauses_cause');
        DB::statement("ALTER TABLE checkout_pauses ADD CONSTRAINT checkout_pauses_cause CHECK (cause IN ('byHand', 'declines'))");
    }
};
