<?php

/*
 * The answer of making a mailing list (docs/design.md MSG-3) names the record its set is chosen with,
 * `peopleSet.record`, in place of the record's id alone, so the answers kept for a repeat of it, which
 * hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createMailingList'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
