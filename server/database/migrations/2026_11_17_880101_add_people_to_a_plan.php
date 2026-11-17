<?php

/*
 * The other people on a plan that covers more than one person (docs/design.md MEM-2, D271, D273): a place in a
 * household keeps the age band the payer added the person as, who added them, and when a link to set up their
 * sign-in was first asked for; and an adult is invited, a record in `membership_invitations`, with the names,
 * the address and the age band the payer gave, who invited them, when the invitation runs out, and when it was
 * accepted, declined or canceled and by whom it was taken. Whether it waits, was answered or ran out is worked
 * out from those moments (P6). One invitation that has not been answered or canceled is held for one address on
 * one membership by the database, so asking twice sends the one again. No column has a default and no foreign
 * key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the place's columns and make the table of invitations.
     */
    public function up(): void
    {
        Schema::table('household_members', function (Blueprint $table): void {
            $table->smallInteger('added_as_age_band')->nullable();
            $table->foreignId('added_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('link_asked_at', 6)->nullable();

            $table->index('added_by_person_id');
        });
        DB::statement('ALTER TABLE household_members ADD CONSTRAINT household_members_age_band_known CHECK (added_as_age_band IS NULL OR added_as_age_band >= 0)');

        Schema::create('membership_invitations', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->text('first_name');
            $table->text('last_name');
            $table->text('email');
            $table->smallInteger('age_band');
            $table->foreignId('invited_by_person_id')->constrained('people');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('accepted_at', 6)->nullable();
            $table->timestampTz('declined_at', 6)->nullable();
            $table->timestampTz('canceled_at', 6)->nullable();
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->index('membership_id');
            $table->index('invited_by_person_id');
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE membership_invitations ADD CONSTRAINT membership_invitations_one_answer CHECK (num_nonnulls(accepted_at, declined_at, canceled_at) <= 1)');
        DB::statement('ALTER TABLE membership_invitations ADD CONSTRAINT membership_invitations_taken_when_accepted CHECK ((accepted_at IS NULL) = (person_id IS NULL))');
        DB::statement('ALTER TABLE membership_invitations ADD CONSTRAINT membership_invitations_age_band_known CHECK (age_band >= 0)');
        DB::statement('CREATE UNIQUE INDEX membership_invitations_one_open ON membership_invitations (membership_id, lower(email)) WHERE accepted_at IS NULL AND declined_at IS NULL AND canceled_at IS NULL');
    }
};
