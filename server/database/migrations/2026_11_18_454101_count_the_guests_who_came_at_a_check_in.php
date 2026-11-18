<?php

/*
 * How many of a registration's guests came, kept on each check-in (docs/design.md EVT-9): a guest is never
 * checked in alone, and comes in on the check-in of the person who brings them. A check-in starts with
 * every guest the registration brings, and the instructor lowers it where fewer came. Every check-in there
 * already is given its registration's number. It is 0 to 8, as a registration's number is, and the column
 * keeps no default. The answer of checkInRegistration gains the field, so the answers kept for a repeat of
 * it, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operation whose kept answers hold the shape of before. */
    private const string KEPT_ANSWERS = 'checkInRegistration';

    /**
     * Add and fill how many guests came, and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE event_check_ins ADD COLUMN guests_present integer NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE event_check_ins ALTER COLUMN guests_present DROP DEFAULT');
        DB::statement('UPDATE event_check_ins SET guests_present = event_registrations.guest_count FROM event_registrations WHERE event_registrations.id = event_check_ins.event_registration_id AND event_registrations.guest_count > 0');
        DB::statement('ALTER TABLE event_check_ins ADD CONSTRAINT event_check_ins_guests_present_range CHECK (guests_present BETWEEN 0 AND 8)');
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
