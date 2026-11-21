<?php

/*
 * Each document still to sign names its title, `calendarToSign.title`; a registration answers what is still to sign,
 * `toSign`; an event answers whether its first meeting has started, `started`; and what an event is to the caller
 * answers whether they may message the people registered, `yours.mayMessage` (docs/design.md AGR-5, CNT-7, EVT-11).
 * So the answers kept for a repeat of each operation whose answer holds one of those, which hold the shape of
 * before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'cancelEvent', 'cancelEventRegistration', 'createEvent', 'createEventWalkInCode', 'publishEvent', 'registerForEvent',
        'registerPersonForEvent', 'reissueRegistrationPass', 'repeatEvent', 'scheduleClass', 'submitEventAttendance',
    ];

    /**
     * Forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
