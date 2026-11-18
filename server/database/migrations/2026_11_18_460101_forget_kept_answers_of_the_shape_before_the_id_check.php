<?php

/*
 * The answers kept for a repeat that hold the shape of before (docs/design.md API-4, OPS-11): a
 * certification's answer gained whether it requires an ID check (CERT-15), so the kept answers of
 * createCertification and changeCertification are forgotten; and the ID check step a roster's row
 * carries gained whether the person has an orientation photo, so those of recordRegistrationIdentityCheck
 * are forgotten too. Where none is kept, nothing is removed.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createCertification', 'changeCertification', 'recordRegistrationIdentityCheck'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
