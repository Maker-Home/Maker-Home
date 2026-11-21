<?php

/*
 * A document, a version of one and a signature request's agreement answer `pdf`, the PDF a version given as one
 * holds (docs/design.md AGR-1), so the answers kept for a repeat of the operations that answer them, which hold
 * the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'createDocument',
        'createCertificationDocument',
        'publishDocumentVersion',
        'createPerson',
        'createSignatureRequest',
        'createPersonSignatureRequest',
        'signSignatureRequestAgreement',
    ];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
