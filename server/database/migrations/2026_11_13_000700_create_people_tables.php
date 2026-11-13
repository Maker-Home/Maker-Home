<?php

/*
 * The people records (docs/design.md MEM-1, MEM-2, MEM-10, MEM-13, MEM-20, MEM-21, AGE-1, AGE-8):
 * people, the ways to reach each one, households and who is in them, guardians, suspensions, the
 * record that a photo ID was seen before a sign-in address was changed for someone, and each change of
 * a sign-in address with the address it replaced. Every table is a
 * record, audited, with a public id; no column has a default and no foreign key acts by itself (R51).
 *
 * No age, band, standing or "is suspended" is stored: each is derived when asked (AGE-1, MEM-10).
 * The rules of one sign-in address per person, unique across people ignoring case (D124, MEM-20), one
 * household per person, one point of each kind that messages go to, and one change for each ID check,
 * are held by indexes, so no writer can break them however it is written.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and the indexes that hold their rules.
     */
    public function up(): void
    {
        Schema::create('people', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->date('date_of_birth')->nullable();
            $table->text('postal_line_1')->nullable();
            $table->text('postal_line_2')->nullable();
            $table->text('postal_line_3')->nullable();
            $table->text('postal_city')->nullable();
            $table->text('postal_region')->nullable();
            $table->text('postal_code')->nullable();
            $table->text('postal_country')->nullable();
            $table->text('emergency_contact_name')->nullable();
            $table->text('emergency_contact_phone')->nullable();
            $table->text('emergency_contact_relationship')->nullable();
            $table->foreignId('merged_into_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->index('date_of_birth');
        });

        Schema::create('contact_points', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('kind');
            $table->text('value');
            $table->boolean('for_messages');
            $table->boolean('for_sign_in');
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->text('not_working_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
        });
        DB::statement("ALTER TABLE contact_points ADD CONSTRAINT contact_points_kind_known CHECK (kind IN ('email', 'phone'))");
        DB::statement("ALTER TABLE contact_points ADD CONSTRAINT contact_points_sign_in_is_email CHECK (NOT for_sign_in OR kind = 'email')");
        DB::statement("ALTER TABLE contact_points ADD CONSTRAINT contact_points_reason_known CHECK (not_working_reason IS NULL OR not_working_reason IN ('bounced', 'complained'))");
        DB::statement('CREATE UNIQUE INDEX contact_points_sign_in_address_unique ON contact_points (lower(value)) WHERE for_sign_in');
        DB::statement('CREATE UNIQUE INDEX contact_points_one_sign_in_per_person ON contact_points (person_id) WHERE for_sign_in');
        DB::statement('CREATE UNIQUE INDEX contact_points_one_for_messages_per_kind ON contact_points (person_id, kind) WHERE for_messages');
        DB::statement('CREATE INDEX contact_points_value_lower ON contact_points (kind, lower(value))');

        Schema::create('households', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payer_person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->index('payer_person_id');
        });

        Schema::create('household_members', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('household_id')->constrained('households');
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->timestampsTz(6);

            $table->index('household_id');
        });

        Schema::create('guardianships', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('guardian_person_id')->constrained('people');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->unique(['guardian_person_id', 'person_id']);
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE guardianships ADD CONSTRAINT guardianships_not_own CHECK (guardian_person_id <> person_id)');

        Schema::create('suspensions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('reason');
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6)->nullable();
            $table->foreignId('suspended_by_person_id')->constrained('people');
            $table->foreignId('lifted_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->index('person_id');
        });

        Schema::create('sign_in_address_checks', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('id_kind_seen');
            $table->foreignId('seen_by_person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->index('person_id');
        });

        Schema::create('sign_in_address_changes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('previous_address')->nullable();
            $table->text('address');
            $table->foreignId('sign_in_address_check_id')->nullable()->unique()->constrained('sign_in_address_checks');
            $table->timestampsTz(6);

            $table->index('person_id');
        });
    }
};
