<?php

/*
 * A row of the list of the move off the import source answers what a switch would lead to, `firstTerm`
 * (docs/design.md MIG-17), and an item of the queue out of step with the source answers whose records it
 * is judged by, `judgedBy` (MIG-42), so the answers kept for a repeat of switching a membership's biller
 * and of adding a note to a queue's item, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['setMembershipBiller', 'addQueueItemNote'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
