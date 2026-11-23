<?php

/*
 * A certification's answer no longer says whether it requires an ID check, `requiresIdCheck` (docs/design.md
 * CERT-15), so the answers kept for a repeat of making a certification and of setting what it carries, which
 * hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createCertification', 'setCertificationPermissions'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
