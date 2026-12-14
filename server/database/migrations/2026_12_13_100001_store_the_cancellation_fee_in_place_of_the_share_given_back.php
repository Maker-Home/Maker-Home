<?php

/*
 * An event's and a course's terms state the cancellation fee after the full-refund deadline, the share of what
 * was paid that is kept, in place of the share given back (docs/design.md EVT-7): `events.refund_percent_after`
 * and `courses.refund_percent_after` become `cancellation_fee_percent`, each value stored as 100 less it and
 * null left null, with their range checks renamed. The organization's setting `eventRefundAfterDeadline`
 * becomes `eventCancellationFeePercent`, its value 100 less the old. The materials fee is kept from the
 * full-refund deadline, which every event has, so keeping it no longer asks a time for changing the pricing
 * level: the checks `courses_keeps_materials_fee_with_a_change_time` and its twin of `events` are dropped.
 *
 * An event and a course answer the field by its new name, so the answers kept for a repeat of making either are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers carry an event's or a course's terms. */
    private const array KEPT_ANSWERS = ['createCourse', 'createEvent', 'repeatEvent', 'scheduleClass'];

    /**
     * Rename the columns and the setting, and store each value as the fee.
     */
    public function up(): void
    {
        foreach (['events' => 'events_refund_percent_after', 'courses' => 'courses_refund_percent_after_range'] as $table => $check) {
            DB::statement("ALTER TABLE {$table} RENAME COLUMN refund_percent_after TO cancellation_fee_percent");
            DB::statement("UPDATE {$table} SET cancellation_fee_percent = 100 - cancellation_fee_percent WHERE cancellation_fee_percent IS NOT NULL");
            DB::statement("ALTER TABLE {$table} RENAME CONSTRAINT {$check} TO {$table}_cancellation_fee_percent_range");
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_keeps_materials_fee_with_a_change_time");
        }

        DB::statement("UPDATE settings SET name = 'eventCancellationFeePercent', value = (100 - value::integer)::text WHERE name = 'eventRefundAfterDeadline' AND value ~ '^[0-9]+$'");
        DB::statement("DELETE FROM settings WHERE name = 'eventRefundAfterDeadline'");

        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
