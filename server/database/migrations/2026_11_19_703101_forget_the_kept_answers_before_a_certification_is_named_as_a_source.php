<?php

/*
 * A managed event answers which of its instructors are not certified to teach its course now,
 * `instructorsNotCertified` (docs/design.md CERT-11), and a holding of a certification the permissions it
 * carries and its last use, `carries` and `lastUsedAt` (PRM-8), so the answers kept for a repeat of making,
 * publishing, canceling and repeating an event, and of granting a certification, which hold the shape of
 * before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createEvent', 'publishEvent', 'cancelEvent', 'repeatEvent', 'grantCertification'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
