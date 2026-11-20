<?php

/*
 * What of its buyer's credit a purchase holds (docs/design.md PAY-32, PAY-41): written once, at its first
 * checkout or its completion, so the checkout is for the rest and nothing else spends that credit while the
 * purchase is open. Nothing on every purchase there is already, which held none.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column, nothing on every purchase there is already, with no default after: the one writer of a
     * purchase names it on each.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE purchases ADD COLUMN credit_applied bigint NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE purchases ALTER COLUMN credit_applied DROP DEFAULT');
        DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_credit_applied_check CHECK (credit_applied >= 0)');
    }
};
