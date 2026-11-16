<?php

/*
 * What follows a charge's outcome is tried again until it is told (docs/design.md PAY-16, PAY-21).
 *
 * A charge keeps the moment its follow-up was told, written in the transaction that tells it. A follow-up
 * that fails after a charge succeeded is tried again by a job, which tells it only while the moment is
 * empty, and the settling job pushes that job for a charge settled long ago whose moment is still empty.
 * Every charge settled before this change was told when it was settled, so it is given that moment. A
 * partial index finds the charges whose follow-up is not told.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add and fill the moment each charge's follow-up was told, and index the charges not told.
     */
    public function up(): void
    {
        Schema::table('charges', function (Blueprint $columns): void {
            $columns->timestampTz('follow_up_told_at', 6)->nullable();
        });
        DB::statement('UPDATE charges SET follow_up_told_at = settled_at WHERE settled_at IS NOT NULL');
        DB::statement('CREATE INDEX charges_follow_up_not_told ON charges (settled_at) WHERE follow_up_told_at IS NULL AND settled_at IS NOT NULL');
    }
};
