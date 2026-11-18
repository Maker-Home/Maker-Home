<?php

/*
 * An instructor moves or cancels a class themselves while nobody is signed up for it (docs/design.md
 * EVT-11): the request is kept as made and approved in one moment, with nobody who decided it, and may
 * give no reason. Every other request still keeps one, by the database. The answers of a request and of
 * an event gain a field, so the answers kept for a repeat of the operations that give them, which hold the
 * shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['requestEventChange', 'approveEventChangeRequest', 'declineEventChangeRequest', 'scheduleClass', 'submitEventAttendance'];

    /**
     * Let a request made at once go without a reason, and forget the answers of the shape of before.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE event_change_requests ALTER COLUMN reason DROP NOT NULL');
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_reason CHECK (reason IS NOT NULL OR (state = 'approved' AND decided_by_person_id IS NULL))");
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
