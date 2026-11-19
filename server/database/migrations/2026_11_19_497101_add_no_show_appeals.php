<?php

/*
 * The appeals of no-shows (docs/design.md EVT-22). An appeal, `no_show_appeals`, a record, names the
 * registration that is the no-show, one appeal for a registration by the database, and the person's
 * words; and, for one an admin declined, when, by whom and why, the three set together. Whether an appeal
 * waits, was granted or was withdrawn is worked out from the no-show and its block, and never stored. No
 * column has a default and no foreign key acts (R51). Nobody has appealed before this.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of appeals.
     */
    public function up(): void
    {
        Schema::create('no_show_appeals', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_registration_id')->unique()->constrained('event_registrations');
            $table->text('reason');
            $table->timestampTz('declined_at', 6)->nullable();
            $table->foreignId('declined_by_person_id')->nullable()->constrained('people');
            $table->text('decline_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('declined_by_person_id');
        });
        DB::statement("ALTER TABLE no_show_appeals ADD CONSTRAINT no_show_appeals_reason_given CHECK (reason <> '')");
        DB::statement('ALTER TABLE no_show_appeals ADD CONSTRAINT no_show_appeals_declined_whole CHECK ((declined_at IS NULL) = (declined_by_person_id IS NULL) AND (declined_at IS NULL) = (decline_reason IS NULL))');
    }
};
