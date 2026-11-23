<?php

/*
 * A certification's grant answers the requirements it was made without, `unmetRequirements` (docs/design.md
 * CERT-15), and a holding answers its last grant, so the answers kept for a repeat of granting a certification
 * and of making a person, whose answer can hold their holdings, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['grantCertification', 'createPerson'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
