<?php

/*
 * Why a membership's biller last changed (docs/design.md MIG-14, MIG-7): an admin who switches a
 * membership whose payer has saved no card, or hands one back to the import source, says why, and the
 * membership keeps it beside its biller. So `memberships` gains `biller_reason`, written with the biller
 * by the one place the biller changes, and null where no reason was given. Every row on file keeps none.
 * Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('memberships', 'biller_reason')) {
            Schema::table('memberships', function (Blueprint $table): void {
                $table->text('biller_reason')->nullable();
            });
        }
    }
};
