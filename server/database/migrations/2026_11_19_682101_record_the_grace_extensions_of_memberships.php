<?php

/*
 * An admin's extension of the grace of one membership, with a reason (docs/design.md PAY-26, MEM-6): each
 * row says until which day grace runs, why, and who extended it, a person or an integration key, exactly
 * one of the two, since no extension is ever the system's. A row with no day and no reason clears the
 * extension before it. Rows are only added, never changed; the newest of a membership made by a day is the
 * one in force on that day. Whether a membership stands in grace is never stored (P6): standing works it
 * out from these rows at each read. A record, audited, with a public id; no column has a default and no
 * foreign key acts by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and the checks that hold its rules.
     */
    public function up(): void
    {
        if (Schema::hasTable('grace_extensions')) {
            return;
        }
        Schema::create('grace_extensions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->date('until')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('extended_by_person_id')->nullable()->constrained('people');
            $table->foreignId('extended_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampsTz(6);

            $table->index(['membership_id', 'id']);
            $table->index('extended_by_person_id');
            $table->index('extended_by_integration_key_id');
        });
        DB::statement('ALTER TABLE grace_extensions ADD CONSTRAINT grace_extensions_one_extended_by CHECK ((extended_by_person_id IS NULL) <> (extended_by_integration_key_id IS NULL))');
        DB::statement('ALTER TABLE grace_extensions ADD CONSTRAINT grace_extensions_reason_with_until CHECK ((until IS NULL) = (reason IS NULL))');
    }
};
