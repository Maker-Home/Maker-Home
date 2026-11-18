<?php

/*
 * How an event's waiting list works (docs/design.md EVT-31): an event may state which of two ways
 * (`events.waitlist_mode`): `everyone`, where each person waiting is told when a seat opens and whoever
 * signs up first has it, or `inTurn`, where the seat is offered to the next in line. Null follows the
 * organization's default, a setting, read when asked. A place on a waiting list records when it was told
 * of the seat open now (`event_waitlist_entries.opening_told_at`), so nobody is told twice of one opening;
 * the first of those moments among the places waiting is the moment the seat opened, which the rest of
 * the records cannot give. No column keeps a default.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the way an event's waiting list works, and the moment a place was told of a seat open now.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE events ADD COLUMN waitlist_mode text NULL');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_waitlist_mode_known CHECK (waitlist_mode IN ('everyone', 'inTurn'))");
        DB::statement('ALTER TABLE event_waitlist_entries ADD COLUMN opening_told_at timestamp(6) with time zone NULL');
    }
};
