<?php

/*
 * A plan's answer gains the areas it grants and its hours, and an area's its hours and the hours of the areas
 * above it (docs/design.md MEM-3, ACC-16), so the answers kept for a repeat of making a plan and of making an
 * area, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createPlan', 'createArea'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
