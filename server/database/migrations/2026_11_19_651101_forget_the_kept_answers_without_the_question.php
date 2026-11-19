<?php

/*
 * A line of what an instructor earned answers its latest question, `question`, and an item of the queue of
 * instructor pay answers whether its line is questioned, `instructorEarning.questioned` (docs/design.md
 * INS-7, QUE-2), so the answers kept for a repeat of setting an instructor's figure, of recording and of
 * voiding a payment to an instructor, which carry its lines, and of adding a note to a queue's item, which
 * hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['correctInstructorEarning', 'recordInstructorPayment', 'voidInstructorPayment', 'addQueueItemNote'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
