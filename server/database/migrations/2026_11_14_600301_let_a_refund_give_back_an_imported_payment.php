<?php

/*
 * Two more facts of an order to give money back (docs/design.md PAY-10, D217, D223, R567).
 *
 * A payment that the import brought and that carries the payment company's own id for its charge is given
 * back through that company's plugin. Such a payment has no charge here, so an order of it names none,
 * and keeps instead the company's id for the charge it gives back from, as the order was made: an order
 * names exactly one of the two.
 *
 * Whether the member's paid-through day moves back, as the admin answered when the refund was ordered.
 * Every order made before this change answered no, since nothing was asked and nothing moved. Like every
 * column of a record table, it has no default (R51): it is filled for the orders already there and then
 * held to a value.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let an order name no charge, and add the two columns.
     */
    public function up(): void
    {
        Schema::table('refund_orders', function (Blueprint $table): void {
            $table->text('charge_company_reference')->nullable();
            $table->boolean('moves_paid_through_back')->nullable();
        });
        DB::statement('ALTER TABLE refund_orders ALTER COLUMN charge_id DROP NOT NULL');
        DB::statement('UPDATE refund_orders SET moves_paid_through_back = false');
        DB::statement('ALTER TABLE refund_orders ALTER COLUMN moves_paid_through_back SET NOT NULL');
        DB::statement('ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_one_charge CHECK ((charge_id IS NULL) = (charge_company_reference IS NOT NULL))');
    }
};
