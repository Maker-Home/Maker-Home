<?php

/*
 * Violations (docs/design.md VIO-1 to VIO-12): the catalogue of violation types, and the violations recorded on
 * people. A violation keeps the points, the days it counts and whether the person is told as its type had them
 * when it was recorded, so a later change to the type changes nothing recorded. Whether a violation counts, and
 * a person's points, are worked out when asked and never stored (P6). Both are records, audited, with a public
 * id; no column has a default and no foreign key acts by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables.
     */
    public function up(): void
    {
        Schema::create('violation_types', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->text('description')->nullable();
            $table->integer('points');
            $table->integer('counts_for_days');
            $table->boolean('person_is_told');
            $table->text('usual_consequence')->nullable();
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);
        });
        // A name is unique among the types not retired, in any case.
        DB::statement('CREATE UNIQUE INDEX violation_types_name_unique ON violation_types (lower(name)) WHERE retired_at IS NULL');

        Schema::create('violations', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('violation_type_id')->constrained('violation_types');
            $table->integer('points');
            $table->integer('counts_for_days');
            $table->boolean('person_is_told');
            $table->timestampTz('occurred_at', 6);
            $table->text('happened')->nullable();
            $table->text('words_for_person')->nullable();
            $table->text('consequence')->nullable();
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->foreignId('tool_id')->nullable()->constrained('tools');
            $table->jsonb('links');
            $table->foreignId('recorded_by_person_id')->nullable()->constrained('people');
            $table->foreignId('recorded_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampTz('recorded_at', 6);
            $table->timestampTz('withdrawn_at', 6)->nullable();
            $table->foreignId('withdrawn_by_person_id')->nullable()->constrained('people');
            $table->foreignId('withdrawn_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('withdraw_reason')->nullable();
            $table->timestampTz('reviewed_at', 6)->nullable();
            $table->foreignId('reviewed_by_person_id')->nullable()->constrained('people');
            $table->foreignId('reviewed_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('review')->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index(['violation_type_id', 'id']);
            $table->index(['area_id', 'id']);
            $table->index(['tool_id', 'id']);
            $table->index('recorded_by_person_id');
            $table->index('recorded_by_integration_key_id');
            $table->index('withdrawn_by_person_id');
            $table->index('withdrawn_by_integration_key_id');
            $table->index('reviewed_by_person_id');
            $table->index('reviewed_by_integration_key_id');
            $table->index(['occurred_at', 'id']);
        });
        // At most one place; at most one of who recorded it (neither where the system did); a withdrawal and a review each whole or absent.
        DB::statement('ALTER TABLE violations ADD CONSTRAINT violations_one_place CHECK (area_id IS NULL OR tool_id IS NULL)');
        DB::statement('ALTER TABLE violations ADD CONSTRAINT violations_one_recorded_by CHECK (recorded_by_person_id IS NULL OR recorded_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE violations ADD CONSTRAINT violations_withdrawal_together CHECK ((withdrawn_at IS NULL AND withdraw_reason IS NULL AND withdrawn_by_person_id IS NULL AND withdrawn_by_integration_key_id IS NULL) OR (withdrawn_at IS NOT NULL AND withdraw_reason IS NOT NULL AND (withdrawn_by_person_id IS NULL OR withdrawn_by_integration_key_id IS NULL)))');
        DB::statement('ALTER TABLE violations ADD CONSTRAINT violations_review_together CHECK ((reviewed_at IS NULL AND review IS NULL AND reviewed_by_person_id IS NULL AND reviewed_by_integration_key_id IS NULL) OR (reviewed_at IS NOT NULL AND review IS NOT NULL AND (reviewed_by_person_id IS NULL OR reviewed_by_integration_key_id IS NULL)))');
    }
};
