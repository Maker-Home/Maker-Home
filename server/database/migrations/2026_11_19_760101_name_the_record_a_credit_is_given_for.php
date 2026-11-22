<?php

/*
 * The record a credit is given for (docs/design.md REF-2, REF-4): the system gives a credit once for a record
 * elsewhere, such as a referral, and names that record on the credit, so a repeat finds the credit given and
 * gives nothing more. Null for every other credit. Unique, so the database holds "once" where code does not.
 * The ledger's refusing trigger already refuses a change of every column of a credit but its payer, so the
 * column is written once, when the credit is.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its index of one credit for a record.
     */
    public function up(): void
    {
        Schema::table('credits', function (Blueprint $table): void {
            $table->text('source_record')->nullable();
            $table->unique('source_record', 'credits_source_record_once');
        });
    }
};
