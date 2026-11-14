<?php

/*
 * Each billing day names the membership whose paid term began it, or whose day it restates (docs/design.md
 * PAY-29, PAY-33, PAY-44, MEM-14). The day alone cannot say whether a membership's day was begun already,
 * so a second call for the same term wrote a second day; whether a membership handed over or moved to
 * another account brings its day with it; or which of two merged people's days stands. The membership is a
 * new fact that nothing else records. A row written before the column names none.
 *
 * An account's day is its newest row, the one with the highest key, whatever day it is counted from: a
 * member who comes back before a day handed over from the import source has a newer row counted from an
 * earlier day. Where the table's first migration says the row counted from the latest day, this is the
 * rule that holds.
 *
 * The reference acts on nothing, as every record table's does (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its index.
     */
    public function up(): void
    {
        Schema::table('billing_days', function (Blueprint $table): void {
            $table->foreignId('membership_id')->nullable()->constrained('memberships');
            $table->index('membership_id');
        });
    }
};
