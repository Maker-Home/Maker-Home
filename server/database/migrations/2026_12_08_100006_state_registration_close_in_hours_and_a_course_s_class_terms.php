<?php

/*
 * An event's registration closes a number of hours before its first meeting starts, so a meeting moved moves
 * the close with it (docs/design.md EVT-3, EVT-7): the hours are kept, null for the setting, and the moment
 * is worked out each time. A course keeps the terms its classes start with, each null for the setting, which
 * a new class copies as its own (EVT-1).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Change the columns, each held in its bounds.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('registration_closes_at');
        });
        Schema::table('events', function (Blueprint $table): void {
            $table->integer('registration_closes_hours_before')->nullable();
        });
        Schema::table('courses', function (Blueprint $table): void {
            $table->integer('cancel_hours_before')->nullable();
            $table->integer('refund_percent_after')->nullable();
            $table->integer('registration_closes_hours_before')->nullable();
        });
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_registration_closes_hours_before_range CHECK (registration_closes_hours_before BETWEEN 0 AND 8760)');
        DB::statement('ALTER TABLE courses ADD CONSTRAINT courses_cancel_hours_before_range CHECK (cancel_hours_before BETWEEN 0 AND 8760)');
        DB::statement('ALTER TABLE courses ADD CONSTRAINT courses_refund_percent_after_range CHECK (refund_percent_after BETWEEN 0 AND 100)');
        DB::statement('ALTER TABLE courses ADD CONSTRAINT courses_registration_closes_hours_before_range CHECK (registration_closes_hours_before BETWEEN 0 AND 8760)');
    }
};
