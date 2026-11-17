<?php

/*
 * The certifications (docs/design.md CERT-1, CERT-4, CERT-6, CERT-7, CERT-9, CERT-13): what a person has
 * completed and is still current in. Three record tables.
 *
 * `certifications` is a certification as an admin defines it: its name and description; the area it is
 * managed from, or none, which decides whose steward keeps it and nothing of what it opens; how many days
 * a period lasts, or null for one that never expires, and the day from which a change of that figure
 * counts; how many days before a period ends renewal opens and how many after it ends it can still be
 * renewed; which of the three ways renew it; the course that grants it and the one that refreshes it;
 * whether it may be granted by hand; and, once deleted, when that was. A deleted certification is kept,
 * since its holdings name it.
 *
 * `certification_holdings` is the single record that one person holds one certification: at most one not
 * revoked for a person and a certification, which a partial unique index holds. A revocation is recorded
 * on it, with who revoked it and why, and a later grant starts a new holding.
 *
 * `certification_grants` are the grants under a holding, only ever added to: how each was made, who
 * granted it, the class it came from, its note, when it was made and the first day of the period it
 * gives. Where a holding stands is worked out from its last grant and the certification's figures, and
 * no column holds it (P6).
 *
 * Like every record table, none has a default but its key and public id, and no reference acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('certifications', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->text('description');
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->integer('validity_days')->nullable();
            $table->date('validity_applies_from')->nullable();
            $table->integer('renewal_opens_days');
            $table->integer('renewable_days_after_expiry');
            $table->boolean('renews_by_refresher_course');
            $table->boolean('renews_by_course');
            $table->boolean('renews_by_grant');
            $table->foreignId('course_id')->nullable()->constrained('courses');
            $table->foreignId('refresher_course_id')->nullable()->constrained('courses');
            $table->boolean('granted_by_hand');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['area_id']);
            $table->index(['course_id']);
            $table->index(['refresher_course_id']);
        });
        DB::statement('ALTER TABLE certifications ADD CONSTRAINT certifications_name_length CHECK (char_length(name) BETWEEN 1 AND 100)');
        DB::statement('ALTER TABLE certifications ADD CONSTRAINT certifications_description_length CHECK (char_length(description) <= 2000)');
        DB::statement('ALTER TABLE certifications ADD CONSTRAINT certifications_validity_days_range CHECK (validity_days IS NULL OR validity_days BETWEEN 1 AND 36500)');
        DB::statement('ALTER TABLE certifications ADD CONSTRAINT certifications_renewal_opens_days_range CHECK (renewal_opens_days BETWEEN 0 AND 36500)');
        DB::statement('ALTER TABLE certifications ADD CONSTRAINT certifications_renewable_days_after_expiry_range CHECK (renewable_days_after_expiry BETWEEN 0 AND 36500)');

        Schema::create('certification_holdings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('certification_id')->constrained('certifications');
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->foreignId('revoked_by_person_id')->nullable()->constrained('people');
            $table->text('revocation_reason')->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index(['certification_id', 'id']);
            $table->index(['revoked_by_person_id']);
        });
        DB::statement('CREATE UNIQUE INDEX certification_holdings_one_not_revoked ON certification_holdings (person_id, certification_id) WHERE revoked_at IS NULL');
        DB::statement('ALTER TABLE certification_holdings ADD CONSTRAINT certification_holdings_revocation_whole CHECK ((revoked_at IS NULL) = (revocation_reason IS NULL) AND (revoked_at IS NOT NULL OR revoked_by_person_id IS NULL))');
        DB::statement('ALTER TABLE certification_holdings ADD CONSTRAINT certification_holdings_reason_length CHECK (revocation_reason IS NULL OR char_length(revocation_reason) BETWEEN 1 AND 500)');

        Schema::create('certification_grants', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('certification_holding_id')->constrained('certification_holdings');
            $table->text('method');
            $table->foreignId('granted_by_person_id')->nullable()->constrained('people');
            $table->foreignId('event_id')->nullable()->constrained('events');
            $table->text('note')->nullable();
            $table->timestampTz('granted_at', 6);
            $table->date('period_starts_on');
            $table->timestampsTz(6);

            $table->index(['certification_holding_id', 'id']);
            $table->index(['granted_by_person_id']);
            $table->index(['event_id']);
        });
        DB::statement("ALTER TABLE certification_grants ADD CONSTRAINT certification_grants_method CHECK (method IN ('class', 'hand', 'import'))");
        DB::statement('ALTER TABLE certification_grants ADD CONSTRAINT certification_grants_note_length CHECK (note IS NULL OR char_length(note) BETWEEN 1 AND 500)');
    }
};
