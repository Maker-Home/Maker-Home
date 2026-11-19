<?php

/*
 * The answers of these operations gained a field each of them always gives (docs/design.md AGR-8,
 * MEM-22, EVT-9): a person's `under18`, with `signers` and `counts` in what a new person's record
 * includes; a signature's `counts`; a signature request's `signers`; and a check-in's
 * `waiverStillToSign`. The answers kept for a repeat of them hold the shape of before, without the
 * field, so they are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'createPerson', 'signAgreement', 'recordPaperSignature', 'createSignatureRequest',
        'createPersonSignatureRequest', 'signSignatureRequestAgreement', 'checkInRegistration',
    ];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
