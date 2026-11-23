<?php

/*
 * An area's answer and a tool's name the certifications attached to them `certifications`, and an area's
 * answers its own list of requirements as `requirements` (docs/design.md CERT-2, ACC-30), so the answers kept
 * for a repeat of making an area and of making a tool, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createArea', 'createTool'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
