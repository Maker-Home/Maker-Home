<?php

/*
 * A document named in another record's answer says whether it must be signed as `mustBeSigned` (docs/design.md
 * CNT-7), so the answers kept for a repeat of the writes that answer a class with its course's documents, which
 * hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createEvent', 'repeatEvent', 'scheduleClass'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
