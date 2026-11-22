<?php

/*
 * An event's and a course's access answers the doors it keeps unlocked, `unlockAreas` (docs/design.md
 * EVT-39), so the answers kept for a repeat of each operation that answers a course or an event with its
 * access, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createCourse', 'scheduleClass', 'createEvent', 'cancelEvent', 'publishEvent', 'repeatEvent', 'submitEventAttendance', 'createEventWalkInCode'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
