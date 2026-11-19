<?php

/*
 * A line of what an instructor earned answers the integration key that made it, `madeByIntegrationKeyId`,
 * and the key that approved it, `approvedByIntegrationKeyId` (docs/design.md INS-5, API-22), so the answers
 * kept for a repeat of the idempotent operations that carry a line, which hold the shape of before, are
 * forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['correctInstructorEarning', 'recordInstructorPayment', 'voidInstructorPayment'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
