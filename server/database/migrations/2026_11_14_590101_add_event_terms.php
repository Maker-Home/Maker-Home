<?php

/*
 * An event's terms for registering and canceling (docs/design.md EVT-3, EVT-7; proposal N3 of the plan):
 * the hours before its first meeting until which a person cancels for a full refund, the share of what was
 * paid given back after that, in whole percent, and the moment registration closes, where it closes before
 * the event starts.
 *
 * A new event is given the two settings' terms when it is made, so a later change to a setting changes no
 * event already posted. An event made before this change has none stored, and is read with the settings'
 * terms, as it was before. A moment of closing is a fact the admin chose; none means registration closes
 * when the first meeting starts, which is worked out when asked.
 *
 * Like every column of a record table, none has a default (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the three columns and what holds them in their bounds.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->integer('cancel_hours_before')->nullable();
            $table->integer('refund_percent_after')->nullable();
            $table->timestampTz('registration_closes_at', 6)->nullable();
        });
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_cancel_hours_before CHECK (cancel_hours_before >= 0)');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_refund_percent_after CHECK (refund_percent_after BETWEEN 0 AND 100)');
    }
};
