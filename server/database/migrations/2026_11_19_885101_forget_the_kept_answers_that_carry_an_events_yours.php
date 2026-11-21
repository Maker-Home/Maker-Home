<?php

/*
 * What an event is to its caller, `yours`, carries the registration they hold as its read gives it, in place of
 * the fields that told part of it (docs/design.md EVT-3, API-26), so the answers kept for a repeat of the writes
 * that answer an event in that shape, which hold the shape of before, are forgotten.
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
