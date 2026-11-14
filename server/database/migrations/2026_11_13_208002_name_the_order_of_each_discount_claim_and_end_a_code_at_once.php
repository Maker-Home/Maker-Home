<?php

/*
 * Two facts of discount codes that nothing recorded (docs/design.md PAY-17).
 *
 * discount_redemptions.order_kind: the kind of the order that claimed a use, beside its own reference, so
 * the part that makes orders of that kind can answer whether the order is still live, and the claim of an
 * order that never ended stops counting without a sweep. One order of one kind claims a code once, so the
 * unique key of a claim takes the kind in. A claim written before the column names no kind and always
 * counts.
 *
 * discount_codes.ended_at: the moment a code was ended at once, as a code that leaked is stopped. A code
 * ended is never usable again, whatever its days say; null for a code not ended.
 *
 * Neither column has a default, as no column of a record table has (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns and key a claim by its order's kind as well.
     */
    public function up(): void
    {
        Schema::table('discount_redemptions', function (Blueprint $table): void {
            $table->text('order_kind')->nullable();
            $table->dropUnique(['discount_code_id', 'order_reference']);
            $table->unique(['discount_code_id', 'order_kind', 'order_reference']);
            $table->dropIndex(['order_reference']);
            $table->index(['order_kind', 'order_reference']);
        });
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->timestampTz('ended_at', 6)->nullable();
        });
    }
};
