<?php

/*
 * Two fixes to what is learnt from a payment company and what is left there (docs/design.md PAY-9, PAY-16).
 *
 * A report from the payment company can contradict a charge or a refund already settled here: one recorded
 * as succeeded that the company says failed, or the reverse. What the company said, and when, is kept on
 * the charge or the refund order (`reported_outcome`, `reported_at`) until an admin settles it by hand,
 * and both are cleared then. The two are set together or not at all.
 *
 * A method a payment company saved at a checkout can be refused here, so it is never kept as a saved
 * method. Its removal at the company is still ordered: a removal names either a saved method, as before,
 * or the plugin and the token itself, kept encrypted under the keyring in `encrypted_token`.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add what a contradicting report said to charges and refund orders, and let a removal name a token.
     */
    public function up(): void
    {
        foreach (['charges', 'refund_orders'] as $table) {
            Schema::table($table, function (Blueprint $columns): void {
                $columns->text('reported_outcome')->nullable();
                $columns->timestampTz('reported_at', 6)->nullable();
            });
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_reported_outcome_known CHECK (reported_outcome IN ('succeeded', 'failed'))");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_reported_together CHECK ((reported_outcome IS NULL) = (reported_at IS NULL))");
        }

        Schema::table('method_removals', function (Blueprint $table): void {
            $table->foreignId('plugin_id')->nullable()->constrained('plugins');
            $table->text('encrypted_token')->nullable();
            $table->bigInteger('payment_method_id')->nullable()->change();
        });
        DB::statement('ALTER TABLE method_removals ADD CONSTRAINT method_removals_names_one CHECK ((payment_method_id IS NOT NULL AND plugin_id IS NULL AND encrypted_token IS NULL) OR (payment_method_id IS NULL AND plugin_id IS NOT NULL AND encrypted_token IS NOT NULL))');
    }
};
