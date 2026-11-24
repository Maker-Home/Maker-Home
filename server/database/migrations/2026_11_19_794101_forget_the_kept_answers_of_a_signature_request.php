<?php

/*
 * A signature request answers `place`, what the place of the check-in tablet it was made at still asks the
 * person to sign (docs/design.md HW-12), so the answers kept for a repeat of making a request and of
 * signing through one, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createSignatureRequest', 'createPersonSignatureRequest', 'signSignatureRequestAgreement'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
