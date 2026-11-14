<?php

/*
 * The billing day of each account (docs/design.md PAY-33, PAY-29, D78, R186, R245): the day it is counted
 * from, the anniversary of the day the member signed up. An account is a household, where its membership
 * covers one, or the person who pays: each row names exactly one of the two. A household's day belongs to
 * the household, so a change of payer moves no row. Rows are only added, the first at the account's first
 * paid membership term here and a new one when a member comes back after an end; the account's day is
 * its row counted from the latest day. No row is kept for a membership the import source bills, whose
 * day is read from the mirror.
 *
 * Like every record table it has no default but its key and public id, and its references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of billing days.
     */
    public function up(): void
    {
        Schema::create('billing_days', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->foreignId('household_id')->nullable()->constrained('households');
            $table->date('counted_from');
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('household_id');
        });
        DB::statement('ALTER TABLE billing_days ADD CONSTRAINT billing_days_one_account CHECK ((person_id IS NULL) <> (household_id IS NULL))');
    }
};
