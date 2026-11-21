<?php

/*
 * The free months given to a membership (docs/design.md PAY-73): one row for each act of giving, with how
 * many months, why, in words written for the member, and who gave them, a person or an integration key, or
 * neither where the system gave them. A giving the system made for a record elsewhere names that record,
 * once. A grant taken back keeps its row and says when and by whom. How many months are left is never
 * stored (P6): it is worked out at each read from these rows and the membership's term lines that used
 * one. A record, audited, with a public id; no column has a default and no foreign key acts by itself (R51).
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
        Schema::create('free_month_grants', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->integer('months');
            $table->text('reason');
            $table->foreignId('given_by_person_id')->nullable()->constrained('people');
            $table->foreignId('given_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('source_record')->nullable()->unique();
            $table->timestampTz('taken_back_at', 6)->nullable();
            $table->foreignId('taken_back_by_person_id')->nullable()->constrained('people');
            $table->foreignId('taken_back_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampsTz(6);

            $table->index(['membership_id', 'id']);
            $table->index('given_by_person_id');
            $table->index('given_by_integration_key_id');
            $table->index('taken_back_by_person_id');
            $table->index('taken_back_by_integration_key_id');
        });
        DB::statement('ALTER TABLE free_month_grants ADD CONSTRAINT free_month_grants_months_in_range CHECK (months BETWEEN 1 AND 12)');
        DB::statement('ALTER TABLE free_month_grants ADD CONSTRAINT free_month_grants_reason_length CHECK (char_length(reason) BETWEEN 1 AND 500)');
        DB::statement('ALTER TABLE free_month_grants ADD CONSTRAINT free_month_grants_one_given_by CHECK (given_by_person_id IS NULL OR given_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE free_month_grants ADD CONSTRAINT free_month_grants_taken_back_by_when CHECK (taken_back_at IS NOT NULL OR (taken_back_by_person_id IS NULL AND taken_back_by_integration_key_id IS NULL))');
    }
};
