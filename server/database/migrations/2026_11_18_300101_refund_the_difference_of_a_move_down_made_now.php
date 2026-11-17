<?php

/*
 * The refund of a move down made now (docs/design.md PAY-41, PAY-10, D306): the change's credit is paid out
 * through the payment that paid the present term. An order of a refund may name a credit it gives back
 * (`refund_orders.credit_id`), where it is not one its payment left; it then takes its whole amount of that
 * credit, with no lines. A change of plan keeps the refund it ordered (`membership_plan_changes.refund_order_id`),
 * as a canceled registration does. Both are null for every row written before. No foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns.
     */
    public function up(): void
    {
        Schema::table('refund_orders', function (Blueprint $table): void {
            $table->foreignId('credit_id')->nullable()->constrained('credits');
        });
        DB::statement('ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_whole_of_a_credit_named CHECK (credit_id IS NULL OR credit_amount = amount)');
        DB::statement('CREATE INDEX refund_orders_credit ON refund_orders (credit_id) WHERE credit_id IS NOT NULL');
        Schema::table('membership_plan_changes', function (Blueprint $table): void {
            $table->foreignId('refund_order_id')->nullable()->constrained('refund_orders');
        });
    }
};
