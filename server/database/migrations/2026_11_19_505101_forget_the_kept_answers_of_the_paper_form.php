<?php

/*
 * The answer of the paper form of a signature (docs/design.md AGR-7) is the list of the signatures it
 * recorded, `items`, in place of the one signature it answered before, so the answers kept for a repeat
 * of it, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['recordPaperSignature'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
