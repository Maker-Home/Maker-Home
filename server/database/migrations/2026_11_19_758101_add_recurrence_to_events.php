<?php

/*
 * An event recurs by a rule of the calendar standard (docs/design.md EVT-15): the run's first event keeps its
 * recurrence, `recurrence`, as the standard's own text, a DTSTART line and an RRULE line joined by CRLF. Only
 * a run's first event holds one.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column and its check.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE events ADD COLUMN recurrence text NULL');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_recurrence_on_first CHECK (recurrence IS NULL OR first_of_run_event_id IS NULL)');
    }
};
