<?php

/*
 * A recurring item's answer (docs/design.md SVC-4, SVC-11) says whether it may be renewed, `renewable`,
 * and what renewing it would charge the caller, `yours.renewal`, so the answers kept for a repeat of the
 * operations that answer one inside their own, which hold the shape of before, are forgotten: taking an
 * item, assigning one, and confirming a unit empty.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['takeItem', 'assignItem', 'confirmUnitEmpty'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
