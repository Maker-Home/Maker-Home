<?php

/*
 * Proofs for a lower price and the discount for their holders (docs/design.md MEM-23, PAY-17).
 *
 * `proof_types`, a record: the types of proof the organization names, such as a student ID, each with a
 * name unique in any case, retired and never deleted. No row is made by default (OPS-9).
 *
 * `proofs`, a record: that a person showed a proof of a type, until the day it runs out, who recorded it,
 * an admin or an integration key, never both, and, once ended early, who ended it and why. Nothing of the
 * document is kept. A proof changes only by its end and a merge.
 *
 * `discount_codes` gains the proof type a code is limited to the holders of, and whether it applies by
 * itself, with no code typed: only with a proof type, and never with a number of uses, since nothing is
 * typed and nothing is claimed.
 *
 * `purchase_lines` gains the person a line is for where that is not the buyer, so a line priced again is
 * judged by its own holder, and whether a discount may come off it: a line that is already the difference
 * of a discounted price takes none again.
 *
 * `proof_expiry_announcements`, a working table: which proof was told as running out, so the daily job
 * tells each once.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and add the columns.
     */
    public function up(): void
    {
        Schema::create('proof_types', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);
        });
        DB::statement('CREATE UNIQUE INDEX proof_types_name_unique ON proof_types (lower(name))');

        Schema::create('proofs', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('proof_type_id')->constrained('proof_types');
            $table->date('runs_out_on');
            $table->foreignId('recorded_by_person_id')->nullable()->constrained('people');
            $table->foreignId('recorded_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampTz('recorded_at', 6);
            $table->timestampTz('ended_at', 6)->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('end_reason')->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index('proof_type_id');
            $table->index('runs_out_on');
            $table->index('recorded_by_person_id');
            $table->index('ended_by_person_id');
            $table->index('recorded_by_integration_key_id');
            $table->index('ended_by_integration_key_id');
        });
        DB::statement('ALTER TABLE proofs ADD CONSTRAINT proofs_one_recorded_by CHECK ((recorded_by_person_id IS NULL) <> (recorded_by_integration_key_id IS NULL))');
        DB::statement('ALTER TABLE proofs ADD CONSTRAINT proofs_end_together CHECK ((ended_at IS NULL AND ended_by_person_id IS NULL AND ended_by_integration_key_id IS NULL AND end_reason IS NULL) OR (ended_at IS NOT NULL AND end_reason IS NOT NULL AND (ended_by_person_id IS NULL) <> (ended_by_integration_key_id IS NULL)))');

        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->foreignId('proof_type_id')->nullable()->constrained('proof_types');
            $table->boolean('applies_by_itself')->default(false);
            $table->index('proof_type_id');
        });
        // The rows there are filled as the column is added, and a record's default is its model's from then on.
        DB::statement('ALTER TABLE discount_codes ALTER COLUMN applies_by_itself DROP DEFAULT');
        DB::statement('ALTER TABLE discount_codes ADD CONSTRAINT discount_codes_applies_by_itself CHECK (NOT applies_by_itself OR (proof_type_id IS NOT NULL AND uses_allowed IS NULL AND uses_per_person IS NULL))');

        Schema::table('purchase_lines', function (Blueprint $table): void {
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->boolean('discountable')->default(true);
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE purchase_lines ALTER COLUMN discountable DROP DEFAULT');

        Schema::create('proof_expiry_announcements', function (Blueprint $table): void {
            $table->id();
            $table->text('proof_id')->unique();
            $table->timestampTz('announced_at', 6);
        });
    }
};
