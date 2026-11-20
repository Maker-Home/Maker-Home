<?php

/*
 * A certification answers the permissions it carries, `levels`, `permissionsApart` and
 * `permissionsWithin` (docs/design.md PRM-3, PRM-5), so the answers kept for a repeat of making and
 * changing a certification, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createCertification', 'changeCertification'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
