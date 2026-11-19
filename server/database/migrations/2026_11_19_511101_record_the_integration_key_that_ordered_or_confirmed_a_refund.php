<?php

/*
 * The integration key that ordered and confirmed a refund (docs/design.md PAY-10, API-22): a key's cancel
 * of a registration, or its change of a plan, orders and confirms the refund it gives back as the key. The
 * table gains `ordered_by_integration_key_id` and `confirmed_by_integration_key_id`. A check holds that at
 * most one of each pair is set; neither means the system. `refund_orders_confirmed` is made again: an
 * order awaits its confirmation exactly while it has no moment of confirming, one that waits names no
 * confirmer, and a confirmed order names exactly one confirmer, a person or a key, unless nobody ordered
 * it. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('refund_orders', 'ordered_by_integration_key_id')) {
            Schema::table('refund_orders', function (Blueprint $table): void {
                $table->foreignId('ordered_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ordered_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE refund_orders DROP CONSTRAINT IF EXISTS refund_orders_one_ordered_by');
        DB::statement('ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_one_ordered_by CHECK (ordered_by_person_id IS NULL OR ordered_by_integration_key_id IS NULL)');
        if (! Schema::hasColumn('refund_orders', 'confirmed_by_integration_key_id')) {
            Schema::table('refund_orders', function (Blueprint $table): void {
                $table->foreignId('confirmed_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('confirmed_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE refund_orders DROP CONSTRAINT IF EXISTS refund_orders_one_confirmed_by');
        DB::statement('ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_one_confirmed_by CHECK (confirmed_by_person_id IS NULL OR confirmed_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE refund_orders DROP CONSTRAINT IF EXISTS refund_orders_confirmed');
        DB::statement("ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_confirmed CHECK ((state = 'awaitingConfirmation') = (confirmed_at IS NULL) AND (confirmed_at IS NOT NULL OR (confirmed_by_person_id IS NULL AND confirmed_by_integration_key_id IS NULL)) AND (confirmed_at IS NULL OR confirmed_by_person_id IS NOT NULL OR confirmed_by_integration_key_id IS NOT NULL OR (ordered_by_person_id IS NULL AND ordered_by_integration_key_id IS NULL)))");
    }
};
