<?php

/*
 * An item of a queue answers what the import source should show of a membership out of step with it,
 * `sourceRoll` (docs/design.md MIG-42, QUE-2), so the answers kept for a repeat of adding a note to a
 * queue's item, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['addQueueItemNote'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
