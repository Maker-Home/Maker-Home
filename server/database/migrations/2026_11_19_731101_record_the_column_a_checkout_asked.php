<?php

/*
 * A checkout records, as it is begun, which column of the payment settings it asked (docs/design.md
 * PAY-4): recurringCharges, singlePayments or adminCharges, so that a retry asks that column again and
 * decides nothing afresh. `checkouts` gains `plugin_use`. A checkout that could still be completed or begun
 * again (one never completed, one whose charge or saving has not succeeded or been dropped) is deleted with
 * its lines, and one that has finished keeps no column, which nothing asks of it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delete the checkouts not finished, and add the column with its three values.
     */
    public function up(): void
    {
        $unfinished = "SELECT c.id FROM checkouts c WHERE c.completed_at IS NULL
            OR (c.amount = 0 AND c.saved_payment_method_id IS NULL)
            OR (c.amount > 0 AND NOT EXISTS (SELECT 1 FROM charges h WHERE h.public_id = c.charge_reference AND h.state IN ('succeeded', 'dropped')))";
        DB::statement("DELETE FROM checkout_lines WHERE checkout_id IN ({$unfinished})");
        DB::statement("DELETE FROM checkouts WHERE id IN ({$unfinished})");
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->text('plugin_use')->nullable();
        });
        DB::statement("ALTER TABLE checkouts ADD CONSTRAINT checkouts_plugin_use CHECK (plugin_use IN ('recurringCharges', 'singlePayments', 'adminCharges'))");
    }
};
