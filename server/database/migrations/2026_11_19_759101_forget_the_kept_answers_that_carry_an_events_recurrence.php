<?php

/*
 * What an admin reads of an event carries its run's recurrence (docs/design.md EVT-15), so the answers kept
 * for a repeat of the writes that answer an event, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createEvent', 'publishEvent', 'cancelEvent', 'repeatEvent', 'scheduleClass', 'submitEventAttendance', 'createEventWalkInCode'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
