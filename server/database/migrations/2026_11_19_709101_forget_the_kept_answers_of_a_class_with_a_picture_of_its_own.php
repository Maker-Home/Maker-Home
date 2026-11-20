<?php

/*
 * A class's picture is its course's (docs/design.md EVT-1, EVT-38), so an answer kept for a repeat of an
 * operation that answers an event whole, which may hold a class's own picture or lack its course's, is
 * forgotten: making, scheduling, repeating, publishing and canceling an event, submitting its attendance and
 * making its walk-in code.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers carry an event's picture. */
    private const array KEPT_ANSWERS = ['createEvent', 'scheduleClass', 'repeatEvent', 'publishEvent', 'cancelEvent', 'submitEventAttendance', 'createEventWalkInCode'];

    /**
     * Forget the kept answers that may carry a class's own picture.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
