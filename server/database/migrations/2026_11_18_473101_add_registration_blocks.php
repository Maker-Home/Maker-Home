<?php

/*
 * The no-shows' records (docs/design.md EVT-21, EVT-22). A registration that is a no-show keeps when its
 * person acknowledged it and who did, and when it was excused, by whom and why: each set together, and
 * empty on every registration there already is. A block from registering, `registration_blocks`, a record,
 * names the person, the no-show that called for it, its state, pending, approved, declined or withdrawn,
 * who decided it and when, an admin's words where it was declined, and for one approved how many days it
 * runs, from when and until when, who ended it early and why, and when its end was announced. One block
 * of a person waits at a time, and a registration calls for one block that is not withdrawn, by the
 * database. No column has a default and no foreign key acts (R51). The no-shows of classes submitted
 * before this count as any other: nothing is passed over and nobody is told.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the registration's five columns and make the table of blocks.
     */
    public function up(): void
    {
        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->timestampTz('no_show_acknowledged_at', 6)->nullable();
            $table->foreignId('no_show_acknowledged_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('no_show_excused_at', 6)->nullable();
            $table->foreignId('no_show_excused_by_person_id')->nullable()->constrained('people');
            $table->text('no_show_excuse_reason')->nullable();

            $table->index('no_show_acknowledged_by_person_id');
            $table->index('no_show_excused_by_person_id');
        });
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_no_show_acknowledged_whole CHECK ((no_show_acknowledged_at IS NULL) = (no_show_acknowledged_by_person_id IS NULL))');
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_no_show_excused_whole CHECK ((no_show_excused_at IS NULL) = (no_show_excused_by_person_id IS NULL) AND (no_show_excused_at IS NULL) = (no_show_excuse_reason IS NULL))');

        Schema::create('registration_blocks', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('event_registration_id')->constrained('event_registrations');
            $table->text('state');
            $table->foreignId('decided_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('decided_at', 6)->nullable();
            $table->text('decline_reason')->nullable();
            $table->integer('days')->nullable();
            $table->timestampTz('starts_at', 6)->nullable();
            $table->timestampTz('ends_at', 6)->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->text('end_reason')->nullable();
            $table->timestampTz('end_announced_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('event_registration_id');
            $table->index('decided_by_person_id');
            $table->index('ended_by_person_id');
        });
        DB::statement("ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_state_known CHECK (state IN ('pending', 'approved', 'declined', 'withdrawn'))");
        DB::statement("ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_decided_whole CHECK ((state = 'pending') = (decided_at IS NULL) AND (decided_by_person_id IS NULL OR decided_at IS NOT NULL))");
        DB::statement("ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_decline_reason CHECK ((state = 'declined') = (decline_reason IS NOT NULL))");
        DB::statement("ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_period_whole CHECK ((state = 'approved' AND days IS NOT NULL AND starts_at IS NOT NULL AND ends_at IS NOT NULL) OR (state <> 'approved' AND days IS NULL AND starts_at IS NULL AND ends_at IS NULL))");
        DB::statement("ALTER TABLE registration_blocks ADD CONSTRAINT registration_blocks_ended_whole CHECK ((ended_by_person_id IS NULL) = (end_reason IS NULL) AND (end_reason IS NULL OR state = 'approved'))");
        DB::statement("CREATE UNIQUE INDEX registration_blocks_one_pending ON registration_blocks (person_id) WHERE state = 'pending'");
        DB::statement("CREATE UNIQUE INDEX registration_blocks_one_for_a_registration ON registration_blocks (event_registration_id) WHERE state <> 'withdrawn'");
    }
};
