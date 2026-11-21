<?php

/*
 * An event's writes answer the event as reading it gives the caller, `calendarEvent`, and a repeat the events it
 * made in that shape (docs/design.md API-25, ADM-1), so the answers kept for a repeat of making, publishing,
 * canceling and repeating an event, of scheduling a class and of submitting a class's attendance, which hold
 * the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createEvent', 'publishEvent', 'cancelEvent', 'repeatEvent', 'scheduleClass', 'submitEventAttendance'];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
