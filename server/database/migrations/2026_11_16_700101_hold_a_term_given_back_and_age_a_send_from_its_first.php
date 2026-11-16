<?php

/*
 * Two fixes to billing and to what is sent to a payment company (docs/design.md PAY-6, PAY-10, PAY-16).
 *
 * A membership whose last term was refunded whole with the paid-through day moved back, or voided whole,
 * is not renewed by itself until an admin resumes it. A resumption (`renewal_resumptions`, a record) is a
 * row for each time an admin let such a membership renew again: the membership and the admin. Rows are
 * only added, and a hold counts only what was given back after a membership's latest one.
 *
 * A charge or a refund is stuck when it is still sent or pending a set time after it was first sent, and
 * sending it again never makes it younger. So each keeps the moment it was first sent, beside the moment
 * it was last sent, and the first is never written again. Every row sent before this change is given the
 * moment it was last sent, which is the earliest that is known.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of resumptions, and add and fill the moment each charge and refund was first sent.
     */
    public function up(): void
    {
        Schema::create('renewal_resumptions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->foreignId('resumed_by_person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->index('membership_id');
        });

        foreach (['charges', 'refund_orders'] as $table) {
            Schema::table($table, function (Blueprint $columns): void {
                $columns->timestampTz('first_sent_at', 6)->nullable();
            });
            DB::statement("UPDATE {$table} SET first_sent_at = sent_at WHERE sent_at IS NOT NULL");
        }
    }
};
