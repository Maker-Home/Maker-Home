<?php

/*
 * A document has one read and one list for every caller, and one shape for its read, a row of its list and every
 * write to it (docs/design.md CNT-1, CNT-2, API-25). The answers of making a document and of publishing a version
 * of one change shape, so their kept answers are removed, and Laravel's cache is emptied. No table or column
 * changes, and no audit entry is altered.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose answers were kept for a repeat. */
    private const array KEPT_ANSWERS = ['createDocument', 'publishDocumentVersion'];

    /**
     * Remove the kept answers of the two operations whose answer changed, and empty the cache.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');
    }
};
