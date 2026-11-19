<?php

/*
 * A line of what an instructor earned answers the payment it is on, `payment` (docs/design.md INS-6), and an
 * item of a queue answers what a line of instructor pay is, `instructorEarning` (QUE-2), so the answers kept
 * for a repeat of setting an instructor's figure and of adding a note to a queue's item, which hold the
 * shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['correctInstructorEarning', 'addQueueItemNote'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
