<?php

/*
 * What an event asks the caller to sign is a list, `yours.toSign`, the waiver and each agreement a class's
 * course asks, on an event and on an event walk-in code, and a registrant and a check-in answer `toSign`, each
 * document still to sign with who signs it (docs/design.md CNT-7, AGR-5, AGR-6). A check-in's signature request
 * asks one document of them. So the answers kept for a repeat of each operation whose answer holds one of those,
 * which hold the shape of before, are forgotten, and Laravel's cache, which may hold an answer of before, is
 * emptied.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'cancelEvent', 'checkInRegistration', 'createEvent', 'createEventWalkInCode', 'createSignatureRequest',
        'publishEvent', 'repeatEvent', 'scheduleClass', 'submitEventAttendance',
    ];

    /**
     * Forget the kept answers of the shape of before, and empty the cache.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');
    }
};
